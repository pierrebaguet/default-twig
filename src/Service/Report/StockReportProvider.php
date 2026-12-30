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

namespace BackOfficeDefaultTwigBundle\Service\Report;

use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;
use BackOfficeDefaultTwigBundle\DTO\Report\StockReport;
use BackOfficeDefaultTwigBundle\Service\Dashboard\PeriodOptions;
use BackOfficeDefaultTwigBundle\Service\Purchasing\OverstockScreens;
use Propel\Runtime\Propel;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Model\Currency;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;

/**
 * The "Reports > Stock" screen: what the stock is worth, how fast it sells and what does not sell.
 * Read straight from the tables, a combination per row, virtual products left out.
 *
 * The sales are the orders the shop has been paid for (paid, processing, sent), by the combination the
 * order line names, or by its reference when it names none or one that is gone.
 */
final readonly class StockReportProvider
{
    public const ROUTE_VALUATION = 'admin.reports.stock.valuation';

    public const ROUTE_ROTATION = 'admin.reports.stock.rotation';

    public const ROUTE_DORMANT = 'admin.reports.stock.dormant';

    public const TAB_VALUATION = 'valuation';

    public const TAB_ROTATION = 'rotation';

    public const TAB_DORMANT = 'dormant';

    /** The overstock keeps its own screen and route: the tab only leads to it. */
    public const TAB_OVERSTOCK = 'overstock';

    /** The reference cost of the margins when it is known, else selling price excl. tax. */
    public const METHOD_COST = 'cost';

    /** Selling price excl. tax, whatever the cost. */
    public const METHOD_SELLING = 'selling';

    public const PER_PAGE = 25;

    public const DORMANT_DAYS_DEFAULT = 180;

    public const DORMANT_DAYS_MAX = 3650;

    private const ROUTES = [
        self::TAB_VALUATION => self::ROUTE_VALUATION,
        self::TAB_ROTATION => self::ROUTE_ROTATION,
        self::TAB_DORMANT => self::ROUTE_DORMANT,
    ];

    private const EXPORT_REFS = [
        self::TAB_VALUATION => 'thelia.export.stock_valuation',
        self::TAB_ROTATION => 'thelia.export.stock_rotation',
        self::TAB_DORMANT => 'thelia.export.dormant_stock',
    ];

    private const SALE_STATUS_CODES = [OrderStatus::CODE_PAID, OrderStatus::CODE_PROCESSING, OrderStatus::CODE_SENT];

    public function __construct(
        private PeriodOptions $periodOptions,
        private ReportScreen $screen,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public static function routeOf(string $tab): string
    {
        return self::ROUTES[$tab];
    }

    /**
     * @param bool $mayUseCost       whether the administrator may see the purchase prices: without it, the stock is valued at the selling price only
     * @param bool $withOverstockTab whether the administrator may open the overstock screen, which then gets its tab beside the stock ones
     * @param bool $withoutCostOnly  whether the valuation lists the lines without cost only; ignored elsewhere and when not valued at cost
     */
    public function compute(string $tab, DateRange $range, int $page, string $locale, ?string $direction = null, ?string $method = null, int $dormantDays = self::DORMANT_DAYS_DEFAULT, bool $mayUseCost = true, bool $withOverstockTab = false, bool $withoutCostOnly = false): StockReport
    {
        $currencyId = (int) Currency::getDefaultCurrency()->getId();
        $page = max(1, $page);
        // The slowest references first, unless the reverse is asked for: the rotation tab is where a shop looks for what sleeps.
        $descending = 'desc' === $direction;
        // Without any cost to read, the valuation has no other mode than the selling price; the dormant stock keeps its switch.
        $mayUseCost = $mayUseCost && (self::TAB_VALUATION !== $tab || null !== self::costSql());
        $method = self::METHOD_SELLING === $method || !$mayUseCost ? self::METHOD_SELLING : self::METHOD_COST;
        // The method is a parameter of the URL only when it is not the default; the rotation has no value to price.
        $methodParameters = self::METHOD_SELLING === $method && self::TAB_ROTATION !== $tab && $mayUseCost ? ['method' => $method] : [];
        $dormantDays = $dormantDays >= 1 && $dormantDays <= self::DORMANT_DAYS_MAX ? $dormantDays : self::DORMANT_DAYS_DEFAULT;
        $filtersOnCost = self::TAB_VALUATION === $tab && self::usesCost($method);
        $withoutCostOnly = $withoutCostOnly && $filtersOnCost;
        $kept = (self::TAB_ROTATION === $tab ? ['dir' => $descending ? 'desc' : 'asc'] : []) + $methodParameters
            + (self::TAB_DORMANT === $tab && self::DORMANT_DAYS_DEFAULT !== $dormantDays ? ['days' => $dormantDays] : [])
            + ($withoutCostOnly ? ['without_cost' => 1] : []);
        $offset = ($page - 1) * self::PER_PAGE;
        $total = null;
        $totalSelling = null;
        $withoutCostCount = 0;

        if (self::TAB_VALUATION === $tab) {
            ['count' => $count, 'value' => $total, 'selling_value' => $selling, 'without_cost' => $withoutCostCount] = $this->valuationTotals($currencyId, $locale, $method);
            $totalSelling = self::METHOD_COST === $method ? $selling : null;
            $rows = $this->valuationRows($currencyId, $locale, $offset, $method, $withoutCostOnly);
        } elseif (self::TAB_ROTATION === $tab) {
            $parameters = $this->salesParameters($range, $locale);
            $rows = $this->page($this->rotationSql().' ORDER BY rotation '.($descending ? 'DESC' : 'ASC').', sold DESC, ref, t.id', $parameters, $offset);
            // The rotation of the whole stock is computed once: the number of rows comes with the page, and is only counted apart for a page past the last one.
            $count = [] === $rows && $page > 1
                ? $this->scalar('SELECT COUNT(*) FROM ('.$this->rotationSql().') AS sub', $parameters)
                : (int) ($rows[0]['listed'] ?? 0);
        } else {
            $now = new \DateTimeImmutable();
            $dormantRange = new DateRange($now->modify('-'.$dormantDays.' days'), $now, DateRange::PRESET_CUSTOM);
            $count = $this->scalar('SELECT COUNT(*) FROM ('.$this->dormantSql($currencyId, $method).') AS sub', $this->salesParameters($dormantRange, $locale));
            $rows = $this->page($this->dormantSql($currencyId, $method).' ORDER BY quantity DESC, ref, pse.id', $this->salesParameters($dormantRange, $locale), $offset);
        }

        // The totals and the number stay those of the whole stock; only the pages follow the filtered list.
        $listed = $withoutCostOnly ? $withoutCostCount : $count;

        return new StockReport(
            tab: $tab,
            range: $range,
            tabs: $this->tabs($tab, $range, $methodParameters, $withOverstockTab),
            method: $method,
            methodOptions: self::TAB_ROTATION === $tab || !$mayUseCost ? [] : $this->methodOptions($tab, $range, $method),
            periodOptions: self::TAB_ROTATION !== $tab ? [] : $this->periodOptions->build($range, self::ROUTES[$tab], $kept),
            formUrl: $this->urls->generate(self::ROUTES[$tab]),
            rows: $rows,
            pagination: [
                'route' => self::ROUTES[$tab],
                'params' => ReportScreen::periodParameters($range) + $kept,
                'current' => $page,
                'last' => max(1, (int) ceil($listed / self::PER_PAGE)),
                'total' => $listed,
            ],
            totalValue: $total,
            currencyCode: (string) Currency::getDefaultCurrency()->getCode(),
            direction: $descending ? 'desc' : 'asc',
            sortUrl: self::TAB_ROTATION === $tab ? $this->urls->generate(self::ROUTES[$tab], ReportScreen::periodParameters($range) + ['dir' => $descending ? 'asc' : 'desc']) : null,
            export: $this->screen->export(self::EXPORT_REFS[$tab], $range->from, $range->to, $locale),
            totalSellingValue: $totalSelling,
            withoutCostCount: $withoutCostCount,
            withoutCostOnly: $withoutCostOnly,
            withoutCostUrl: $filtersOnCost ? $this->urls->generate(self::ROUTE_VALUATION, $withoutCostOnly ? [] : ['without_cost' => 1]) : null,
        );
    }

    /**
     * The cost of a unit when it is known, else its selling price excl. tax (the promotion when
     * it is on): the account of a shop is not made from selling prices, the screen says so. NULL
     * when neither is known: the line has no value, it is not worth zero.
     */
    private static function unitValueSql(string $method): string
    {
        $price = 'IF(pse.promo = 1 AND pp.promo_price IS NOT NULL, pp.promo_price, pp.price)';

        return self::usesCost($method) ? 'COALESCE('.self::costSql().', '.$price.')' : $price;
    }

    /** Whether the line is valued at its cost: 1 or 0, as a column. */
    private static function fromCostSql(string $method): string
    {
        return self::usesCost($method) ? '('.self::costSql().') IS NOT NULL' : '0';
    }

    private static function usesCost(string $method): bool
    {
        return self::METHOD_COST === $method && null !== self::costSql();
    }

    /**
     * The reference cost of the margins (the purchase price, else the price of the main supplier),
     * read by the core; on a core before 3.5.0, the purchase price alone, or nothing at all.
     */
    private static function costSql(): ?string
    {
        if (method_exists(ReferenceCostProvider::class, 'sqlExpression')) { // @phpstan-ignore function.alreadyNarrowedType
            return ReferenceCostProvider::sqlExpression('pse');
        }

        return method_exists(ProductSaleElements::class, 'getPurchasePrice') ? 'pse.purchase_price' : null; // @phpstan-ignore function.alreadyNarrowedType
    }

    private function valuationFrom(): string
    {
        return ' FROM product_sale_elements pse
            JOIN product p ON p.id = pse.product_id
            LEFT JOIN product_i18n pi ON pi.id = p.id AND pi.locale = :locale
            LEFT JOIN product_price pp ON pp.product_sale_elements_id = pse.id AND pp.currency_id = :currency
            WHERE p.virtual = 0 AND p.is_bundle = 0 AND pse.quantity > 0';
    }

    /** At cost, a line without cost has no value: no fallback on the selling price, which has its own column. */
    private static function valuationUnitSql(string $method): string
    {
        return self::usesCost($method) ? '('.self::costSql().')' : self::unitValueSql($method);
    }

    /** The value of a line, rounded as the export does, so that the totals are the sums of the columns. */
    private static function lineValueSql(string $unitValue): string
    {
        return 'ROUND(pse.quantity * '.$unitValue.', 2)';
    }

    /**
     * @return array{count: int, value: float, selling_value: float, without_cost: int}
     */
    private function valuationTotals(int $currencyId, string $locale, string $method): array
    {
        $withoutCost = self::usesCost($method) ? 'COALESCE(SUM(('.self::costSql().') IS NULL), 0)' : '0';
        $statement = Propel::getConnection()->prepare('SELECT COUNT(*) AS count, '.$withoutCost.' AS without_cost,
                COALESCE(SUM('.self::lineValueSql(self::valuationUnitSql($method)).'), 0) AS value,
                COALESCE(SUM('.self::lineValueSql(self::unitValueSql(self::METHOD_SELLING)).'), 0) AS selling_value'
            .$this->valuationFrom());
        $statement->execute([':currency' => $currencyId, ':locale' => $locale]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return ['count' => (int) $row['count'], 'value' => (float) $row['value'], 'selling_value' => (float) $row['selling_value'], 'without_cost' => (int) $row['without_cost']];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function valuationRows(int $currencyId, string $locale, int $offset, string $method, bool $withoutCostOnly): array
    {
        $unitValue = self::valuationUnitSql($method);
        $sql = 'SELECT pse.ref, p.id AS product_id, pi.title, pse.quantity, '.$unitValue.' AS unit_value,
                '.self::fromCostSql($method).' AS from_cost, '.self::lineValueSql($unitValue).' AS value,
                '.self::lineValueSql(self::unitValueSql(self::METHOD_SELLING)).' AS selling_value'
            .$this->valuationFrom().($withoutCostOnly ? ' AND ('.self::costSql().') IS NULL' : '').' ORDER BY value DESC, pse.ref, pse.id';

        return $this->page($sql, [':currency' => $currencyId, ':locale' => $locale], $offset);
    }

    /**
     * The orders of the period whose status stands for paid, processing or sent, for an order line named op.
     * A custom status stands for the code it declares as its equivalent (a native one for its own), as the
     * core reads it: a sale in a status equivalent to paid is a sale, as in the margins and the forecast.
     */
    private function salesJoin(): string
    {
        return 'JOIN `order` o ON o.id = op.order_id AND o.created_at BETWEEN :from AND :to
            JOIN order_status os ON os.id = o.status_id
                AND IF(os.protected_status = 1, os.code, COALESCE(NULLIF(os.equivalent_code, \'\'), os.code)) IN ('.$this->statusPlaceholders().')';
    }

    /**
     * The quantity sold in the period by the combination named $combination, zero when it sold nothing.
     * A line is the sale of the combination whose id it kept; the lines that name none (the wrappings,
     * the orders of the oldest versions) or one that is gone (the combinations generated again) are matched
     * by reference, so that two combinations sharing a reference do not share the sales of the lines that do
     * name them.
     */
    private function soldSql(string $combination): string
    {
        return 'COALESCE((SELECT SUM(op.quantity) FROM order_product op '.$this->salesJoin().' WHERE op.product_sale_elements_id = '.$combination.'.id), 0)
            + COALESCE((SELECT SUM(op.quantity) FROM order_product op '.$this->salesJoin().' WHERE op.product_sale_elements_ref = '.$combination.'.ref AND NOT EXISTS (SELECT 1 FROM product_sale_elements named WHERE named.id = op.product_sale_elements_id)), 0)';
    }

    /**
     * The condition that the combination named $combination has no sale in the period.
     */
    private function withoutSaleSql(string $combination): string
    {
        return 'NOT EXISTS (SELECT 1 FROM order_product op '.$this->salesJoin().' WHERE op.product_sale_elements_id = '.$combination.'.id)
            AND NOT EXISTS (SELECT 1 FROM order_product op '.$this->salesJoin().' WHERE op.product_sale_elements_ref = '.$combination.'.ref AND NOT EXISTS (SELECT 1 FROM product_sale_elements named WHERE named.id = op.product_sale_elements_id))';
    }

    private function statusPlaceholders(): string
    {
        return implode(', ', array_map(static fn (int $index): string => ':status'.$index, array_keys(self::SALE_STATUS_CODES)));
    }

    /**
     * @return array<string, mixed>
     */
    private function salesParameters(DateRange $range, string $locale): array
    {
        $parameters = [':from' => $range->fromSql(), ':to' => $range->toSql(), ':locale' => $locale];
        foreach (self::SALE_STATUS_CODES as $index => $code) {
            $parameters[':status'.$index] = $code;
        }

        return $parameters;
    }

    /**
     * Rotation = sold / average stock, the average stock being estimated as the stock now plus
     * half of what sold since: the screen says it is an estimate. A combination without sale in
     * the period turns over zero times and is listed, unless it has no stock either.
     */
    private function rotationSql(): string
    {
        // The sales are read per combination, by the index of the order line: a join to
        // a grouped subquery has no key and took 108 s over 100,000 combinations and as many lines.
        return 'SELECT t.ref, t.product_id, pi.title, t.quantity, t.sold,
                t.sold / NULLIF(t.quantity + t.sold / 2, 0) AS rotation, COUNT(*) OVER () AS listed
            FROM (
                SELECT pse.id, pse.ref, pse.product_id, pse.quantity, '.$this->soldSql('pse').' AS sold
                FROM product_sale_elements pse
                JOIN product p ON p.id = pse.product_id
                WHERE p.virtual = 0 AND p.is_bundle = 0
            ) t
            LEFT JOIN product_i18n pi ON pi.id = t.product_id AND pi.locale = :locale
            WHERE t.sold > 0 OR t.quantity > 0';
    }

    private function dormantSql(int $currencyId, string $method): string
    {
        return 'SELECT pse.ref, p.id AS product_id, pi.title, pse.quantity, '.self::unitValueSql($method).' AS unit_value,
                '.self::fromCostSql($method).' AS from_cost, pse.quantity * '.self::unitValueSql($method).' AS value
            FROM product_sale_elements pse
            JOIN product p ON p.id = pse.product_id
            LEFT JOIN product_i18n pi ON pi.id = p.id AND pi.locale = :locale
            LEFT JOIN product_price pp ON pp.product_sale_elements_id = pse.id AND pp.currency_id = '.$currencyId.'
            WHERE p.virtual = 0 AND p.is_bundle = 0 AND '.$this->withoutSaleSql('pse');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function scalar(string $sql, array $parameters): int
    {
        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute($parameters);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function page(string $sql, array $parameters, int $offset): array
    {
        $statement = Propel::getConnection()->prepare($sql.' LIMIT :limit OFFSET :offset');
        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, \is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', self::PER_PAGE, \PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * The two ways to value the stock, on the valuation and the dormant stock tabs.
     *
     * @return list<array{value: string, label: string, active: bool, url: string}>
     */
    private function methodOptions(string $tab, DateRange $range, string $method): array
    {
        $labels = [
            self::METHOD_COST => self::TAB_VALUATION === $tab ? $this->translator->trans('Cost') : $this->translator->trans('Cost, else selling price'),
            self::METHOD_SELLING => $this->translator->trans('Selling price excl. tax'),
        ];
        $parameters = self::TAB_VALUATION === $tab ? [] : ReportScreen::periodParameters($range);

        $options = [];
        foreach ($labels as $value => $label) {
            $options[] = [
                'value' => $value,
                'label' => $label,
                'active' => $value === $method,
                'url' => $this->urls->generate(self::ROUTES[$tab], self::METHOD_SELLING === $value ? $parameters + ['method' => $value] : $parameters),
            ];
        }

        return $options;
    }

    /**
     * The tab bar shared by the stock screens and the overstock one. The overstock tab is for the
     * administrators who may open that screen, and the core may not compute it at all.
     *
     * @param array<string, string> $methodParameters
     *
     * @return list<array{key: string, label: string, url: string, active: bool}>
     */
    public function tabs(string $current, ?DateRange $range, array $methodParameters, bool $withOverstockTab): array
    {
        $labels = [
            self::TAB_VALUATION => $this->translator->trans('Stock value'),
            self::TAB_ROTATION => $this->translator->trans('Stock rotation'),
            self::TAB_DORMANT => $this->translator->trans('Dormant stock'),
        ];
        $period = null === $range ? [] : ReportScreen::periodParameters($range);

        $tabs = [];
        foreach ($labels as $key => $label) {
            $tabs[] = [
                'key' => $key,
                'label' => $label,
                'url' => $this->urls->generate(self::ROUTES[$key], self::TAB_VALUATION === $key ? $methodParameters : (self::TAB_DORMANT === $key ? $methodParameters : []) + $period),
                'active' => $key === $current,
            ];
        }

        if ($withOverstockTab) {
            $tabs[] = [
                'key' => self::TAB_OVERSTOCK,
                'label' => $this->translator->trans('Overstock'),
                'url' => $this->urls->generate(OverstockScreens::ROUTE),
                'active' => self::TAB_OVERSTOCK === $current,
            ];
        }

        return $tabs;
    }
}
