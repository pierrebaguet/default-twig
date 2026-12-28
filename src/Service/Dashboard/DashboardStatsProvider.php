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

namespace BackOfficeDefaultTwigBundle\Service\Dashboard;

use BackOfficeDefaultTwigBundle\DTO\Dashboard\DashboardData;
use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;
use BackOfficeDefaultTwigBundle\DTO\Dashboard\Kpi;
use BackOfficeDefaultTwigBundle\Repository\CustomerRepository;
use BackOfficeDefaultTwigBundle\Repository\OrderRepository;
use BackOfficeDefaultTwigBundle\Repository\OrderReturnRepository;
use BackOfficeDefaultTwigBundle\Repository\ProductRepository;
use BackOfficeDefaultTwigBundle\Repository\PublicationRepository;
use BackOfficeDefaultTwigBundle\Repository\SubscriptionRepository;
use BackOfficeDefaultTwigBundle\Service\Bundle\UnsellableBundleCounter;
use BackOfficeDefaultTwigBundle\Service\Catalog\ProductFilters;
use BackOfficeDefaultTwigBundle\Service\I18n\MoneyFormatter;
use BackOfficeDefaultTwigBundle\Service\Listing\FolderListQuery;
use BackOfficeDefaultTwigBundle\Service\Order\OrderAccess;
use BackOfficeDefaultTwigBundle\Service\Order\UnpaidFollowupThreshold;
use BackOfficeDefaultTwigBundle\Service\Publication\ContentPublicationSupport;
use BackOfficeDefaultTwigBundle\Service\Publication\PublicationStateFilter;
use BackOfficeDefaultTwigBundle\Service\Purchasing\PurchasingSupport;
use BackOfficeDefaultTwigBundle\Service\Purchasing\ReplenishmentScreen;
use BackOfficeDefaultTwigBundle\Service\SearchLog\SearchLogContext;
use BackOfficeDefaultTwigBundle\Service\SearchLog\SearchLogScreens;
use BackOfficeDefaultTwigBundle\Service\Subscription\SubscriptionSupport;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;

/**
 * Composes every dashboard widget (KPIs, chart series, breakdowns, alerts) for
 * a given date range. Repository queries are cheap (indexed SUM/GROUP BY) so
 * we re-run them on every render; cache layer can be added later if needed.
 *
 * Each widget is gated on the ACL resource backing its data: an administrator
 * limited to the catalog gets the stock widget, not the revenue or the orders.
 * The gate skips the query too, so denied figures are never computed.
 */
final readonly class DashboardStatsProvider
{
    /**
     * How long a return request may wait for an answer before the dashboard says
     * so. A merchant who leaves a customer without a word for two days has an
     * angry customer, whatever the eventual answer is.
     */
    private const RETURN_FOLLOWUP_HOURS = 48;
    /**
     * How long a publication or withdrawal date may stay past with nothing acting on it
     * before the dashboard says so: the scheduled publication task runs every few minutes,
     * a day behind means it does not run at all.
     */
    private const PUBLICATION_FOLLOWUP_HOURS = 24;
    private const RECENT_ORDERS_LIMIT = 8;
    private const TOP_PRODUCTS_LIMIT = 5;
    /** Configuration variable holding how many rows the low stock panel lists. */
    public const LOW_STOCK_LIMIT_VARIABLE = 'dashboard_low_stock_limit';
    public const DEFAULT_LOW_STOCK_LIMIT = 5;
    public const MAX_LOW_STOCK_LIMIT = 100;

    public function __construct(
        private OrderRepository $orders,
        private OrderReturnRepository $returns,
        private ReturnEligibilityChecker $returnEligibility,
        private CustomerRepository $customers,
        private ProductRepository $products,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private SecurityContext $securityContext,
        private PeriodOptions $periodOptions,
        private OrderAccess $orderAccess,
        private MoneyFormatter $money,
        private PublicationRepository $publications,
        private ContentPublicationSupport $publicationSupport,
        private ClockInterface $clock,
        private UnsellableBundleCounter $unsellableBundles,
        private StockSettings $stockSettings,
        private SubscriptionSupport $subscriptionSupport,
        private SubscriptionRepository $subscriptions,
        private SearchLogScreens $searchLogScreens,
        private LoggerInterface $logger,
        private PurchasingSupport $purchasingSupport,
        private UnpaidFollowupThreshold $unpaidThreshold,
        // Null on a core without the replenishment: the service is left out of the container then.
        private ?ReplenishmentScreen $replenishment = null,
    ) {
    }

    /**
     * The rows of the low stock panel: the default when the shop never set one, or set
     * something the form would refuse.
     */
    public static function lowStockLimit(): int
    {
        $stored = ConfigQuery::read(self::LOW_STOCK_LIMIT_VARIABLE);
        $limit = filter_var(trim((string) $stored), \FILTER_VALIDATE_INT);

        return false !== $limit && $limit >= 0 && $limit <= self::MAX_LOW_STOCK_LIMIT ? $limit : self::DEFAULT_LOW_STOCK_LIMIT;
    }

    public function compute(DateRange $range, string $locale): DashboardData
    {
        $previous = $range->previous();
        $canViewOrders = $this->canView(AdminResources::ORDER);
        $canViewCustomers = $this->canView(AdminResources::CUSTOMER);
        $canViewProducts = $this->canView(AdminResources::PRODUCT);

        $kpis = [];

        if ($canViewOrders) {
            $revenue = $this->orders->getRevenue($range);
            $orderCount = $this->orders->countOrders($range);
            $previousRevenue = $this->orders->getRevenue($previous);
            $previousOrderCount = $this->orders->countOrders($previous);

            // The revenue counts the paid orders only: so does what it is divided by.
            $revenueOrderCount = $this->orders->countRevenueOrders($range);
            $previousRevenueOrderCount = $this->orders->countRevenueOrders($previous);
            $aov = $revenueOrderCount > 0 ? $revenue / $revenueOrderCount : 0.0;
            $previousAov = $previousRevenueOrderCount > 0 ? $previousRevenue / $previousRevenueOrderCount : 0.0;

            $kpis[] = new Kpi(
                label: $this->translator->trans('Revenue'),
                value: $this->formatCurrency($revenue, $locale),
                variationPercent: $this->variation($revenue, $previousRevenue),
                icon: 'bi-cash-stack',
                accent: 'primary',
                href: $this->urls->generate('admin.order.list'),
                testid: 'kpi-revenue',
            );
            $kpis[] = new Kpi(
                label: $this->translator->trans('Orders'),
                value: (string) $orderCount,
                variationPercent: $this->variation((float) $orderCount, (float) $previousOrderCount),
                icon: 'bi-cart-check',
                accent: 'info',
                href: $this->urls->generate('admin.order.list'),
                testid: 'kpi-orders',
            );
            $kpis[] = new Kpi(
                label: $this->translator->trans('Average order'),
                value: $this->formatCurrency($aov, $locale),
                variationPercent: $this->variation($aov, $previousAov),
                icon: 'bi-receipt',
                accent: 'success',
                testid: 'kpi-aov',
            );
        }

        // The monthly recurring revenue exists only on a core that carries the subscriptions,
        // for an administrator who may see them: one aggregate query.
        if ($this->subscriptionSupport->isAvailable() && $this->canView(SubscriptionSupport::RESOURCE)) {
            $kpis[] = new Kpi(
                label: $this->translator->trans('Monthly recurring revenue'),
                value: $this->formatCurrency($this->subscriptions->monthlyRecurringRevenue(), $locale),
                variationPercent: null,
                icon: 'bi-arrow-repeat',
                accent: 'info',
                href: $this->urls->generate('admin.subscription.list'),
                testid: 'kpi-mrr',
            );
        }

        if ($canViewCustomers) {
            $newCustomers = $this->customers->countNew($range);
            $previousNewCustomers = $this->customers->countNew($previous);

            $kpis[] = new Kpi(
                label: $this->translator->trans('New customers'),
                value: (string) $newCustomers,
                variationPercent: $this->variation((float) $newCustomers, (float) $previousNewCustomers),
                icon: 'bi-person-plus',
                accent: 'warning',
                href: $this->urls->generate('admin.customers'),
                testid: 'kpi-new-customers',
            );
        }

        $recentOrders = $canViewOrders ? $this->loadRecentOrders() : [];
        $searchSummary = $this->searchSummary();
        $lowStockThreshold = $this->stockSettings->lowStockThreshold();
        $unsellableBundles = $canViewProducts ? $this->unsellableBundles->count() : 0;

        return new DashboardData(
            range: $range,
            kpis: $kpis,
            chart: $canViewOrders ? $this->orders->getDailyBuckets($range, $locale) : ['labels' => [], 'revenue' => []],
            statusBreakdown: $canViewOrders ? $this->orders->getStatusBreakdown($locale) : [],
            recentOrders: $recentOrders,
            recentOrderAmounts: $this->orders->findTotalAmountByOrder(
                array_map(static fn (Order $order): int => (int) $order->getId(), $recentOrders),
            ),
            // Top sellers expose order amounts, so they follow the orders resource.
            topProducts: $canViewOrders ? $this->products->findTopSellers($range, self::TOP_PRODUCTS_LIMIT, $locale) : [],
            lowStockProducts: $canViewProducts ? $this->products->findLowStock($lowStockThreshold, self::lowStockLimit(), $locale) : [],
            lowStockThreshold: $lowStockThreshold,
            alerts: $this->buildAlerts($canViewOrders),
            periodOptions: $this->periodOptions->build($range, 'admin.home'),
            locale: $locale,
            currencyCode: (string) Currency::getDefaultCurrency()->getCode(),
            showRevenueChart: $canViewOrders,
            showOrderStatus: $canViewOrders,
            showRecentOrders: $canViewOrders,
            showTopProducts: $canViewOrders,
            // A limit of 0 lists no product: the panel is left out, not shown as "All products in stock".
            showLowStock: $canViewProducts && (self::lowStockLimit() > 0 || $unsellableBundles > 0),
            unsellableBundles: $unsellableBundles,
            // The list of the bundles, online: the ones that cannot be ordered are among them.
            unsellableBundlesUrl: $this->urls->generate('admin.products.default', ['bundle' => ProductFilters::TRISTATE_WITH, 'visible' => ProductFilters::TRISTATE_WITH]),
            showSearches: null !== $searchSummary,
            topSearchedTerms: $searchSummary['terms'] ?? [],
            searchesWithoutResults: $searchSummary['searchesWithoutResults'] ?? 0,
            searchLogOff: $searchSummary['collectionOff'] ?? false,
            purchasing: $this->purchasingSummary(),
        );
    }

    /**
     * The search card of the last seven days, whatever the period of the dashboard: null without
     * the permission, on a core without the search log, or when the log cannot be read (a base
     * not yet updated), so that the home page never fails for it.
     *
     * @return array{terms: list<array{term: string, language: string, searches: int}>, searchesWithoutResults: int, collectionOff: bool}|null
     */
    private function searchSummary(): ?array
    {
        if (!SearchLogContext::coreHasSearchLog() || !$this->canView(SearchLogContext::RESOURCE)) {
            return null;
        }

        try {
            return $this->searchLogScreens->dashboardSummary();
        } catch (\Throwable $exception) {
            $this->logger->error('The search card of the dashboard could not be computed: {exception}.', ['exception' => $exception::class]);

            return null;
        }
    }

    /**
     * The purchasing card: the articles to order and the late supplier orders, the figures of the
     * "To order" screen. Null without a first supplier or without the right on the supplier
     * orders, so that a shop that does not buy through Thelia sees nothing new.
     *
     * @return array{to_order: int, late_orders: int, to_order_url: string, late_orders_url: string|null}|null
     */
    private function purchasingSummary(): ?array
    {
        if (null === $this->replenishment || !$this->purchasingSupport->hasSuppliers() || !$this->canView(ReplenishmentScreen::RESOURCE)) {
            return null;
        }

        return $this->replenishment->dashboard();
    }

    private function canView(string $resource): bool
    {
        return $this->securityContext->isGranted(['ADMIN'], [$resource], [], [AccessManager::VIEW]);
    }

    /**
     * @return list<Order>
     */
    private function loadRecentOrders(): array
    {
        // The newest orders are found on the index of their creation date first, then read with
        // their customer: joined from the start, the database walks the customers and sorts every
        // order of the shop for eight rows (over a second at 200,000 orders).
        $newest = OrderQuery::create();
        $this->orderAccess->restrict($newest);
        $ids = $newest
            ->orderByCreatedAt(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->limit(self::RECENT_ORDERS_LIMIT)
            ->select(['Id'])
            ->find()
            ->getData();

        if ([] === $ids) {
            return [];
        }

        return array_values(iterator_to_array(
            OrderQuery::create()
                ->filterById(array_map('intval', $ids), Criteria::IN)
                ->joinWithCustomer()
                ->orderByCreatedAt(Criteria::DESC)
                ->orderById(Criteria::DESC)
                ->find(),
        ));
    }

    /**
     * @return list<array{label: string, count: int, href: ?string, icon: string, level: string}>
     */
    private function buildAlerts(bool $canViewOrders): array
    {
        $alerts = [];

        if (!$canViewOrders) {
            return $this->appendPublicationAlerts($this->appendReturnAlert($alerts));
        }

        $age = $this->unpaidThreshold->current();
        $unpaid = $this->orders->countUnpaidPast($age);
        if ($unpaid > 0) {
            $alerts[] = [
                'label' => $this->translator->trans('%count% unpaid orders over %hours%h', ['%count%' => $unpaid, '%hours%' => $age->shortestHours()]),
                'count' => $unpaid,
                'href' => $this->urls->generate('admin.order.list', ['status_ids' => $this->orders->unpaidStatusIds()]),
                'icon' => 'bi-exclamation-triangle-fill',
                'level' => 'danger',
            ];
        }

        $awaiting = $this->orders->countAwaitingShipment();
        if ($awaiting > 0) {
            $alerts[] = [
                'label' => $this->translator->trans('%count% orders awaiting shipment', ['%count%' => $awaiting]),
                'count' => $awaiting,
                'href' => $this->urls->generate('admin.order.list', ['status_ids' => $this->orders->awaitingShipmentStatusIds()]),
                'icon' => 'bi-truck',
                'level' => 'info',
            ];
        }

        return $this->appendPublicationAlerts($this->appendReturnAlert($alerts));
    }

    /**
     * The contents and folders whose publication or withdrawal date passed more than a
     * day ago with nothing acting on it, a sign the scheduled publication task does not
     * run. The link opens the list that holds the one waiting the longest, filtered on the
     * rows in that case. Only on a core with the publication: one count query per type the
     * admin may view, and one more for the link when the count is not zero. Each reads the
     * publication date OR the withdrawal date, a condition that the index of either column
     * does not serve alone: the database may combine both indexes or scan the table.
     *
     * @param list<array{label: string, count: int, href: ?string, icon: string, level: string}> $alerts
     *
     * @return list<array{label: string, count: int, href: ?string, icon: string, level: string}>
     */
    private function appendPublicationAlerts(array $alerts): array
    {
        if (!$this->publicationSupport->isAvailable()) {
            return $alerts;
        }

        $now = $this->clock->now();
        $before = $now->modify(\sprintf('-%d hours', self::PUBLICATION_FOLLOWUP_HOURS));
        $filter = [FolderListQuery::PUBLICATION_STATE_PARAMETER => PublicationStateFilter::Overdue->value];

        if ($this->canView(AdminResources::CONTENT) && ($contents = $this->publications->countOverdueContents($now, $before)) > 0) {
            $alerts[] = [
                'label' => $this->translator->trans(
                    // A content also stays behind when the task runs and refuses it (empty body in
                    // the default language): the label names both causes.
                    $contents === 1
                        ? '%count% content has a scheduled date passed for over a day: the content:publish-scheduled task does not run, or refused to publish it.'
                        : '%count% contents have a scheduled date passed for over a day: the content:publish-scheduled task does not run, or refused to publish them.',
                    ['%count%' => $contents],
                ),
                'count' => $contents,
                'href' => $this->urls->generate('admin.folders.default', ['folder_id' => (int) $this->publications->folderOfTheOldestOverdueContent($now, $before)] + $filter),
                'icon' => 'bi-clock-history',
                'level' => 'warning',
            ];
        }

        if ($this->canView(AdminResources::FOLDER) && ($folders = $this->publications->countOverdueFolders($now, $before)) > 0) {
            $alerts[] = [
                'label' => $this->translator->trans(
                    $folders === 1
                        ? '%count% folder has a scheduled date passed for over a day: is the content:publish-scheduled task running?'
                        : '%count% folders have a scheduled date passed for over a day: is the content:publish-scheduled task running?',
                    ['%count%' => $folders],
                ),
                'count' => $folders,
                'href' => $this->urls->generate('admin.folders.default', ['folder_id' => (int) $this->publications->parentOfTheOldestOverdueFolder($now, $before)] + $filter),
                'icon' => 'bi-clock-history',
                'level' => 'warning',
            ];
        }

        return $alerts;
    }

    /**
     * The requests waiting for an answer, when the shop runs returns and the
     * administrator is allowed to see them. One indexed count query.
     *
     * @param list<array{label: string, count: int, href: ?string, icon: string, level: string}> $alerts
     *
     * @return list<array{label: string, count: int, href: ?string, icon: string, level: string}>
     */
    private function appendReturnAlert(array $alerts): array
    {
        if (!$this->returnEligibility->isFeatureEnabled() || !$this->canView(AdminResources::ORDER_RETURN)) {
            return $alerts;
        }

        $pending = $this->returns->countPendingOlderThan(self::RETURN_FOLLOWUP_HOURS);

        if ($pending === 0) {
            return $alerts;
        }

        $alerts[] = [
            'label' => $this->translator->trans(
                $pending === 1 ? '%count% return request waiting for over 48h' : '%count% return requests waiting for over 48h',
                ['%count%' => $pending],
            ),
            'count' => $pending,
            'href' => $this->urls->generate('admin.order-return.list', ['status_ids' => $this->returns->pendingStatusIds()]),
            'icon' => 'bi-arrow-return-left',
            'level' => 'warning',
        ];

        return $alerts;
    }

    private function variation(float $current, float $previous): ?float
    {
        if ($previous <= 0.0) {
            return $current > 0.0 ? null : 0.0;
        }

        return (($current - $previous) / $previous) * 100;
    }

    private function formatCurrency(float $amount, string $locale): string
    {
        return $this->money->format($amount, $locale);
    }
}
