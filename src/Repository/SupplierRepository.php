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

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Thelia\Model\Map\ProductSaleElementsSupplierTableMap;
use Thelia\Model\Map\SupplierTableMap;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierClosure;
use Thelia\Model\SupplierClosureQuery;
use Thelia\Model\SupplierContact;
use Thelia\Model\SupplierContactQuery;
use Thelia\Model\SupplierQuery;

/**
 * Reads of the suppliers and of their links to the combinations: one page of a list at a time,
 * the figures of each row counted by one grouped query for the whole page.
 */
final readonly class SupplierRepository
{
    public const PAGE_SIZE = 20;

    public const PRODUCT_LIMIT = 200;

    public const SORTABLE_FIELDS = ['id', 'name', 'city', 'lead_time_days'];

    public function find(int $supplierId): ?Supplier
    {
        return $supplierId > 0 ? SupplierQuery::create()->findPk($supplierId) : null;
    }

    /**
     * The hour the draft of the sales leaves at, as `H:i`; null on a core without the column.
     * Read in SQL: the column only exists on a core that sends the sales once a day.
     */
    public function sendingTime(int $supplierId): ?string
    {
        $statement = Propel::getReadConnection(SupplierTableMap::DATABASE_NAME)->prepare('SELECT TIME_FORMAT(`sending_time`, \'%H:%i\') FROM `supplier` WHERE `id` = :id');
        $statement->execute(['id' => $supplierId]);
        $time = $statement->fetchColumn();

        return \is_string($time) ? $time : null;
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, lastPage: int}
     */
    public function search(?string $term, ?bool $active, string $sortField, string $direction, int $page): array
    {
        $query = SupplierQuery::create();

        $term = trim((string) $term);
        if ('' !== $term) {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query
                ->condition('name_like', 'supplier.name LIKE ?', $like)
                ->condition('city_like', 'supplier.city LIKE ?', $like)
                ->where(['name_like', 'city_like'], Criteria::LOGICAL_OR);
        }

        if (null !== $active) {
            $query->filterByActive($active ? 1 : 0);
        }

        $total = $query->count();
        $lastPage = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $lastPage);
        $field = \in_array($sortField, self::SORTABLE_FIELDS, true) ? $sortField : 'name';

        $suppliers = $query
            ->leftJoinWithCurrency()
            ->orderBy('supplier.'.$field, 'desc' === $direction ? Criteria::DESC : Criteria::ASC)
            ->orderById()
            ->offset(($page - 1) * self::PAGE_SIZE)
            ->limit(self::PAGE_SIZE)
            ->find();

        $ids = array_map(static fn (Supplier $supplier): int => (int) $supplier->getId(), iterator_to_array($suppliers));
        $linkCounts = $this->linkCounts($ids);
        $rows = [];

        foreach ($suppliers as $supplier) {
            $id = (int) $supplier->getId();
            $rows[] = [
                'id' => $id,
                'name' => (string) $supplier->getName(),
                'city' => (string) $supplier->getCity(),
                'currency' => (string) $supplier->getCurrency()?->getCode(),
                'lead_time_days' => $supplier->getLeadTimeDays(),
                'combinations' => $linkCounts[$id] ?? 0,
                'active' => 1 === (int) $supplier->getActive(),
            ];
        }

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'lastPage' => $lastPage];
    }

    /**
     * The active suppliers, to link to a combination: an inactive one is offered nowhere.
     *
     * @return list<array{id: int, name: string, currency: string}>
     */
    public function activeChoices(): array
    {
        $choices = [];

        foreach (SupplierQuery::create()->filterByActive(1)->leftJoinWithCurrency()->orderByName()->find() as $supplier) {
            $choices[] = ['id' => (int) $supplier->getId(), 'name' => (string) $supplier->getName(), 'currency' => (string) $supplier->getCurrency()?->getCode()];
        }

        return $choices;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function allChoices(): array
    {
        $choices = [];

        foreach (SupplierQuery::create()->orderByName()->select(['Id', 'Name'])->find() as $row) {
            $choices[] = ['id' => (int) $row['Id'], 'name' => (string) $row['Name']];
        }

        return $choices;
    }

    /**
     * @return list<SupplierContact>
     */
    public function contacts(int $supplierId): array
    {
        return iterator_to_array(SupplierContactQuery::create()->filterBySupplierId($supplierId)->orderByPosition()->orderById()->find(), false);
    }

    /**
     * The closures not over yet first, the closest one on top; the past ones after.
     *
     * @return list<SupplierClosure>
     */
    public function closures(int $supplierId): array
    {
        return iterator_to_array(SupplierClosureQuery::create()->filterBySupplierId($supplierId)->orderByEndsOn(Criteria::DESC)->find(), false);
    }

    /**
     * The combinations the supplier supplies, with their stock, the first PRODUCT_LIMIT ones.
     *
     * @return list<array<string, mixed>>
     */
    public function products(int $supplierId, string $locale): array
    {
        $statement = Propel::getServiceContainer()->getReadConnection(ProductSaleElementsSupplierTableMap::DATABASE_NAME)->prepare(
            'SELECT pses.id AS link_id, pses.supplier_ref, pses.price, pses.is_main, pses.do_not_reorder,
                    pse.id AS pse_id, pse.ref AS pse_ref, pse.quantity, p.id AS product_id, p.ref AS product_ref,
                    COALESCE(pi.title, p.ref) AS product_title
             FROM product_sale_elements_supplier pses
             INNER JOIN product_sale_elements pse ON pse.id = pses.product_sale_elements_id
             INNER JOIN product p ON p.id = pse.product_id
             LEFT JOIN product_i18n pi ON pi.id = p.id AND pi.locale = :locale
             WHERE pses.supplier_id = :supplier
             ORDER BY product_title, pse.ref
             LIMIT '.self::PRODUCT_LIMIT,
        );
        $statement->bindValue(':locale', $locale);
        $statement->bindValue(':supplier', $supplierId, \PDO::PARAM_INT);
        $statement->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);

        return $rows;
    }

    public function countProducts(int $supplierId): int
    {
        return ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplierId)->count();
    }

    /**
     * The combinations of a product with their attribute values and stock, in one query.
     *
     * @return list<array{id: int, ref: string, label: string, quantity: float, is_default: bool}>
     */
    public function combinationsOf(int $productId, string $locale): array
    {
        $statement = Propel::getServiceContainer()->getReadConnection(ProductSaleElementsSupplierTableMap::DATABASE_NAME)->prepare(
            'SELECT pse.id, pse.ref, pse.quantity, pse.is_default,
                    GROUP_CONCAT(COALESCE(avi.title, av.id) ORDER BY ac.attribute_id SEPARATOR \' / \') AS label
             FROM product_sale_elements pse
             LEFT JOIN attribute_combination ac ON ac.product_sale_elements_id = pse.id
             LEFT JOIN attribute_av av ON av.id = ac.attribute_av_id
             LEFT JOIN attribute_av_i18n avi ON avi.id = ac.attribute_av_id AND avi.locale = :locale
             WHERE pse.product_id = :product
             GROUP BY pse.id, pse.ref, pse.quantity, pse.is_default
             ORDER BY pse.is_default DESC, pse.id',
        );
        $statement->bindValue(':locale', $locale);
        $statement->bindValue(':product', $productId, \PDO::PARAM_INT);
        $statement->execute();

        $combinations = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $combinations[] = [
                'id' => (int) $row['id'],
                'ref' => (string) $row['ref'],
                'label' => (string) ($row['label'] ?? ''),
                'quantity' => (float) $row['quantity'],
                'is_default' => 1 === (int) $row['is_default'],
            ];
        }

        return $combinations;
    }

    /**
     * The links of these combinations, with their supplier, in one query.
     *
     * @param list<int> $combinationIds
     *
     * @return array<int, list<ProductSaleElementsSupplier>> by combination id
     */
    public function linksOf(array $combinationIds): array
    {
        if ([] === $combinationIds) {
            return [];
        }

        $links = ProductSaleElementsSupplierQuery::create()
            ->filterByProductSaleElementsId($combinationIds, Criteria::IN)
            ->joinWithSupplier()
            ->useSupplierQuery()
                ->leftJoinWithCurrency()
            ->endUse()
            ->orderByIsMain(Criteria::DESC)
            ->orderByPosition()
            ->orderById()
            ->find();

        $byCombination = [];

        foreach ($links as $link) {
            $byCombination[(int) $link->getProductSaleElementsId()][] = $link;
        }

        return $byCombination;
    }

    public function findLink(int $linkId): ?ProductSaleElementsSupplier
    {
        return ProductSaleElementsSupplierQuery::create()->findPk($linkId);
    }

    /**
     * @param list<int> $supplierIds
     *
     * @return array<int, int> by supplier id
     */
    private function linkCounts(array $supplierIds): array
    {
        if ([] === $supplierIds) {
            return [];
        }

        $counts = [];
        $rows = ProductSaleElementsSupplierQuery::create()
            ->filterBySupplierId($supplierIds, Criteria::IN)
            ->groupBySupplierId()
            ->withColumn('COUNT(*)', 'links')
            ->select(['SupplierId', 'links'])
            ->find();

        foreach ($rows as $row) {
            $counts[(int) $row['SupplierId']] = (int) $row['links'];
        }

        return $counts;
    }
}
