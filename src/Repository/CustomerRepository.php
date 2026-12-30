<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace BackOfficeDefaultTwigBundle\Repository;

use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;
use BackOfficeDefaultTwigBundle\Service\CatalogRestriction\BoundedSearch;
use BackOfficeDefaultTwigBundle\Service\Customer\CustomerFilters;
use BackOfficeDefaultTwigBundle\Service\Order\OrderAccess;
use BackOfficeDefaultTwigBundle\Service\Order\OrderFilters;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Propel;
use Thelia\Model\AdminQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\CustomerTitle;
use Thelia\Model\CustomerTitleQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\Map\CustomerTableMap;

/**
 * Centralised Propel queries for the customer back-office screens. Mirrors
 * the OrderRepository layout: filtered pagination, adaptive slider bounds,
 * eager-batch lookups for the row presenter (N+1 avoidance).
 */
final readonly class CustomerRepository
{
    public const SORT_FIELDS = [
        'lastname' => 'lastname',
        'firstname' => 'firstname',
        'email' => 'email',
        'ref' => 'ref',
        'created_at' => 'createdAt',
    ];

    private const GROUP_SORT = 'group';

    public const COMPUTED_SORT_FIELDS = [
        'total_spent' => 'total_spent_sort',
        'order_count' => 'order_count_sort',
    ];

    public function __construct(
        private OrderRepository $orders,
        private OrderAccess $orderAccess,
        private PortfolioAccess $portfolio,
    ) {
    }

    /**
     * @return list<array{id: int, firstname: string, lastname: string, email: string, ref: string, group_id: int}>
     */
    public function findMatchingForPrices(string $term): array
    {
        if (!BoundedSearch::accepts($term)) {
            return [];
        }

        $matching = BoundedSearch::customersMatching($term);
        $this->portfolio->restrict($matching, CustomerTableMap::COL_ID);

        $rows = $matching
            ->orderByLastname()
            ->orderByFirstname()
            ->orderById()
            ->limit(BoundedSearch::LIMIT)
            ->select(['Id', 'Firstname', 'Lastname', 'Email', 'Ref', 'CustomerGroupId'])
            ->find();

        $customers = [];
        foreach ($rows as $row) {
            $customers[] = [
                'id' => (int) $row['Id'],
                'firstname' => (string) $row['Firstname'],
                'lastname' => (string) $row['Lastname'],
                'email' => (string) $row['Email'],
                'ref' => (string) $row['Ref'],
                'group_id' => (int) $row['CustomerGroupId'],
            ];
        }

        return $customers;
    }

    public function countAll(): int
    {
        $query = CustomerQuery::create();
        $this->portfolio->restrict($query, CustomerTableMap::COL_ID);

        return (int) $query->count();
    }

    public function countNew(DateRange $range): int
    {
        $query = CustomerQuery::create()
            ->filterByCreatedAt($range->fromSql(), Criteria::GREATER_EQUAL)
            ->filterByCreatedAt($range->toSql(), Criteria::LESS_EQUAL);
        $this->portfolio->restrict($query, CustomerTableMap::COL_ID);

        return (int) $query->count();
    }

    /**
     * @param string $locale the language of the screen: the one the groups are sorted by title in
     *
     * @return array{rows: ObjectCollection<int, Customer>, total: int, lastPage: int}
     */
    public function findPaginated(CustomerFilters $filters, int $page, int $perPage, string $locale = 'en_US'): array
    {
        // Read once for the three queries below: the status list is deliberately not memoised.
        $revenueStatuses = $this->orders->revenueStatusIdListSql();

        $countQuery = $this->buildFilteredQuery($filters, $revenueStatuses);
        $total = (int) $countQuery->count();
        $lastPage = max(1, (int) ceil($total / max(1, $perPage)));
        $page = max(1, min($page, $lastPage));

        $rowsQuery = $this->buildFilteredQuery($filters, $revenueStatuses);
        $direction = $filters->direction === 'asc' ? Criteria::ASC : Criteria::DESC;

        if (\array_key_exists($filters->sort, self::COMPUTED_SORT_FIELDS)) {
            $alias = self::COMPUTED_SORT_FIELDS[$filters->sort];
            $expression = $filters->sort === 'total_spent'
                ? $this->totalSpentSqlExpression('customer.id', $revenueStatuses)
                : $this->orderCountSqlExpression('customer.id', $revenueStatuses);
            $rowsQuery->withColumn($expression, $alias);
            $rowsQuery->orderBy($alias, $direction);
            $rowsQuery->orderBy('customer.id', $direction);
            $selected = ['Id', $alias];
        } elseif ($filters->sort === self::GROUP_SORT) {
            // The column shows the title of the group: that is what it sorts on.
            $rowsQuery->withColumn(self::groupTitleSqlExpression($locale), 'group_title_sort');
            $rowsQuery->orderBy('group_title_sort', $direction);
            $rowsQuery->orderBy('customer.id', $direction);
            $selected = ['Id', 'group_title_sort'];
        } else {
            $column = self::SORT_FIELDS[$filters->sort] ?? self::SORT_FIELDS[CustomerFilters::DEFAULT_SORT];
            $rowsQuery->orderBy('customer.'.$column, $direction);
            $rowsQuery->orderBy('customer.id', $direction);
            // A second column, so that select() gives rows here too, not a flat list of ids.
            $selected = ['Id', 'CreatedAt'];
        }

        // The page is chosen on the ids alone, then read whole: sorting every customer with all
        // their columns is what the last pages of a large shop paid for.
        $ids = array_map(
            static fn (array $row): int => (int) $row['Id'],
            $rowsQuery
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->select($selected)
                ->find()
                ->getData(),
        );

        $pageQuery = CustomerQuery::create()->filterById($ids, Criteria::IN);
        if ($ids !== []) {
            // The order of the page, whatever it was sorted on.
            $pageQuery->addAscendingOrderByColumn('FIELD('.CustomerTableMap::COL_ID.', '.implode(', ', $ids).')');
        }

        /** @var ObjectCollection<int, Customer> $rows */
        $rows = $pageQuery->find();

        return ['rows' => $rows, 'total' => $total, 'lastPage' => $lastPage];
    }

    /**
     * Total spent per customer for a given list of customer IDs, on the revenue statuses
     * only (see {@see totalSpentSqlExpression()}). Returns a map indexed
     * by customer_id so the row presenter can hit it in O(1).
     *
     * @param list<int> $customerIds
     *
     * @return array<int, float>
     */
    public function findTotalSpentByCustomer(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, \count($customerIds), '?'));
        $sql = 'SELECT customer_id, COALESCE(SUM(computed), 0) AS total
            FROM (
                SELECT customer_id, '.OrderFilters::totalAmountSqlExpression().' AS computed
                FROM `order`
                WHERE customer_id IN ('.$placeholders.')
                  AND status_id IN ('.$this->orders->revenueStatusIdListSql().')'.$this->orderAccess->sqlCondition().'
            ) AS sub
            GROUP BY customer_id';

        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute($customerIds);

        $totals = [];
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $totals[(int) $row['customer_id']] = (float) $row['total'];
        }

        return $totals;
    }

    /**
     * Order count per customer for the given list, on the revenue statuses only (see
     * {@see orderCountSqlExpression()}).
     *
     * @param list<int> $customerIds
     *
     * @return array<int, int>
     */
    public function findOrderCounts(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, \count($customerIds), '?'));
        $sql = 'SELECT customer_id, COUNT(*) AS total
            FROM `order`
            WHERE customer_id IN ('.$placeholders.')
              AND status_id IN ('.$this->orders->revenueStatusIdListSql().')'.$this->orderAccess->sqlCondition().'
            GROUP BY customer_id';

        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute($customerIds);

        $counts = [];
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $counts[(int) $row['customer_id']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Last order created_at per customer.
     *
     * @param list<int> $customerIds
     *
     * @return array<int, ?\DateTimeImmutable>
     */
    public function findLastOrderDateByCustomer(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, \count($customerIds), '?'));
        $sql = 'SELECT customer_id, MAX(created_at) AS last_at
            FROM `order`
            WHERE customer_id IN ('.$placeholders.')'.$this->orderAccess->sqlCondition().'
            GROUP BY customer_id';

        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute($customerIds);

        $dates = [];
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $customerId = (int) $row['customer_id'];
            $raw = $row['last_at'];
            $dates[$customerId] = $raw ? new \DateTimeImmutable((string) $raw) : null;
        }

        return $dates;
    }

    /**
     * Newsletter subscription flag per customer (joined by email).
     *
     * @param list<int> $customerIds
     *
     * @return array<int, bool>
     */
    public function findNewsletterFlags(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, \count($customerIds), '?'));
        $sql = 'SELECT c.id, EXISTS (
                SELECT 1 FROM newsletter n
                WHERE n.email = c.email AND n.unsubscribed = 0
            ) AS subscribed
            FROM customer c
            WHERE c.id IN ('.$placeholders.')';

        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute($customerIds);

        $flags = [];
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $flags[(int) $row['id']] = (bool) $row['subscribed'];
        }

        return $flags;
    }

    /**
     * Primary phone (default address fallback to first address) per customer.
     *
     * @param list<int> $customerIds
     *
     * @return array<int, string>
     */
    public function findPrimaryPhones(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, \count($customerIds), '?'));
        $sql = 'SELECT customer_id,
                COALESCE(
                    MAX(CASE WHEN is_default = 1 THEN NULLIF(phone, "") END),
                    MAX(CASE WHEN is_default = 1 THEN NULLIF(cellphone, "") END),
                    MAX(NULLIF(phone, "")),
                    MAX(NULLIF(cellphone, ""))
                ) AS phone
            FROM address
            WHERE customer_id IN ('.$placeholders.')
            GROUP BY customer_id';

        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute($customerIds);

        $phones = [];
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $phones[(int) $row['customer_id']] = (string) ($row['phone'] ?? '');
        }

        return $phones;
    }

    /**
     * Primary delivery country per customer (default address first).
     *
     * @param list<int> $customerIds
     *
     * @return array<int, int>
     */
    public function findPrimaryCountryIds(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, \count($customerIds), '?'));
        $sql = 'SELECT customer_id,
                COALESCE(MAX(CASE WHEN is_default = 1 THEN country_id END), MAX(country_id)) AS country_id
            FROM address
            WHERE customer_id IN ('.$placeholders.')
            GROUP BY customer_id';

        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute($customerIds);

        $countries = [];
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $countries[(int) $row['customer_id']] = (int) $row['country_id'];
        }

        return $countries;
    }

    /**
     * Country IDs referenced by at least one customer address, used to keep
     * the country dropdown trimmed to what actually has customers.
     *
     * @return list<int>
     */
    public function findReferencedCountryIds(): array
    {
        $sql = 'SELECT DISTINCT country_id FROM address WHERE country_id IS NOT NULL'.$this->portfolioCondition('customer_id');

        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute();

        $ids = [];
        while (($row = $statement->fetch(\PDO::FETCH_NUM)) !== false) {
            $id = (int) $row[0];
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @return array{min: float, max: float, step: int}
     */
    public function getTotalSpentBounds(): array
    {
        $sql = 'SELECT MAX(total) AS max_val FROM (
            SELECT customer_id, COALESCE(SUM(computed), 0) AS total
            FROM (
                SELECT customer_id, '.OrderFilters::totalAmountSqlExpression().' AS computed
                FROM `order`
                WHERE status_id IN ('.$this->orders->revenueStatusIdListSql().')'.$this->orderAccess->sqlCondition().'
            ) AS per_order
            GROUP BY customer_id
        ) AS sub';

        $rawMax = $this->orders->maxValueOf($sql);

        $niceMax = self::roundUpToNice($rawMax);
        $step = $niceMax >= 5000 ? 100 : ($niceMax >= 1000 ? 50 : 10);

        return ['min' => 0.0, 'max' => (float) $niceMax, 'step' => $step];
    }

    /**
     * @return array{min: int, max: int, step: int}
     */
    public function getOrderCountBounds(): array
    {
        $sql = 'SELECT MAX(cnt) AS max_val FROM (
            SELECT COUNT(*) AS cnt FROM `order`
            WHERE status_id IN ('.$this->orders->revenueStatusIdListSql().')'.$this->orderAccess->sqlCondition().'
            GROUP BY customer_id
        ) AS sub';

        $rawMax = (int) $this->orders->maxValueOf($sql);
        $niceMax = max(5, (int) (ceil(max(1, $rawMax) / 5) * 5));

        return ['min' => 0, 'max' => $niceMax, 'step' => 1];
    }

    /**
     * @return list<array{id: int, title: string, code: string}>
     */
    public function findLangs(): array
    {
        $items = [];
        foreach (LangQuery::create()->orderByPosition()->find() as $lang) {
            \assert($lang instanceof Lang);
            $items[] = [
                'id' => (int) $lang->getId(),
                'title' => (string) ($lang->getTitle() ?: $lang->getCode()),
                'code' => (string) $lang->getCode(),
            ];
        }

        return $items;
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    public function findTitlesLocalized(string $locale): array
    {
        $items = [];
        foreach (CustomerTitleQuery::create()->orderByPosition()->find() as $title) {
            \assert($title instanceof CustomerTitle);
            $title->setLocale($locale);
            $items[] = [
                'id' => (int) $title->getId(),
                'title' => (string) ($title->getShort() ?: $title->getLong() ?: ('#'.$title->getId())),
            ];
        }

        return $items;
    }

    /**
     * @param string $revenueStatuses the revenue status ids as a SQL list, {@see OrderRepository::revenueStatusIdListSql()}
     */
    private function buildFilteredQuery(CustomerFilters $filters, string $revenueStatuses): CustomerQuery
    {
        $query = CustomerQuery::create();
        $this->portfolio->restrict($query, CustomerTableMap::COL_ID);
        $filters->applyTo($query);
        $this->applySalesReps($query, $filters->salesRepIds);

        if ($filters->minTotalSpent !== null || $filters->maxTotalSpent !== null) {
            $totalSpent = $this->totalSpentSqlExpression(CustomerTableMap::COL_ID, $revenueStatuses);
            if ($filters->minTotalSpent !== null) {
                $query->where($totalSpent.' >= ?', $filters->minTotalSpent, \PDO::PARAM_STR);
            }
            if ($filters->maxTotalSpent !== null) {
                $query->where($totalSpent.' <= ?', $filters->maxTotalSpent, \PDO::PARAM_STR);
            }
        }

        if ($filters->minOrderCount !== null || $filters->maxOrderCount !== null) {
            $orderCount = $this->orderCountSqlExpression(CustomerTableMap::COL_ID, $revenueStatuses);
            if ($filters->minOrderCount !== null) {
                $query->where($orderCount.' >= ?', $filters->minOrderCount, \PDO::PARAM_INT);
            }
            if ($filters->maxOrderCount !== null) {
                $query->where($orderCount.' <= ?', $filters->maxOrderCount, \PDO::PARAM_INT);
            }
        }

        return $query;
    }

    /**
     * The customers of the portfolio of at least one of the administrators chosen: the same judge
     * as the restriction of a sales representative, one semi-join per administrator. An
     * administrator who is not a sales representative has no portfolio, and matches nobody.
     *
     * @param list<int> $adminIds
     */
    private function applySalesReps(CustomerQuery $query, array $adminIds): void
    {
        if ($adminIds === []) {
            return;
        }

        $conditions = [];
        foreach ($adminIds as $adminId) {
            $subquery = $this->portfolio->portfolioOf($adminId);
            if ($subquery !== null) {
                $conditions[] = CustomerTableMap::COL_ID.' IN ('.$subquery.')';
            }
        }

        $query->where($conditions === [] ? '1 = 0' : '('.implode(' OR ', $conditions).')');
    }

    /**
     * The sales representatives of each customer of a page, directly, through their group or
     * through their company: one query whatever the number of customers. An administrator no
     * longer marked a sales representative is left out.
     *
     * @param list<int> $customerIds
     *
     * @return array<int, list<array{id: int, name: string}>>
     */
    public function findSalesRepsByCustomer(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, \count($customerIds), '?'));
        $sql = 'SELECT assigned.customer_id, a.id, a.login, a.firstname, a.lastname FROM ('
            .'SELECT p.admin_id, p.customer_id FROM sales_rep_portfolio p WHERE p.customer_id IN ('.$placeholders.')'
            .' UNION SELECT p.admin_id, c.id FROM sales_rep_portfolio p INNER JOIN customer c ON c.customer_group_id = p.customer_group_id WHERE c.id IN ('.$placeholders.')'
            .' UNION SELECT p.admin_id, cc.customer_id FROM sales_rep_portfolio p INNER JOIN company_customer cc ON cc.company_id = p.company_id WHERE cc.customer_id IN ('.$placeholders.')'
            .') assigned INNER JOIN admin a ON a.id = assigned.admin_id AND a.is_sales_rep = 1'
            .' ORDER BY a.lastname, a.firstname, a.id';

        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute([...$customerIds, ...$customerIds, ...$customerIds]);

        $reps = [];
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $name = trim($row['firstname'].' '.$row['lastname']);
            $reps[(int) $row['customer_id']][] = ['id' => (int) $row['id'], 'name' => $name === '' ? (string) $row['login'] : $name];
        }

        return $reps;
    }

    /**
     * The administrators marked sales representatives, by name: what the filter offers.
     *
     * @return list<array{id: int, title: string}>
     */
    public function findSalesRepChoices(): array
    {
        $choices = [];
        foreach (AdminQuery::create()->filterByIsSalesRep(1)->orderByLastname()->orderByFirstname()->orderById()->find() as $admin) {
            $name = trim($admin->getFirstname().' '.$admin->getLastname());
            $choices[] = ['id' => (int) $admin->getId(), 'title' => $name === '' ? (string) $admin->getLogin() : $name];
        }

        return $choices;
    }

    /**
     * The money a customer spent, as a SQL expression correlated on $customerIdColumn. Only
     * the orders in a revenue status that the administrator reaches count, so that the list
     * column, its sort, its range filter and the dashboard revenue add up the same orders.
     *
     * A flat correlated sub-query on purpose: nesting a derived table around it shadows the
     * outer customer id, and MariaDB answers "Unknown column".
     */
    private function totalSpentSqlExpression(string $customerIdColumn, string $revenueStatuses): string
    {
        return '(SELECT COALESCE(SUM('.OrderFilters::totalAmountSqlExpression().'), 0) FROM `order`'
            .' WHERE `order`.customer_id = '.$customerIdColumn
            .' AND `order`.status_id IN ('.$revenueStatuses.')'.$this->orderAccess->sqlCondition().')';
    }

    /**
     * The orders a customer placed that the shop earned money from, as a SQL expression
     * correlated on $customerIdColumn: the same orders {@see totalSpentSqlExpression()}
     * adds up, so that the order count and the total spent of the list, and the figures of
     * the customer sheet, agree.
     */
    private function orderCountSqlExpression(string $customerIdColumn, string $revenueStatuses): string
    {
        return '(SELECT COUNT(*) FROM `order` WHERE `order`.customer_id = '.$customerIdColumn
            .' AND `order`.status_id IN ('.$revenueStatuses.')'.$this->orderAccess->sqlCondition().')';
    }

    /**
     * The title a group shows in the list, in the language of the screen, the code in its
     * place when that language has none: {@see CustomerGroupRepository::titleOf()}. A
     * correlated sub-query, like the figures above. The locale is a language code, never
     * a posted text: anything else falls back to the default language.
     */
    private static function groupTitleSqlExpression(string $locale): string
    {
        $locale = 1 === preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/', $locale) ? $locale : 'en_US';

        return "(SELECT COALESCE(NULLIF(TRIM(i.title), ''), g.code) FROM customer_group g"
            ." LEFT JOIN customer_group_i18n i ON i.id = g.id AND i.locale = '".$locale."'"
            .' WHERE g.id = customer.customer_group_id)';
    }

    /**
     * The portfolio of the administrator as a condition to add to a raw statement, empty for anyone not bounded.
     */
    private function portfolioCondition(string $customerIdColumn): string
    {
        return $this->portfolio->sqlCondition($customerIdColumn);
    }

    private static function roundUpToNice(float $value): int
    {
        if ($value <= 100) {
            return 100;
        }
        if ($value <= 500) {
            return 500;
        }
        if ($value <= 1000) {
            return 1000;
        }
        if ($value <= 5000) {
            return (int) (ceil($value / 500) * 500);
        }

        return (int) (ceil($value / 1000) * 1000);
    }

    /**
     * @param list<int> $ids
     *
     * @return ObjectCollection<int, Customer>
     */
    public function findByIds(array $ids): ObjectCollection
    {
        if ($ids === []) {
            /** @var ObjectCollection<int, Customer> $empty */
            $empty = new ObjectCollection();
            $empty->setModel(Customer::class);

            return $empty;
        }

        $query = CustomerQuery::create()->filterById($ids, Criteria::IN);
        $this->portfolio->restrict($query, CustomerTableMap::COL_ID);

        /** @var ObjectCollection<int, Customer> $rows */
        $rows = $query->find();

        return $rows;
    }

    /**
     * @return ObjectCollection<int, Customer>
     */
    public function findLatest(int $limit): ObjectCollection
    {
        $query = CustomerQuery::create();
        $this->portfolio->restrict($query, CustomerTableMap::COL_ID);

        /** @var ObjectCollection<int, Customer> $rows */
        $rows = $query
            ->orderByCreatedAt(Criteria::DESC)
            ->limit($limit)
            ->find();

        return $rows;
    }

    /**
     * The customers holding every word of the term in their name or reference, and in their
     * e-mail address when it may be searched.
     *
     * @return ObjectCollection<int, Customer>
     */
    public function findForPicker(string $term, bool $searchEmail, int $limit): ObjectCollection
    {
        $columns = [CustomerTableMap::COL_FIRSTNAME, CustomerTableMap::COL_LASTNAME, CustomerTableMap::COL_REF];
        if ($searchEmail) {
            $columns[] = CustomerTableMap::COL_EMAIL;
        }

        $query = CustomerQuery::create();
        $this->portfolio->restrict($query, CustomerTableMap::COL_ID);

        foreach (preg_split('/\s+/', $term, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $position => $word) {
            $conditions = [];
            foreach ($columns as $index => $column) {
                $conditions[] = $name = \sprintf('picker_%d_%d', $position, $index);
                $query->condition($name, $column.' LIKE ?', '%'.addcslashes($word, '%_\\').'%');
            }
            $query->where($conditions, Criteria::LOGICAL_OR);
        }

        /** @var ObjectCollection<int, Customer> $rows */
        $rows = $query
            ->orderByLastname()
            ->orderByFirstname()
            ->orderById()
            ->limit($limit)
            ->find();

        return $rows;
    }

    /** @return array{previous: ?int, next: ?int} */
    public function findPreviousNext(Customer $current): array
    {
        $previousQuery = CustomerQuery::create()->filterById($current->getId(), Criteria::LESS_THAN);
        $this->portfolio->restrict($previousQuery, CustomerTableMap::COL_ID);
        $previous = $previousQuery->orderById(Criteria::DESC)->findOne();

        $nextQuery = CustomerQuery::create()->filterById($current->getId(), Criteria::GREATER_THAN);
        $this->portfolio->restrict($nextQuery, CustomerTableMap::COL_ID);
        $next = $nextQuery->orderById(Criteria::ASC)->findOne();

        return [
            'previous' => $previous !== null ? (int) $previous->getId() : null,
            'next' => $next !== null ? (int) $next->getId() : null,
        ];
    }
}
