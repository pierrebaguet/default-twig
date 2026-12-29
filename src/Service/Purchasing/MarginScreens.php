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

use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Bundle\BundleCore;
use BackOfficeDefaultTwigBundle\Service\Dashboard\PeriodOptions;
use BackOfficeDefaultTwigBundle\Service\Report\ReportScreen;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Catalog\Bundle\Exception\InvalidBundleCompositionException;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Domain\Purchasing\Enum\MarginGrouping;
use Thelia\Domain\Purchasing\Margin\Margin;
use Thelia\Domain\Purchasing\Margin\MarginCalculator;
use Thelia\Domain\Purchasing\Margin\OrderMargin;
use Thelia\Domain\Purchasing\Margin\PriceFromCost;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Model\Currency;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * What the back office shows of the margins: the report of a period, the margin of an order,
 * and the cost of the combinations a product sheet computes its live margins from. All of it
 * only for the administrators who hold the right on the purchase prices and margins, and only
 * on a core that computes margins: null otherwise, and the screen shows nothing.
 */
final readonly class MarginScreens
{
    /** AdminResources::PURCHASE_PRICE, spelled out so the theme still boots on a core without it. */
    public const RESOURCE = 'admin.purchase-price';

    public const ROUTE = 'admin.reports.margin';

    private const ROWS_PER_PAGE = 25;

    private const EXPORT_REFS = [
        'product' => 'thelia.export.margin_by_product',
        'category' => 'thelia.export.margin_by_category',
        'supplier' => 'thelia.export.margin_by_supplier',
    ];

    public function __construct(
        private AdminAccessChecker $access,
        private AdminSaleUnitScope $saleUnitScope,
        private PeriodOptions $periodOptions,
        private ReportScreen $screen,
        private UrlGeneratorInterface $urls,
        private BundleCore $bundles,
        private PortfolioAccess $portfolio,
    ) {
    }

    public static function coreComputesMargins(): bool
    {
        return class_exists(MarginCalculator::class);
    }

    public static function coreComputesPrices(): bool
    {
        return class_exists(PriceFromCost::class);
    }

    /**
     * Whether the administrator may fix prices from the cost: the right on the purchase prices
     * and the right to write the products, on a core that computes prices from the cost. Never
     * an administrator restricted to some sale units: the prices hold for every sale unit.
     */
    public function mayPriceFromCost(): bool
    {
        return self::coreComputesPrices()
            && $this->mayView()
            && $this->access->can('admin.product', AccessManager::UPDATE)
            && !$this->saleUnitScope->isRestricted();
    }

    public function mayView(): bool
    {
        return self::coreComputesMargins() && $this->access->canView(self::RESOURCE);
    }

    public static function grouping(?string $requested): string
    {
        return \array_key_exists((string) $requested, self::EXPORT_REFS) ? (string) $requested : 'category';
    }

    /**
     * The rows are those of the page, the total the one of the whole period.
     *
     * @return array<string, mixed>
     */
    public function report(DateRange $range, string $grouping, string $locale, int $page = 1): array
    {
        $by = MarginGrouping::from($grouping);
        // By position: a core that predates the portfolio scope ignores one argument too many, not an unknown name.
        $rows = (new MarginCalculator())->report($range->from, $range->to, $by, $this->saleUnitScope->allowedSaleUnitIds(), $locale, $this->portfolio->scopeAdminId());
        $kept = ['by' => $grouping];
        $lastPage = max(1, (int) ceil(\count($rows) / self::ROWS_PER_PAGE));
        $page = min(max(1, $page), $lastPage);

        return [
            'rows' => \array_slice($rows, ($page - 1) * self::ROWS_PER_PAGE, self::ROWS_PER_PAGE),
            'total' => MarginCalculator::totalOf($rows, $by),
            'pagination' => [
                'route' => self::ROUTE,
                'params' => ReportScreen::periodParameters($range) + $kept,
                'current' => $page,
                'last' => $lastPage,
            ],
            'grouping' => $grouping,
            'range' => $range,
            'currency' => (string) Currency::getDefaultCurrency()->getCode(),
            'periodOptions' => $this->periodOptions->build($range, self::ROUTE, $kept),
            'groupings' => array_map(fn (string $value): array => [
                'value' => $value,
                'active' => $value === $grouping,
                'url' => $this->urls->generate(self::ROUTE, ReportScreen::periodParameters($range) + ['by' => $value]),
            ], array_keys(self::EXPORT_REFS)),
            'formUrl' => $this->urls->generate(self::ROUTE),
            'formFields' => $kept,
            'export' => $this->screen->export(self::EXPORT_REFS[$grouping], $range->from, $range->to, $locale),
        ];
    }

    /**
     * The margin of an order, null for an administrator without the right or on an older core.
     */
    public function ofOrder(int $orderId): ?OrderMargin
    {
        return $this->mayView() ? (new MarginCalculator())->forOrder($orderId) : null;
    }

    /**
     * Whether the margin of an order is only indicative: the report counts the paid orders
     * (paid, processing, sent) and an order refunded was paid, so the others are not paid yet.
     */
    public function isIndicative(int $statusId): bool
    {
        return !\in_array($statusId, OrderStatusQuery::getPaidStatusIdList(), true)
            && !\in_array($statusId, OrderStatusQuery::getRefundedStatusIdList(), true);
    }

    /**
     * The cost of each combination of the grid and the margin of its price and of its sale price,
     * by sale element id, for the combinations that have a cost. The prices are excluding taxes,
     * in the default currency: null for another currency, whose prices are not the ones the
     * cost is in, and for an administrator without the right. A bundle has no cost of its own:
     * its combinations show the sum of the costs of its default composition, as an order of it
     * would freeze it.
     *
     * @param list<array{id: int, price: float|string|null, sale_price: float|string|null}> $rows
     *
     * @return array<int, array{cost: string, price: Margin|null, salePrice: Margin|null}>|null
     */
    public function ofCombinations(array $rows, bool $defaultCurrency, ?int $bundleProductId = null): ?array
    {
        if (!$defaultCurrency) {
            return null;
        }

        $costs = null === $bundleProductId
            ? $this->costsOf(array_map(static fn (array $row): int => (int) $row['id'], $rows))
            : $this->bundleCostsOf($bundleProductId, array_map(static fn (array $row): int => (int) $row['id'], $rows));

        if (null === $costs) {
            return null;
        }

        $margins = [];

        foreach ($rows as $row) {
            $cost = $costs[(int) $row['id']] ?? null;

            if (null === $cost) {
                continue;
            }

            $margins[(int) $row['id']] = [
                'cost' => $cost,
                'price' => self::ofPrice($row['price'], $cost),
                'salePrice' => self::ofPrice($row['sale_price'], $cost),
            ];
        }

        return $margins;
    }

    private static function ofPrice(float|string|null $price, string $cost): ?Margin
    {
        return null === $price || '' === $price ? null : MarginCalculator::ofPrice(number_format((float) $price, 6, '.', ''), $cost);
    }

    /**
     * The cost of a bundle, the same for each of its combinations: the sum of the costs of the
     * components of its default composition, null as soon as one of them has none.
     *
     * @param list<int> $saleElementsIds
     *
     * @return array<int, string|null>|null
     */
    private function bundleCostsOf(int $bundleProductId, array $saleElementsIds): ?array
    {
        if (!$this->mayView()) {
            return null;
        }

        $cost = null;

        if ($this->bundles->isAvailable()) {
            try {
                $composition = $this->bundles->resolver()->resolve($bundleProductId);
            } catch (InvalidBundleCompositionException) {
                $composition = null;
            }

            $quantities = [];

            foreach ($this->bundles->items()->forBundles([$bundleProductId])[$bundleProductId] ?? [] as $item) {
                $quantity = (float) ($composition?->quantityOf((int) $item->getId()) ?? 0);

                if ($quantity > 0 && null !== $item->getProductSaleElementsId()) {
                    $id = (int) $item->getProductSaleElementsId();
                    $quantities[$id] = ($quantities[$id] ?? 0.0) + $quantity;
                }
            }

            $cost = (new ReferenceCostProvider(new CurrencyConverter()))->forComposition($quantities);
        }

        return array_fill_keys($saleElementsIds, $cost);
    }

    /**
     * The reference cost of each combination, by sale element id, for the margins the product
     * sheet computes as the price is typed; null for an administrator without the right.
     *
     * @param list<int> $saleElementsIds
     *
     * @return array<int, string|null>|null
     */
    public function costsOf(array $saleElementsIds): ?array
    {
        if (!$this->mayView()) {
            return null;
        }

        return (new ReferenceCostProvider(new CurrencyConverter()))->forSaleElements($saleElementsIds);
    }

    /**
     * The stored prices, excluding taxes and in the default currency, that are under the cost of
     * their combination: the reference of the combination and, for each of its two prices, whether
     * it is a loss. A promotion price counts only while the combination is on promotion; a bundle
     * is compared with the cost of its default composition. Empty for
     * another currency, for a combination without cost and for an administrator without the right:
     * a loss is warned of, never blocked.
     *
     * @param list<int> $saleElementsIds
     *
     * @return list<array{reference: string, price: bool, salePrice: bool}>
     */
    public function belowCost(array $saleElementsIds, bool $defaultCurrency): array
    {
        if (!$defaultCurrency || [] === $saleElementsIds || !$this->mayPriceFromCost()) {
            return [];
        }

        $saleElementsRows = ProductSaleElementsQuery::create()->filterById($saleElementsIds, Criteria::IN)->joinWithProduct()->find();
        $costs = $this->costsOf($saleElementsIds) ?? [];

        // A bundle has no cost of its own: the cost of its composition, as its sheet shows it.
        foreach ($saleElementsRows as $saleElements) {
            if ($saleElements->getProduct()->getIsBundle()) {
                $costs[(int) $saleElements->getId()] = $this->bundleCostsOf((int) $saleElements->getProductId(), [(int) $saleElements->getId()])[(int) $saleElements->getId()] ?? null;
            }
        }

        $prices = [];

        foreach (ProductPriceQuery::create()
            ->filterByProductSaleElementsId($saleElementsIds, Criteria::IN)
            ->filterByCurrencyId(Currency::getDefaultCurrency()->getId())
            ->find() as $price) {
            $prices[(int) $price->getProductSaleElementsId()] = $price;
        }

        $losses = [];

        foreach ($saleElementsRows as $saleElements) {
            $id = (int) $saleElements->getId();
            $cost = $costs[$id] ?? null;
            $price = $prices[$id] ?? null;

            if (null === $cost || null === $price) {
                continue;
            }

            $priceLoss = PriceFromCost::isBelowCost(self::decimal($price->getPrice()), $cost);
            $salePriceLoss = (bool) $saleElements->getPromo() && PriceFromCost::isBelowCost(self::decimal($price->getPromoPrice()), $cost);

            if ($priceLoss || $salePriceLoss) {
                $losses[] = ['reference' => (string) $saleElements->getRef(), 'price' => $priceLoss, 'salePrice' => $salePriceLoss];
            }
        }

        return $losses;
    }

    private static function decimal(float|string|null $amount): string
    {
        if (null === $amount) {
            return '';
        }

        return \is_string($amount) ? $amount : number_format($amount, 6, '.', '');
    }
}
