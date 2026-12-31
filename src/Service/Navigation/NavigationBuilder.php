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

namespace BackOfficeDefaultTwigBundle\Service\Navigation;

use BackOfficeDefaultTwigBundle\DTO\Navigation\HiddenMenuEntries;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationBadge;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationEntry;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationGroup;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationMatch;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationSection;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationSlot;
use BackOfficeDefaultTwigBundle\Service\Purchasing\MarginScreens;
use BackOfficeDefaultTwigBundle\Service\Purchasing\PurchasingSupport;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The side menu of the back-office, as data: sections and entries the administrator may open,
 * the one he is on marked, the links the modules add through the `main.top-menu-*` hooks merged
 * into their section. The template only loops over the result.
 *
 * A section with no entry left after the rights and the conditions is not returned. An entry
 * keeps the right its screen asks for, so the menu never offers what the page would refuse.
 */
final readonly class NavigationBuilder
{
    private const ORDERS_SAID = '{0} No orders|{1} One order|]1,Inf[ %count% orders';

    public const SECTIONS = ['home', 'order', 'customer', 'catalog', 'purchasing', 'pricing', 'content', 'reports', 'tools', 'modules', 'configuration'];

    public const EXTENSIONS_HOOK = 'main.in-top-menu-items';

    private const ORDER = 'admin.order';

    private const QUOTE = 'admin.quote';

    private const PRODUCT = 'admin.product';

    private const CATEGORY = 'admin.category';

    private const CUSTOMER = 'admin.customer';

    private const COMPANY = 'admin.company';

    private const CREDIT = 'admin.customer.credit';

    private const NEWSLETTER = 'admin.newsletter';

    private const BRAND = 'admin.brand';

    private const SALES = 'admin.sales';

    private const COUPON = 'admin.coupon';

    private const PRICE_RULE = 'admin.catalog-price-rule';

    private const PRICING = 'admin.pricing';

    private const FOLDER = 'admin.folder';

    private const SEARCH_LOG = 'admin.search.log';

    private const EXPORT = 'admin.export';

    private const IMPORT = 'admin.import';

    private const TOOLS = 'admin.tools';

    private const MODULE = 'admin.module';

    private const MODULE_HOOK = 'admin.module-hook';

    private const CONFIGURATION = 'admin.configuration';

    private const SUBSCRIPTION = 'admin.subscription';

    private const ORDER_RETURN = 'admin.order-return';

    private const SUPPLIER = 'admin.supplier';
    private const SUPPLIER_ORDER = 'admin.supplier-order';

    public function __construct(
        private AuthorizationCheckerInterface $authorization,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private NavigationFacts $facts,
        private NavigationHooks $hooks,
        private PurchasingSupport $purchasing,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @param HiddenMenuEntries    $hidden what the shop leaves out of its menu; nothing by default
     *
     * @return list<NavigationGroup>
     */
    public function groups(string $path, array $query, string $locale, HiddenMenuEntries $hidden = new HiddenMenuEntries()): array
    {
        $sections = [];
        foreach (self::SECTIONS as $key) {
            // Not built at all: the orders are not counted for a section nobody sees.
            if ($hidden->hides(HiddenMenuEntries::sectionKey($key))) {
                continue;
            }

            $section = $this->rawSection($key, $locale)?->without($hidden);
            if (null !== $section) {
                $sections[$key] = $section;
            }
        }

        $sections = $this->resolve($sections, $path, $query);

        $groups = [
            new NavigationGroup('main', null, array_values(array_filter([
                $sections['home'] ?? null,
                $sections['order'] ?? null,
                $sections['customer'] ?? null,
                $sections['catalog'] ?? null,
                $sections['purchasing'] ?? null,
                $sections['pricing'] ?? null,
                $sections['content'] ?? null,
                new NavigationSlot(self::EXTENSIONS_HOOK, hiddenModules: $hidden->moduleCodes()),
                $sections['reports'] ?? null,
            ]))),
            new NavigationGroup('administration', $this->translator->trans('Administration'), array_values(array_filter([
                $sections['tools'] ?? null,
                $sections['modules'] ?? null,
                $sections['configuration'] ?? null,
            ]))),
        ];

        return array_values(array_filter($groups, static fn (NavigationGroup $group): bool => !$group->isEmpty()));
    }

    /**
     * The menu of an administrator who may open everything, with nothing hidden: what the shop
     * chooses from when it hides entries, whoever is choosing.
     *
     * @return list<NavigationGroup>
     */
    public function completeGroups(string $locale): array
    {
        return (new self(new EveryRight(), $this->translator, $this->urls, $this->facts, $this->hooks, $this->purchasing))->groups('', [], $locale);
    }

    /**
     * One section alone, for the pages that list the same things as the menu. Hiding an entry takes
     * it out of the menu and of nothing else: it is still in the section returned here.
     *
     * @param array<string, mixed> $query
     */
    public function section(string $key, string $path, array $query, string $locale): ?NavigationSection
    {
        $section = $this->rawSection($key, $locale);

        return null === $section ? null : $this->resolve([$key => $section], $path, $query)[$key];
    }

    private function rawSection(string $key, string $locale): ?NavigationSection
    {
        return match ($key) {
            'home' => $this->home(),
            'order' => $this->orders($locale),
            'customer' => $this->customers(),
            'catalog' => $this->catalog(),
            'purchasing' => $this->purchasing(),
            'pricing' => $this->pricing(),
            'content' => $this->content(),
            'reports' => $this->reports(),
            'tools' => $this->tools(),
            'modules' => $this->modules(),
            'configuration' => $this->configuration(),
            default => null,
        };
    }

    private function home(): NavigationSection
    {
        return new NavigationSection(
            'home',
            $this->translator->trans('Home'),
            'bi-house-door',
            url: $this->urls->generate('admin.home'),
            match: new NavigationMatch(exactPaths: ['/admin', '/admin/home']),
            testId: 'bo-nav-home',
        );
    }

    private function orders(string $locale): ?NavigationSection
    {
        $entries = [];
        $canViewOrders = $this->granted(self::ORDER);

        if ($canViewOrders) {
            $counts = $this->facts->orderCounts($locale);

            $entries[] = $this->entry(
                'All orders',
                'admin.order.list',
                new NavigationMatch(pathPrefixes: ['/admin/orders', '/admin/order/']),
                badge: new NavigationBadge(
                    $counts['total'],
                    $this->ordersSaid($counts['total']),
                    'bo-nav-order-count-total',
                ),
            );

            foreach ($counts['statuses'] as $status) {
                // The colour is the merchant's, printed in a style attribute: only a hex colour goes through.
                $color = 1 === preg_match('/^#(?:[0-9a-f]{3}){1,2}$/i', $status['color']) ? $status['color'] : null;

                $entries[] = new NavigationEntry(
                    $status['title'],
                    $this->urls->generate('admin.order.list', ['status_id' => $status['id']]),
                    new NavigationMatch(pathPrefixes: ['/admin/orders'], query: ['status_id' => (string) $status['id']]),
                    badge: new NavigationBadge(
                        $status['count'],
                        $this->ordersSaid($status['count']),
                        'bo-nav-order-count-'.$status['code'],
                        $color,
                    ),
                );
            }
        }

        $others = [];

        if ($this->granted(self::QUOTE)) {
            $others[] = $this->entry('Quotes', 'admin.quote.list', new NavigationMatch(pathPrefixes: ['/admin/quotes']), 'bo-nav-order-quotes');
        }

        if ($canViewOrders && ($this->facts->hasCompanies() || $this->facts->pendingApprovals() > 0)) {
            $pending = $this->facts->pendingApprovals();
            $others[] = $this->entry(
                'Orders to approve',
                'admin.order-approval.list',
                new NavigationMatch(pathPrefixes: ['/admin/order-approvals']),
                'bo-nav-order-approvals',
                badge: new NavigationBadge($pending, $this->ordersSaid($pending), 'bo-nav-order-approvals-count'),
            );
        }

        if ($this->granted(self::ORDER_RETURN) && $this->facts->returnsEnabled()) {
            $others[] = $this->entry('Returns', 'admin.order-return.list', new NavigationMatch(pathPrefixes: ['/admin/returns', '/admin/return/']), 'bo-nav-order-return');
        }

        if ($this->facts->subscriptionsAvailable() && $this->granted(self::SUBSCRIPTION)) {
            $others[] = $this->entry('Subscriptions', 'admin.subscription.list', new NavigationMatch(pathPrefixes: ['/admin/subscriptions']), 'bo-nav-subscription');
        }

        if ($this->granted(self::PRODUCT)) {
            $others[] = $this->entry('Preorders', 'admin.preorders.list', new NavigationMatch(pathPrefixes: ['/admin/preorders']), 'bo-nav-catalog-preorders');
        }

        if ([] !== $entries && [] !== $others) {
            $others[0] = $others[0]->withSeparatorBefore();
        }

        $fragments = $this->granted(self::ORDER) || $this->granted(self::QUOTE) ? $this->fragments('main.top-menu-order') : [];

        return $this->group('order', 'Orders', 'bi-cart3', [...$entries, ...$others, ...$fragments], 'bo-nav-order');
    }

    private function customers(): ?NavigationSection
    {
        $canViewCustomers = $this->granted(self::CUSTOMER);
        $entries = [];

        if ($canViewCustomers) {
            $entries[] = $this->entry('Customers', 'admin.customers', new NavigationMatch(pathPrefixes: ['/admin/customers', '/admin/customer/']));
        }

        if ($this->granted(self::COMPANY)) {
            $entries[] = $this->entry('Companies', 'admin.company.list', new NavigationMatch(pathPrefixes: ['/admin/companies']), 'bo-nav-customer-companies');
        }

        if ($this->granted(self::CREDIT)) {
            $entries[] = $this->entry('Payment due dates', 'admin.credit.due_payments.list', new NavigationMatch(pathPrefixes: ['/admin/credit']), 'bo-nav-customer-due-payments');
        }

        if ($this->granted(self::NEWSLETTER)) {
            $entries[] = $this->entry('Newsletter sign-ups', 'admin.newsletter.default', new NavigationMatch(pathPrefixes: ['/admin/newsletter']));
        }

        $fragments = $canViewCustomers ? $this->fragments('main.top-menu-customer') : [];

        return $this->group('customer', 'Customers', 'bi-people', [...$entries, ...$fragments], 'bo-nav-customer');
    }

    private function catalog(): ?NavigationSection
    {
        $entries = [];

        if ($this->granted(self::CATEGORY)) {
            $entries[] = $this->entry('Categories', 'admin.categories.default', new NavigationMatch(pathPrefixes: ['/admin/categories', '/admin/category/']));
        }

        // The section opens on the category right alone, as it always did: the product list
        // answers its own right.
        if ($this->granted(self::CATEGORY) || $this->granted(self::PRODUCT)) {
            $entries[] = $this->entry('Products', 'admin.products.default', new NavigationMatch(pathPrefixes: ['/admin/products', '/admin/product/', '/admin/product_sale_elements']));
        }

        if ($this->granted(self::BRAND)) {
            $entries[] = $this->entry('Brands', 'admin.brand.default', new NavigationMatch(pathPrefixes: ['/admin/brand']));
        }

        $fragments = $this->granted(self::CATEGORY) || $this->granted(self::PRODUCT) ? $this->fragments('main.top-menu-catalog') : [];

        return $this->group('catalog', 'Catalog', 'bi-box-seam', [...$entries, ...$fragments], 'bo-nav-catalog');
    }

    /**
     * The purchasing screens, on a core that carries the suppliers. The suppliers come first; the
     * screens that need a supplier to work on (supplier orders, what to order) only show once a
     * first one exists (PurchasingSupport::hasSuppliers()).
     */
    private function purchasing(): ?NavigationSection
    {
        if (!$this->purchasing->isAvailable()) {
            return null;
        }

        $entries = [];

        if ($this->granted(self::SUPPLIER)) {
            $entries[] = $this->entry('Suppliers', 'admin.supplier.list', new NavigationMatch(pathPrefixes: ['/admin/suppliers']), 'bo-nav-purchasing-suppliers');
        }

        if ($this->granted(self::SUPPLIER_ORDER) && $this->purchasing->hasSuppliers()) {
            $entries[] = $this->entry('Supplier orders', 'admin.supplier_order.list', new NavigationMatch(pathPrefixes: ['/admin/supplier-orders']), 'bo-nav-purchasing-supplier-orders');
        }

        if ($this->purchasing->hasReplenishment() && $this->granted(self::SUPPLIER_ORDER) && $this->purchasing->hasSuppliers()) {
            $entries[] = $this->entry('To order', 'admin.replenishment.list', new NavigationMatch(pathPrefixes: ['/admin/replenishment']), 'bo-nav-purchasing-replenishment');
        }

        return $this->group('purchasing', 'Purchasing', 'bi-truck', $entries, 'bo-nav-purchasing');
    }

    private function pricing(): ?NavigationSection
    {
        $entries = [];

        if ($this->granted(self::SALES)) {
            // Route names are singular (admin.sale.*) but the list URL is plural (/admin/sales):
            // the shared prefix covers that and the edit screen (/admin/sale/update/{id}).
            $entries[] = $this->entry('Sales', 'admin.sale.default', new NavigationMatch(pathPrefixes: ['/admin/sale']), 'bo-nav-tools-sales');
        }

        if ($this->granted(self::COUPON)) {
            $entries[] = $this->entry('Coupons', 'admin.coupon.default', new NavigationMatch(pathPrefixes: ['/admin/coupon']));
        }

        if ($this->granted(self::PRICE_RULE)) {
            $entries[] = $this->entry('Price rules', 'admin.catalog-price-rule.list', new NavigationMatch(pathPrefixes: ['/admin/catalog-price-rule']), 'bo-nav-tools-catalog-price-rules');
        }

        if ($this->granted(self::PRICING)) {
            $entries[] = $this->entry('Price lists', 'admin.pricing.price_list.list', new NavigationMatch(pathPrefixes: ['/admin/pricing/price-list']), 'bo-nav-pricing-price-lists');
            $entries[] = $this->entry('Assortments', 'admin.pricing.catalog_restriction.list', new NavigationMatch(pathPrefixes: ['/admin/pricing/catalog-restriction']), 'bo-nav-pricing-catalog-restrictions');
        }

        return $this->group('pricing', 'Prices and promotions', 'bi-tags', [...$entries, ...$this->fragments('main.top-menu-pricing')], 'bo-nav-pricing');
    }

    private function content(): ?NavigationSection
    {
        $entries = [];

        if ($this->granted(self::FOLDER) && $this->facts->sectionVisible('folder')) {
            $entries[] = $this->entry('Folders and contents', 'admin.folders.default', new NavigationMatch(pathPrefixes: ['/admin/folder', '/admin/content']));
        }

        return $this->group('content', 'Content and SEO', 'bi-file-earmark-richtext', [...$entries, ...$this->fragments('main.top-menu-content')], 'bo-nav-folder');
    }

    private function reports(): ?NavigationSection
    {
        $readsOrders = $this->granted(self::ORDER);
        $readsCustomers = $this->granted(self::CUSTOMER);
        $entries = [];

        if ($readsOrders && $this->facts->conversionReportAvailable()) {
            $entries[] = $this->entry('Conversion', 'admin.reports.conversion', new NavigationMatch(pathPrefixes: ['/admin/reports/conversion']));
        }

        // The sales by customer are read with the customer right alone: an administrator without
        // the order right gets that tab, and nothing else of the section.
        if ($this->facts->salesReportsAvailable() && ($readsOrders || $readsCustomers)) {
            $entries[] = $this->entry(
                'Sales report',
                $readsOrders ? 'admin.reports.sales.category' : 'admin.reports.sales.customer',
                new NavigationMatch(pathPrefixes: ['/admin/reports/sales']),
                'bo-nav-sales-report',
            );
        }

        // The stock is read with the product right; the cost in it needs the right on the purchase prices, checked by the screen.
        // The overstock is a tab of this report and needs the same right (OverstockScreens::RESOURCE is the product right too):
        // no administrator reads it without the stock, so it has no entry of its own and keeps this one highlighted.
        if ($this->granted(self::PRODUCT)) {
            $entries[] = $this->entry('Stock report', 'admin.reports.stock.valuation', new NavigationMatch(pathPrefixes: ['/admin/reports/stock', '/admin/reports/overstock']), 'bo-nav-stock-report');
        }

        // The margins show what the shop pays for its goods: the right on the purchase prices alone opens them.
        if ($this->purchasing->isAvailable() && MarginScreens::coreComputesMargins() && $this->granted(MarginScreens::RESOURCE)) {
            $entries[] = $this->entry('Margins', MarginScreens::ROUTE, new NavigationMatch(pathPrefixes: ['/admin/reports/margin']), 'bo-nav-margin-report');
        }

        if ($this->facts->customerReportsAvailable() && $readsCustomers) {
            $entries[] = $this->entry('Loyalty', 'admin.reports.customers.cohorts', new NavigationMatch(pathPrefixes: ['/admin/reports/customers']), 'bo-nav-customer-report');
        }

        if ($this->facts->searchLogAvailable() && $this->granted(self::SEARCH_LOG)) {
            $entries[] = $this->entry('Customer searches', 'admin.reports.search.terms', new NavigationMatch(pathPrefixes: ['/admin/reports/search/terms']), 'bo-nav-search-terms');
            $entries[] = $this->entry('Searches without results', 'admin.reports.search.without_results', new NavigationMatch(pathPrefixes: ['/admin/reports/search/without-results']), 'bo-nav-search-without-results');
        }

        if ($this->granted(self::EXPORT) && $this->facts->scheduledReportsAvailable()) {
            $entries[] = $this->entry('Scheduled reports', 'admin.scheduled-report.default', new NavigationMatch(pathPrefixes: ['/admin/scheduled-reports']), 'bo-nav-scheduled-reports');
        }

        $fragments = $readsOrders ? $this->fragments('main.top-menu-reports') : [];

        return $this->group('reports', 'Statistics', 'bi-graph-up', [...$entries, ...$fragments], 'bo-nav-reports');
    }

    private function tools(): ?NavigationSection
    {
        $entries = [];

        if ($this->granted(self::IMPORT)) {
            $entries[] = $this->entry('Import', 'import.list', new NavigationMatch(pathPrefixes: ['/admin/import']), icon: 'bi-cloud-upload');
        }

        if ($this->granted(self::EXPORT)) {
            $entries[] = $this->entry('Export', 'export.list', new NavigationMatch(pathPrefixes: ['/admin/export']), icon: 'bi-cloud-download');
        }

        $fragments = $this->granted(self::TOOLS) ? $this->fragments('main.top-menu-tools') : [];

        $section = $this->group('tools', 'Tools', 'bi-arrow-left-right', [...$entries, ...$fragments], 'bo-nav-tools');

        // The landing page of the section lists the same things and opens it.
        return null === $section ? null : new NavigationSection(
            $section->key,
            $section->label,
            $section->icon,
            $section->entries,
            match: new NavigationMatch(pathPrefixes: ['/admin/tools']),
            testId: $section->testId,
        );
    }

    private function modules(): ?NavigationSection
    {
        $entries = [];

        if ($this->granted(self::MODULE)) {
            // The configuration page of a module, reached from the list, stays in the scope of the
            // entry. The other pages under /admin/module/<Code>/ belong to the module's own links.
            $entries[] = $this->entry('Modules', 'admin.module', new NavigationMatch(pathPrefixes: ['/admin/modules'], pathPattern: '#^/admin/module/[^/]+/configure$#'));
        }

        if ($this->granted(self::MODULE_HOOK)) {
            $entries[] = $this->entry('Module hooks', 'admin.module-hook', new NavigationMatch(pathPrefixes: ['/admin/module-hooks', '/admin/module-hook/']));
        }

        $fragments = $this->granted(self::MODULE) ? $this->fragments('main.top-menu-modules') : [];

        return $this->group('modules', 'Modules', 'bi-puzzle', [...$entries, ...$fragments], 'bo-nav-modules');
    }

    private function configuration(): ?NavigationSection
    {
        if (!$this->granted(self::CONFIGURATION)) {
            return null;
        }

        return new NavigationSection(
            'configuration',
            $this->translator->trans('Configuration'),
            'bi-gear',
            url: $this->urls->generate('admin.configuration.index'),
            match: new NavigationMatch(pathPrefixes: ['/admin/configuration', '/admin/order-status', '/admin/hooks', '/admin/hook/']),
            testId: 'bo-nav-configuration',
        );
    }

    /**
     * @param list<NavigationEntry> $entries
     */
    private function group(string $key, string $label, string $icon, array $entries, string $testId): ?NavigationSection
    {
        if ([] === $entries) {
            return null;
        }

        return new NavigationSection($key, $this->translator->trans($label), $icon, $entries, testId: $testId);
    }

    /**
     * @return list<NavigationEntry>
     */
    private function fragments(string $hookName): array
    {
        $entries = [];

        foreach ($this->hooks->fragments($hookName) as $fragment) {
            $entries[] = new NavigationEntry(
                $fragment['title'],
                $fragment['url'],
                new NavigationMatch(exactPaths: [(string) parse_url($fragment['url'], \PHP_URL_PATH)]),
                htmlId: $fragment['id'],
                icon: 'bi-puzzle',
                moduleCode: $fragment['module'],
                visibilityKey: HiddenMenuEntries::moduleLinkKey($fragment['module'], $fragment['id'], $fragment['url']),
            );
        }

        return $entries;
    }

    private function entry(string $label, string $route, NavigationMatch $match, ?string $testId = null, ?NavigationBadge $badge = null, ?string $icon = null): NavigationEntry
    {
        return new NavigationEntry($this->translator->trans($label), $this->urls->generate($route), $match, $testId, icon: $icon, badge: $badge);
    }

    private function ordersSaid(int $count): string
    {
        $said = $this->translator->trans(self::ORDERS_SAID, ['%count%' => $count]);

        // A catalogue without the key hands the rule back unread: it is read here, in English.
        return strtr(self::ORDERS_SAID, ['%count%' => (string) $count]) === $said
            ? (new IdentityTranslator())->trans(self::ORDERS_SAID, ['%count%' => $count], null, 'en')
            : $said;
    }

    private function granted(string $resource): bool
    {
        return $this->authorization->isGranted('VIEW', $resource);
    }

    /**
     * Marks the one entry the administrator is on, and opens its section.
     *
     * @param array<string, NavigationSection> $sections
     * @param array<string, mixed>             $query
     *
     * @return array<string, NavigationSection>
     */
    private function resolve(array $sections, string $path, array $query): array
    {
        $bestScore = 0;
        $bestSection = null;
        $bestEntry = null;

        foreach ($sections as $key => $section) {
            if ($section->isDirectLink() && null !== $section->match) {
                $score = $section->match->score($path, $query);
                if ($score > $bestScore) {
                    [$bestScore, $bestSection, $bestEntry] = [$score, $key, null];
                }
            }

            foreach ($section->entries as $index => $entry) {
                $score = $entry->match->score($path, $query);
                if ($score > $bestScore) {
                    [$bestScore, $bestSection, $bestEntry] = [$score, $key, $index];
                }
            }
        }

        $resolved = [];
        foreach ($sections as $key => $section) {
            $entries = [];
            foreach ($section->entries as $index => $entry) {
                $entries[] = $entry->markedCurrent($key === $bestSection && $index === $bestEntry);
            }

            $isDirect = $section->isDirectLink();
            $current = $isDirect && $key === $bestSection;
            $expanded = !$isDirect && ($key === $bestSection || (null !== $section->match && $section->match->score($path, $query) > 0));

            $resolved[$key] = $section->resolved($entries, $current, $expanded);
        }

        return $resolved;
    }
}
