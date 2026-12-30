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

namespace BackOfficeDefaultTwigBundle\Service\Purchasing;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Report\ReportScreen;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Purchasing\Margin\MarginDecimal;
use Thelia\Domain\Purchasing\Replenishment\OverstockCalculator;
use Thelia\Domain\Purchasing\Replenishment\OverstockRow;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Model\Currency;

/**
 * What the back office shows of the overstock: the items that cover more days of forecast sales than
 * the duration asked, the largest value of surplus first by default, a page at a time. The value
 * and the cost are for the administrators who hold the right on the purchase prices and margins;
 * the others read the days and the quantities only. The rows are the ones of the export.
 */
final readonly class OverstockScreens
{
    public const ROUTE = 'admin.reports.overstock';

    /** AdminResources::PRODUCT: the report reads the stock and the sales of the catalogue. */
    public const RESOURCE = 'admin.product';

    /** AdminResources::PURCHASE_PRICE, spelled out so the theme still boots on a core without it. */
    public const PRICE_RESOURCE = 'admin.purchase-price';

    public const SUPPLIER_ORDER_RESOURCE = 'admin.supplier-order';

    public const EXPORT_REF = 'thelia.export.overstock';

    public const PER_PAGE = 50;

    private const SORTS = ['value', 'coverage', 'surplus', 'reference'];

    public function __construct(
        private AdminAccessChecker $access,
        private AdminSaleUnitScope $saleUnitScope,
        private OverstockCalculator $calculator,
        private ReplenishmentSettings $settings,
        private ReportScreen $screen,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public static function coreComputesOverstock(): bool
    {
        return class_exists(OverstockCalculator::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function report(?string $days, ?string $sort, ?string $direction, int $page, string $locale): array
    {
        $default = $this->settings->overstockCoverageDays();
        $validDays = null !== $days && ctype_digit($days) && (int) $days >= 1 && (int) $days <= ReplenishmentSettings::MAXIMUM_DAYS;
        $coverageDays = $validDays ? (int) $days : $default;
        $showCosts = $this->access->canView(self::PRICE_RESOURCE);
        // The order of the values is a figure of its own: an administrator without the right on the
        // purchase prices gets the days of coverage, by default and when asking for the value.
        $asked = \in_array($sort, self::SORTS, true) && ($showCosts || 'value' !== $sort);
        $sort = $asked ? $sort : ($showCosts ? 'value' : 'coverage');
        $direction = $asked && 'asc' === $direction ? 'asc' : 'desc';
        $canOpenOrders = $this->access->can(self::SUPPLIER_ORDER_RESOURCE, AccessManager::VIEW);

        $rows = $this->calculator->compute($coverageDays, $this->saleUnitScope->allowedSaleUnitIds(), $locale);
        $rows = self::sorted($rows, $sort, $direction);
        $total = \count($rows);
        $lastPage = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $lastPage);
        $known = 0;
        $unknown = 0;
        $micro = 0;

        foreach ($rows as $row) {
            if (null === $row->surplusValue) {
                ++$unknown;

                continue;
            }

            ++$known;
            $micro += MarginDecimal::toMicro($row->surplusValue);
        }

        $query = ['days' => $coverageDays === $default ? null : $coverageDays, 'sort' => $sort, 'direction' => $direction];

        return [
            'currency' => (string) Currency::getDefaultCurrency()->getCode(),
            'days' => $coverageDays,
            'days_refused' => null !== $days && !$validDays,
            'default_days' => $default,
            'maximum_days' => ReplenishmentSettings::MAXIMUM_DAYS,
            'sort' => $sort,
            'direction' => $direction,
            'total' => $total,
            'show_costs' => $showCosts,
            'total_value' => $showCosts && $known > 0 ? MarginDecimal::fromMicro($micro) : null,
            'without_cost' => $unknown,
            'current_page' => $page,
            'last_page' => $lastPage,
            'route_params' => $query,
            'form_url' => $this->urls->generate(self::ROUTE),
            'sort_links' => $this->sortLinks($coverageDays === $default ? null : $coverageDays, $sort, $direction),
            'rows' => array_map(fn (OverstockRow $row): array => $this->present($row, $showCosts, $canOpenOrders), \array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE)),
            'export' => $this->screen->export(self::EXPORT_REF, new \DateTimeImmutable('today'), new \DateTimeImmutable('today'), $locale),
        ];
    }

    /**
     * @param list<OverstockRow> $rows
     *
     * @return list<OverstockRow>
     */
    private static function sorted(array $rows, string $sort, string $direction): array
    {
        if ('value' === $sort && 'desc' === $direction) {
            return $rows;
        }

        $key = static fn (OverstockRow $row): float|int|string|null => match ($sort) {
            'value' => null === $row->surplusValue ? null : MarginDecimal::toMicro($row->surplusValue),
            'coverage' => $row->coverageDays,
            'surplus' => $row->surplus,
            default => $row->reference,
        };

        usort($rows, static function (OverstockRow $a, OverstockRow $b) use ($key, $direction): int {
            $left = $key($a);
            $right = $key($b);

            // An unknown value goes last whichever way the column is sorted.
            if (null === $left || null === $right) {
                return (null === $left) <=> (null === $right) ?: $a->productSaleElementsId <=> $b->productSaleElementsId;
            }

            $order = $left <=> $right ?: $a->productSaleElementsId <=> $b->productSaleElementsId;

            return 'asc' === $direction ? $order : -$order;
        });

        return $rows;
    }

    /**
     * @return array<string, string> the address of each sortable column, flipping its direction when it is the one in use
     */
    private function sortLinks(?int $days, string $sort, string $direction): array
    {
        $links = [];

        foreach (self::SORTS as $column) {
            $next = $column === $sort && 'desc' === $direction ? 'asc' : ('reference' === $column && $column !== $sort ? 'asc' : 'desc');
            $links[$column] = $this->urls->generate(self::ROUTE, array_filter(['days' => $days, 'sort' => $column, 'direction' => $next], static fn (mixed $value): bool => null !== $value));
        }

        return $links;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(OverstockRow $row, bool $showCosts, bool $canOpenOrders): array
    {
        return [
            'reference' => $row->reference,
            'title' => $row->title,
            'url' => $this->urls->generate('admin.products.update', ['product_id' => $row->productId]),
            'stock' => $row->stock,
            'expected' => $row->expected,
            'in_draft' => $row->inDraft,
            'per_day' => $row->perDay,
            'coverage_days' => $row->coverageDays,
            'surplus' => $row->surplus,
            'cost' => $showCosts ? $row->cost : null,
            'value' => $showCosts ? $row->surplusValue : null,
            'orders' => array_map(fn ($order): array => [
                'reference' => $order->reference,
                'supplier' => $order->supplierName,
                'quantity' => $order->quantity,
                'expected_on' => $order->expectedOn,
                'url' => $canOpenOrders ? $this->urls->generate('admin.supplier_order.view', ['id' => $order->supplierOrderId]) : null,
            ], $row->openOrders),
        ];
    }
}
