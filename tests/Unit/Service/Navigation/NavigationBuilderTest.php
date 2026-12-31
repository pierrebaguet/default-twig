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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Service\Navigation;

use BackOfficeDefaultTwigBundle\DTO\Navigation\HiddenMenuEntries;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationEntry;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationGroup;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationSection;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationSlot;
use BackOfficeDefaultTwigBundle\Service\Navigation\NavigationBuilder;
use BackOfficeDefaultTwigBundle\Service\Navigation\NavigationFacts;
use BackOfficeDefaultTwigBundle\Service\Navigation\NavigationHooks;
use BackOfficeDefaultTwigBundle\Service\Purchasing\MarginScreens;
use BackOfficeDefaultTwigBundle\Service\Purchasing\PurchasingSupport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The side menu is data: the rights filter it, the page being shown marks its entry and opens its
 * section, the links of the modules join their section, a section left empty disappears.
 */
final class NavigationBuilderTest extends TestCase
{
    public function testAnAdministratorSeesOnlyTheEntriesHisRightsOpen(): void
    {
        $groups = $this->build(granted: ['admin.customer', 'admin.company']);

        // The customer right also opens the sales by customer and the loyalty report: the statistics follow it.
        self::assertSame(['home', 'customer', 'reports'], $this->sectionKeys($groups));
        self::assertSame(['Customers', 'Companies'], $this->labels($this->section($groups, 'customer')));
    }

    public function testThePurchasingSectionFollowsTheRightOnTheSuppliersAndSitsAfterTheCatalog(): void
    {
        foreach ([false, true] as $hasSuppliers) {
            $groups = $this->build(granted: ['admin.category', 'admin.supplier', 'admin.sales'], hasSuppliers: $hasSuppliers);

            self::assertSame(['home', 'catalog', 'purchasing', 'pricing'], $this->sectionKeys($groups));
            self::assertSame(['Suppliers'], $this->labels($this->section($groups, 'purchasing')), 'Without the right on the supplier orders, with or without a first supplier.');
        }

        self::assertNotContains('purchasing', $this->sectionKeys($this->build(granted: ['admin.category'])), 'Without the right on the suppliers.');
        self::assertNotContains('purchasing', $this->sectionKeys($this->build(granted: ['admin.supplier'], purchasingAvailable: false)), 'On a core without the suppliers.');
    }

    public function testTheSupplierOrdersShowOnceAFirstSupplierExistsToWhoHasTheirRight(): void
    {
        $groups = $this->build(granted: ['admin.supplier', 'admin.supplier-order'], hasSuppliers: true, hasReplenishment: false);
        self::assertSame(['Suppliers', 'Supplier orders'], $this->labels($this->section($groups, 'purchasing')));

        self::assertSame(['Suppliers'], $this->labels($this->section($this->build(granted: ['admin.supplier', 'admin.supplier-order']), 'purchasing')), 'Nothing to order from yet.');
        self::assertSame(['Supplier orders'], $this->labels($this->section($this->build(granted: ['admin.supplier-order'], hasSuppliers: true, hasReplenishment: false), 'purchasing')), 'Without the right on the suppliers.');
        self::assertNotContains('purchasing', $this->sectionKeys($this->build(granted: ['admin.supplier-order'], purchasingAvailable: false, hasSuppliers: true)), 'On a core without the suppliers.');

        $current = $this->section($this->build(granted: ['admin.supplier-order'], path: '/admin/supplier-orders/7', hasSuppliers: true), 'purchasing');
        self::assertTrue($current->expanded, 'open on the sheet of an order');
    }

    public function testTheMarginsFollowTheRightOnThePurchasePricesInTheStatistics(): void
    {
        if (!MarginScreens::coreComputesMargins()) {
            self::assertNotContains('reports', $this->sectionKeys($this->build(granted: ['admin.purchase-price'])), 'A core that computes no margin offers no margin screen.');

            return;
        }

        self::assertContains('Margins', $this->labels($this->section($this->build(granted: ['admin.purchase-price']), 'reports')));
        self::assertNotContains('Margins', $this->labels($this->section($this->build(granted: ['admin.order', 'admin.supplier']), 'reports')), 'The orders and the suppliers do not open the margins.');
        self::assertNotContains('reports', $this->sectionKeys($this->build(granted: ['admin.purchase-price'], purchasingAvailable: false)), 'On a core without the purchasing.');
        self::assertTrue($this->section($this->build(granted: ['admin.purchase-price'], path: '/admin/reports/margin'), 'reports')->expanded);
    }

    public function testTheOverstockIsATabOfTheStockReportAndHasNoEntryOfItsOwn(): void
    {
        $reports = $this->section($this->build(granted: ['admin.product']), 'reports');

        self::assertContains('Stock report', $this->labels($reports));
        self::assertNotContains('Overstock', $this->labels($reports), 'The overstock lives in the stock report tabs.');
        self::assertNotContains('Stock report', $this->labels($this->section($this->build(granted: ['admin.order', 'admin.purchase-price']), 'reports')), 'The orders and the purchase prices open neither the stock nor the overstock.');
    }

    public function testTheStockReportStaysCurrentOnTheOverstockScreen(): void
    {
        $reports = $this->section($this->build(granted: ['admin.product'], path: '/admin/reports/overstock'), 'reports');

        self::assertTrue($reports->expanded);
        self::assertSame(['Stock report'], $this->currentLabels($reports));
    }

    public function testTheStockReportFollowsTheRightOnTheProductsInTheStatistics(): void
    {
        self::assertContains('Stock report', $this->labels($this->section($this->build(granted: ['admin.product']), 'reports')));
        self::assertNotContains('reports', $this->sectionKeys($this->build(granted: ['admin.purchase-price'], purchasingAvailable: false)), 'The purchase prices alone do not open the stock.');
        self::assertTrue($this->section($this->build(granted: ['admin.product'], path: '/admin/reports/stock/dormant'), 'reports')->expanded);
    }

    public function testWhatToOrderShowsOnceASupplierExistsAndWithTheRightOnTheSupplierOrders(): void
    {
        $groups = $this->build(granted: ['admin.supplier', 'admin.supplier-order'], hasSuppliers: true);
        self::assertSame(['Suppliers', 'Supplier orders', 'To order'], $this->labels($this->section($groups, 'purchasing')));

        $groups = $this->build(granted: ['admin.supplier', 'admin.supplier-order'], hasSuppliers: false);
        self::assertSame(['Suppliers'], $this->labels($this->section($groups, 'purchasing')), 'Not before a first supplier.');

        $groups = $this->build(granted: ['admin.supplier'], hasSuppliers: true);
        self::assertSame(['Suppliers'], $this->labels($this->section($groups, 'purchasing')), 'Not without the right on the supplier orders.');

        $groups = $this->build(granted: ['admin.supplier', 'admin.supplier-order'], hasSuppliers: true, hasReplenishment: false);
        self::assertSame(['Suppliers', 'Supplier orders'], $this->labels($this->section($groups, 'purchasing')), 'Not on a core without the replenishment.');

        $groups = $this->build(granted: ['admin.supplier-order'], hasSuppliers: true, path: '/admin/replenishment');
        self::assertSame(['Supplier orders', 'To order'], $this->labels($this->section($groups, 'purchasing')), 'The right on the supplier orders alone.');
        self::assertTrue($this->section($groups, 'purchasing')->expanded);
    }

    public function testThePurchasingSectionIsCurrentOnTheSupplierScreens(): void
    {
        $purchasing = $this->section($this->build(granted: ['admin.supplier'], path: '/admin/suppliers/12'), 'purchasing');

        self::assertTrue($purchasing->expanded);
    }

    public function testASectionLeftWithoutAnyEntryIsNotReturned(): void
    {
        $groups = $this->build(granted: []);

        self::assertSame(['home'], $this->sectionKeys($groups), 'Pricing, tools, modules and the rest vanish with their rights.');
        self::assertSame(['main'], array_map(static fn (NavigationGroup $group): string => $group->key, $groups), 'The Administration group has nothing to show: no title, no list.');
    }

    public function testTheLinksOfTheModulesJoinTheirSectionAndKeepTheirId(): void
    {
        $groups = $this->build(
            granted: ['admin.sales'],
            fragments: ['main.top-menu-pricing' => [['url' => '/admin/module/Bonus/list', 'title' => 'Bonus points', 'id' => 'bonus-link', 'module' => 'Probe']]],
        );

        $pricing = $this->section($groups, 'pricing');
        self::assertSame(['Sales', 'Bonus points'], $this->labels($pricing));
        self::assertSame('bonus-link', $pricing->entries[1]->htmlId);
    }

    public function testASectionThatHoldsOnlyALinkOfAModuleIsShown(): void
    {
        $groups = $this->build(
            granted: [],
            fragments: ['main.top-menu-content' => [['url' => '/admin/module/RewriteUrl/rules', 'title' => 'URL rewriting', 'id' => null, 'module' => 'Probe']]],
        );

        self::assertSame(['URL rewriting'], $this->labels($this->section($groups, 'content')));
    }

    public function testTheLinksOfTheToolsHookAreOfferedToWhoCanSeeTheTools(): void
    {
        $fragments = ['main.top-menu-tools' => [['url' => '/admin/module/Sync/run', 'title' => 'Synchronize', 'id' => null, 'module' => 'Probe']]];

        self::assertSame(['Import', 'Synchronize'], $this->labels($this->section($this->build(granted: ['admin.import', 'admin.tools'], fragments: $fragments), 'tools')));
        self::assertSame(['Import'], $this->labels($this->section($this->build(granted: ['admin.import'], fragments: $fragments), 'tools')));
    }

    public function testTheStatusFilterOfTheOrderListIsTheCurrentEntryNotAllOrders(): void
    {
        $groups = $this->build(granted: ['admin.order'], path: '/admin/orders', query: ['status_id' => '2']);

        $order = $this->section($groups, 'order');
        self::assertSame(['Paid'], $this->currentLabels($order));
        self::assertTrue($order->expanded);
    }

    public function testAllOrdersIsCurrentOnTheListWithoutFilter(): void
    {
        $order = $this->section($this->build(granted: ['admin.order'], path: '/admin/orders'), 'order');

        self::assertSame(['All orders'], $this->currentLabels($order));
    }

    public function testOnlyTheSectionOfThePageIsOpen(): void
    {
        $groups = $this->build(granted: ['admin.order', 'admin.customer'], path: '/admin/customer/update');

        self::assertTrue($this->section($groups, 'customer')->expanded);
        self::assertFalse($this->section($groups, 'order')->expanded);
        self::assertSame(['Customers'], $this->currentLabels($this->section($groups, 'customer')));
    }

    public function testAPathThatStartsLikeAnotherEntryStaysWithItsOwnEntry(): void
    {
        $order = $this->section($this->build(granted: ['admin.order'], path: '/admin/order-approvals/7', pendingApprovals: 3), 'order');

        self::assertSame(['Orders to approve'], $this->currentLabels($order), '/admin/order-approvals begins with /admin/order but is not the order list.');
    }

    public function testTheLandingPageOfTheToolsOpensTheSectionWithoutMarkingAnEntry(): void
    {
        $tools = $this->section($this->build(granted: ['admin.import', 'admin.export'], path: '/admin/tools'), 'tools');

        self::assertTrue($tools->expanded);
        self::assertSame([], $this->currentLabels($tools));
    }

    public function testADirectSectionIsCurrentOnItsOwnPages(): void
    {
        $configuration = $this->section($this->build(granted: ['admin.configuration'], path: '/admin/configuration/currencies'), 'configuration');

        self::assertTrue($configuration->isDirectLink());
        self::assertTrue($configuration->current);
        self::assertSame([], $configuration->entries, 'The fragments of the old hook now go to the page, not to the menu.');
    }

    public function testTheApprovalsAreOfferedOnceTheShopHasACompanyOrARequestWaiting(): void
    {
        self::assertNotContains('Orders to approve', $this->labels($this->section($this->build(granted: ['admin.order']), 'order')));
        self::assertContains('Orders to approve', $this->labels($this->section($this->build(granted: ['admin.order'], hasCompanies: true), 'order')));
        self::assertContains('Orders to approve', $this->labels($this->section($this->build(granted: ['admin.order'], pendingApprovals: 2), 'order')));
    }

    public function testAFineRuleSeparatesTheStatusFiltersFromTheOtherScreens(): void
    {
        $order = $this->section($this->build(granted: ['admin.order', 'admin.quote', 'admin.product']), 'order');

        $separated = array_values(array_map(static fn (NavigationEntry $entry): string => $entry->label, array_filter($order->entries, static fn (NavigationEntry $entry): bool => $entry->separatorBefore)));
        self::assertSame(['Quotes'], $separated);
    }

    public function testQuotesAloneGiveTheOrdersSectionWithoutAFilterNorARule(): void
    {
        $order = $this->section($this->build(granted: ['admin.quote']), 'order');

        self::assertSame(['Quotes'], $this->labels($order));
        self::assertFalse($order->entries[0]->separatorBefore);
    }

    public function testTheCountersCarryTheSentenceSaidToAScreenReader(): void
    {
        $order = $this->section($this->build(granted: ['admin.order']), 'order');

        self::assertSame(65, $order->entries[0]->badge?->count);
        self::assertSame('{0} No orders|{1} One order|]1,Inf[ %count% orders#65', $order->entries[0]->badge->spokenText);
        self::assertSame('bo-nav-order-count-total', $order->entries[0]->badge->testId);
        self::assertSame('bo-nav-order-count-paid', $order->entries[1]->badge?->testId);
    }

    public function testTheOrderCountersAreSaidEvenByACatalogueWithoutTheirPluralRule(): void
    {
        // What the translator of the core answers for a missing key: the id, its parameters replaced.
        $missing = new class implements TranslatorInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return strtr($id, array_map(strval(...), $parameters));
            }

            public function getLocale(): string
            {
                return 'it_IT';
            }
        };

        $order = $this->section($this->build(granted: ['admin.order'], translator: $missing), 'order');

        self::assertSame('65 orders', $order->entries[0]->badge?->spokenText);
        self::assertSame('8 orders', $order->entries[1]->badge?->spokenText);
    }

    public function testAColourThatIsNotAHexColourNeverReachesTheStyleAttribute(): void
    {
        $groups = $this->build(granted: ['admin.order'], statuses: [['id' => 9, 'code' => 'odd', 'title' => 'Odd', 'color' => 'red;"onmouseover="x', 'count' => 1]]);

        self::assertNull($this->section($groups, 'order')->entries[1]->badge?->accentColor);
    }

    public function testTheSlotOfTheModulesSitsAfterTheContentAndBeforeTheStatistics(): void
    {
        $main = $this->build(granted: ['admin.folder', 'admin.order'])[0];

        $order = array_map(static fn (NavigationSection|NavigationSlot $item): string => $item instanceof NavigationSlot ? $item->hookName : $item->key, $main->items);
        self::assertSame(['home', 'order', 'content', 'main.in-top-menu-items', 'reports'], $order);
    }

    public function testASectionAModuleHidesDoesNotShowItsEntry(): void
    {
        $groups = $this->build(granted: ['admin.folder'], hiddenSections: ['folder']);

        self::assertNull($this->findSection($groups, 'content'));
    }

    public function testAHiddenSectionIsNotReturnedAndItsOrdersAreNotCounted(): void
    {
        $counted = 0;
        $count = static function () use (&$counted): void {
            ++$counted;
        };

        self::assertContains('order', $this->sectionKeys($this->build(granted: ['admin.order', 'admin.customer'], onOrderCounts: $count)));
        self::assertSame(1, $counted);

        $groups = $this->build(granted: ['admin.order', 'admin.customer'], hidden: new HiddenMenuEntries(['section.order']), onOrderCounts: $count);
        self::assertSame(['home', 'customer', 'reports'], $this->sectionKeys($groups));
        self::assertSame(1, $counted, 'Nobody reads the counts of a section that is not drawn.');
    }

    public function testASectionWhoseOnlyLinkIsHiddenGoesWithIt(): void
    {
        $fragments = ['main.top-menu-content' => [['url' => '/admin/module/RewriteUrl/rules', 'title' => 'URL rewriting', 'id' => 'rewrite-rules', 'module' => 'RewriteUrl']]];
        $hidden = new HiddenMenuEntries(['link.RewriteUrl.rewrite-rules']);

        self::assertNotNull($this->findSection($this->build(granted: [], fragments: $fragments), 'content'));
        self::assertNull($this->findSection($this->build(granted: [], fragments: $fragments, hidden: $hidden), 'content'));
        self::assertSame(['Folders and contents'], $this->labels($this->section($this->build(granted: ['admin.folder'], fragments: $fragments, hidden: $hidden), 'content')));
    }

    public function testTheModulesKeepTheirPlaceWhenEverySectionIsHidden(): void
    {
        $sections = array_map(HiddenMenuEntries::sectionKey(...), NavigationBuilder::SECTIONS);
        $groups = $this->build(granted: ['admin.order', 'admin.configuration'], hidden: new HiddenMenuEntries([...$sections, 'module.Probe']));

        self::assertSame(['configuration'], $this->sectionKeys($groups), 'The configuration is never hidden.');
        self::assertInstanceOf(NavigationSlot::class, $groups[0]->items[0]);
        self::assertSame(['Probe'], $groups[0]->items[0]->hiddenModules);
    }

    /**
     * @param list<string>                                                                                 $granted
     * @param array<string, list<array{url: string, title: string, id: string|null, module: string|null}>> $fragments
     * @param array<string, string>                                                                        $query
     * @param list<array{id: int, code: string, title: string, color: string, count: int}>|null            $statuses
     * @param list<string>                                                                                 $hiddenSections
     *
     * @return list<NavigationGroup>
     */
    private function build(
        array $granted,
        array $fragments = [],
        string $path = '/admin/home',
        array $query = [],
        bool $hasCompanies = false,
        int $pendingApprovals = 0,
        ?array $statuses = null,
        array $hiddenSections = [],
        bool $purchasingAvailable = true,
        bool $hasSuppliers = false,
        bool $hasReplenishment = true,
        ?TranslatorInterface $translator = null,
        ?HiddenMenuEntries $hidden = null,
        ?callable $onOrderCounts = null,
    ): array {
        $authorization = new class($granted) implements AuthorizationCheckerInterface {
            /** @param list<string> $granted */
            public function __construct(private readonly array $granted)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null): bool
            {
                return 'VIEW' === $attribute && \in_array($subject, $this->granted, true);
            }
        };

        $translator ??= new class implements TranslatorInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return isset($parameters['%count%']) ? $id.'#'.$parameters['%count%'] : $id;
            }

            public function getLocale(): string
            {
                return 'en_US';
            }
        };

        $urls = new class implements UrlGeneratorInterface {
            private RequestContext $context;

            public function setContext(RequestContext $context): void
            {
                $this->context = $context;
            }

            public function getContext(): RequestContext
            {
                return $this->context ??= new RequestContext();
            }

            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return '/route/'.$name.([] === $parameters ? '' : '?'.http_build_query($parameters));
            }
        };

        $facts = new class($hasCompanies, $pendingApprovals, $statuses ?? [['id' => 2, 'code' => 'paid', 'title' => 'Paid', 'color' => '#5cb85c', 'count' => 8]], $hiddenSections, $onOrderCounts) implements NavigationFacts {
            /**
             * @param list<array{id: int, code: string, title: string, color: string, count: int}> $statuses
             * @param list<string>                                                                 $hiddenSections
             */
            public function __construct(
                private readonly bool $hasCompanies,
                private readonly int $pendingApprovals,
                private readonly array $statuses,
                private readonly array $hiddenSections,
                private readonly mixed $onOrderCounts,
            ) {
            }

            public function salesReportsAvailable(): bool
            {
                return true;
            }

            public function customerReportsAvailable(): bool
            {
                return true;
            }

            public function searchLogAvailable(): bool
            {
                return true;
            }

            public function subscriptionsAvailable(): bool
            {
                return false;
            }

            public function scheduledReportsAvailable(): bool
            {
                return true;
            }

            public function conversionReportAvailable(): bool
            {
                return true;
            }

            public function returnsEnabled(): bool
            {
                return false;
            }

            public function hasCompanies(): bool
            {
                return $this->hasCompanies;
            }

            public function pendingApprovals(): int
            {
                return $this->pendingApprovals;
            }

            public function sectionVisible(string $section): bool
            {
                return !\in_array($section, $this->hiddenSections, true);
            }

            public function orderCounts(string $locale): array
            {
                if (null !== $this->onOrderCounts) {
                    ($this->onOrderCounts)();
                }

                return ['total' => 65, 'statuses' => $this->statuses];
            }
        };

        $hooks = new class($fragments) implements NavigationHooks {
            /** @param array<string, list<array{url: string, title: string, id: string|null, module: string|null}>> $fragments */
            public function __construct(private readonly array $fragments)
            {
            }

            public function fragments(string $hookName): array
            {
                return $this->fragments[$hookName] ?? [];
            }

            public function moduleSections(string $hookName): array
            {
                return [];
            }
        };

        $purchasing = new class($purchasingAvailable, $hasSuppliers, $hasReplenishment) extends PurchasingSupport {
            public function __construct(private readonly bool $available, private readonly bool $suppliers, private readonly bool $replenishment)
            {
            }

            public function hasReplenishment(): bool
            {
                return $this->replenishment;
            }

            public function isAvailable(): bool
            {
                return $this->available;
            }

            public function hasSuppliers(): bool
            {
                return $this->suppliers;
            }
        };

        return (new NavigationBuilder($authorization, $translator, $urls, $facts, $hooks, $purchasing))->groups($path, $query, 'en_US', $hidden ?? new HiddenMenuEntries());
    }

    /**
     * @param list<NavigationGroup> $groups
     *
     * @return list<string>
     */
    private function sectionKeys(array $groups): array
    {
        $keys = [];
        foreach ($groups as $group) {
            foreach ($group->items as $item) {
                if ($item instanceof NavigationSection) {
                    $keys[] = $item->key;
                }
            }
        }

        return $keys;
    }

    /**
     * @param list<NavigationGroup> $groups
     */
    private function findSection(array $groups, string $key): ?NavigationSection
    {
        foreach ($groups as $group) {
            foreach ($group->items as $item) {
                if ($item instanceof NavigationSection && $key === $item->key) {
                    return $item;
                }
            }
        }

        return null;
    }

    /**
     * @param list<NavigationGroup> $groups
     */
    private function section(array $groups, string $key): NavigationSection
    {
        $section = $this->findSection($groups, $key);
        self::assertNotNull($section, \sprintf('The section "%s" is expected in the menu.', $key));

        return $section;
    }

    /**
     * @return list<string>
     */
    private function labels(NavigationSection $section): array
    {
        return array_map(static fn (NavigationEntry $entry): string => $entry->label, $section->entries);
    }

    /**
     * @return list<string>
     */
    private function currentLabels(NavigationSection $section): array
    {
        return array_values(array_map(static fn (NavigationEntry $entry): string => $entry->label, array_filter($section->entries, static fn (NavigationEntry $entry): bool => $entry->current)));
    }
}
