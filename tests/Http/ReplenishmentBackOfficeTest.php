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

namespace BackOfficeDefaultTwigBundle\Tests\Http;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Forecast\SeasonalSalesForecast;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Model\SupplierQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The "To order" screen of the back office, its settings, its menu entry and the purchasing card
 * of the dashboard.
 */
final class ReplenishmentBackOfficeTest extends WebIntegrationTestCase
{
    private const LIST_URL = '/admin/replenishment';

    private const ALL = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!class_exists(ReplenishmentSettings::class)) {
            self::markTestSkipped('The core does not compute the replenishment yet.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $admin = $this->factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
        ConfigQuery::write('low_stock_threshold', '5');
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        // The configuration objects outlive the rollback of a web test: the mode goes back by hand.
        if (method_exists(ReplenishmentSettings::class, 'forecastMode')) {
            ConfigQuery::write(ReplenishmentSettings::FORECAST_MODE, 'simple');
        }

        if (self::coreCountsADefaultLeadTime()) {
            ConfigQuery::write('replenishment_default_lead_time_days', '7');
        }

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheScreenGroupsTheArticlesBySupplierAndCreatesOneDraftPerSupplier(): void
    {
        $first = $this->supplier('Replenishment first', ['freeShippingAmount' => '100']);
        $second = $this->supplier('Replenishment second');
        $alone = $this->stocked(3.0);
        $packed = $this->stocked(2.0);
        $orphan = $this->stocked(0.0);
        $this->link($first, $alone, ['price' => '4.5', 'leadTimeDays' => 3]);
        $this->link($second, $packed, ['packQuantity' => 6.0]);
        $this->link($first, $packed, ['position' => 1]);

        $crawler = $this->client->request('GET', self::LIST_URL);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $firstGroup = $crawler->filter(\sprintf('[data-testid="replenishment-group"][data-group="%d"]', $first->getId()));
        self::assertCount(1, $firstGroup);
        self::assertSame('3', $firstGroup->filter(\sprintf('[data-combination="%d"] [data-testid="replenishment-line-quantity"]', $alone->getId()))->attr('value'));
        self::assertStringContainsString('13.50', $firstGroup->filter('[data-testid="replenishment-group-total"]')->text(), '3 at 4.50');
        self::assertCount(1, $firstGroup->filter('[data-testid="replenishment-group-free-shipping"]'));
        $secondLine = $crawler->filter(\sprintf('[data-group="%d"] [data-combination="%d"]', $second->getId(), $packed->getId()));
        self::assertSame('6', $secondLine->filter('[data-testid="replenishment-line-quantity"]')->attr('value'), 'by the pack of 6');
        self::assertCount(2, $secondLine->filter('[data-testid="replenishment-line-supplier"] option'), 'the supplier changes among the linked ones');
        self::assertStringContainsString(self::coreCountsADefaultLeadTime() ? '7 day(s) (estimated)' : 'unknown lead time', $secondLine->filter('[data-testid="replenishment-line-lead-time"]')->text());
        $withoutSupplier = $crawler->filter('[data-testid="replenishment-group"][data-group="none"]');
        self::assertCount(1, $withoutSupplier->filter(\sprintf('[data-combination="%d"]', $orphan->getId())));
        self::assertCount(0, $withoutSupplier->filter('input[type="checkbox"]'), 'no box to check without a supplier');
        self::assertCount(1, $withoutSupplier->filter(\sprintf('[data-combination="%d"] [data-testid="replenishment-line-attach"]', $orphan->getId())));

        $this->client->request('POST', self::LIST_URL.'/create-orders', [
            '_token' => $this->token($crawler),
            'lines' => [
                $alone->getId() => ['selected' => '1', 'quantity' => '3', 'supplier' => (string) $first->getId()],
                $packed->getId() => ['selected' => '1', 'quantity' => '6', 'supplier' => (string) $second->getId()],
                $orphan->getId() => ['selected' => '1', 'quantity' => '4', 'supplier' => ''],
            ],
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect(), (string) $this->client->getResponse()->getContent());
        self::assertStringEndsWith('/admin/supplier-orders', (string) $this->client->getResponse()->headers->get('Location'), 'the drafts are read from the list of the supplier orders');
        $drafts = SupplierOrderQuery::create()->filterBySupplierId([$first->getId(), $second->getId()])->find();
        self::assertCount(2, $drafts, 'one draft per supplier');
        self::assertSame(['draft', 'draft'], array_map(static fn ($draft): string => (string) $draft->getState(), iterator_to_array($drafts)));
        self::assertSame(6.0, SupplierOrderLineQuery::create()->filterByProductSaleElementsId($packed->getId())->findOne()?->getQuantity());

        $after = $this->client->request('GET', self::LIST_URL);
        self::assertCount(1, $after->filter(\sprintf('[data-combination="%d"] [data-testid="replenishment-line-in-draft"]', $alone->getId())), 'still listed, its draft shown');
    }

    public function testALineCarriesThePriceMinimumAndPackOfEachSupplierItCanBeOrderedFrom(): void
    {
        $first = $this->supplier('Replenishment terms first', ['freeShippingAmount' => '100']);
        $second = $this->supplier('Replenishment terms second', ['freeShippingAmount' => '50']);
        $article = $this->stocked(0.0);
        $this->link($first, $article, ['price' => '4.5', 'supplierRef' => 'REF-A', 'leadTimeDays' => 3]);
        $this->link($second, $article, ['price' => '10', 'minimumQuantity' => 8.0, 'packQuantity' => 5.0, 'position' => 1, 'supplierRef' => 'REF-B', 'leadTimeDays' => 12]);
        $this->link($second, $this->stocked(0.0), ['price' => '2']);

        $crawler = $this->client->request('GET', self::LIST_URL);
        $line = $crawler->filter(\sprintf('[data-group="%d"] [data-combination="%d"]', $first->getId(), $article->getId()));

        self::assertCount(1, $line);
        self::assertEquals(6.0, (float) $line->attr('data-needed'), 'the need before any minimum or pack: back over the threshold of 5');
        self::assertEquals([
            (string) $first->getId() => ['price' => 4.5, 'minimum' => null, 'pack' => null, 'supplierRef' => 'REF-A', 'leadDays' => 3, 'leadEstimated' => false, 'supplierUrl' => '/admin/suppliers/'.$first->getId()],
            (string) $second->getId() => ['price' => 10.0, 'minimum' => 8.0, 'pack' => 5.0, 'supplierRef' => 'REF-B', 'leadDays' => 12, 'leadEstimated' => false, 'supplierUrl' => '/admin/suppliers/'.$second->getId()],
        ], json_decode((string) $line->attr('data-terms'), true, 512, \JSON_THROW_ON_ERROR));
        $secondCard = $crawler->filter(\sprintf('[data-replenishment-group][data-supplier-id="%d"]', $second->getId()));
        self::assertCount(1, $secondCard, 'the card of the supplier chosen holds its own free shipping amount');
        self::assertEquals(50.0, (float) $secondCard->attr('data-free-shipping'));
    }

    public function testTheUnitPriceShowsTheDecimalsItWasAgreedAt(): void
    {
        $supplier = $this->supplier('Decimals');
        $this->link($supplier, $this->stocked(0.0), ['price' => '80.125']);
        $this->link($supplier, $this->stocked(0.0), ['price' => '2.5']);

        $prices = $this->client->request('GET', self::LIST_URL)
            ->filter('[data-testid="replenishment-line-unit-price"]')
            ->each(static fn ($price): string => str_replace(',', '.', (string) preg_replace('/[^\d.,]/u', '', $price->text())));

        self::assertContains('80.125', $prices);
        self::assertContains('2.50', $prices);
    }

    public function testAnArticleOrderedFromASupplierItIsNotLinkedToIsRefusedWithAReadableReason(): void
    {
        $linked = $this->supplier('Replenishment linked');
        $other = $this->supplier('Replenishment other');
        $article = $this->stocked(1.0);
        $this->link($linked, $article);

        $crawler = $this->client->request('GET', self::LIST_URL);
        $this->client->request('POST', self::LIST_URL.'/create-orders', [
            '_token' => $this->token($crawler),
            'lines' => [$article->getId() => ['selected' => '1', 'quantity' => '3', 'supplier' => (string) $other->getId()]],
        ]);

        $page = $this->client->request('GET', self::LIST_URL);
        $alert = $page->filter('.alert-danger')->text();
        self::assertStringContainsString('This article cannot be ordered from this supplier.', $alert);
        self::assertStringNotContainsString('is not replenished from supplier', $alert, 'the reason, not the technical message');
        self::assertCount(0, SupplierOrderQuery::create()->filterBySupplierId($other->getId())->find(), 'nothing created');
    }

    public function testALineWithNoLeadTimeShowsTheDefaultOfTheShopAsAnEstimateLinkedToItsSupplier(): void
    {
        if (!self::coreCountsADefaultLeadTime()) {
            self::markTestSkipped('The core does not count a default lead time yet.');
        }

        $known = $this->supplier('Replenishment known lead time');
        $unknown = $this->supplier('Replenishment no lead time');
        $article = $this->stocked(0.0);
        $orphan = $this->stocked(0.0);
        $this->link($unknown, $article);
        $this->link($known, $article, ['position' => 1, 'leadTimeDays' => 4]);

        $crawler = $this->client->request('GET', self::LIST_URL);

        $line = $crawler->filter(\sprintf('[data-group="%d"] [data-combination="%d"]', $unknown->getId(), $article->getId()));
        $estimate = $line->filter('[data-testid="replenishment-line-lead-time-estimated"]');
        self::assertSame('7 day(s) (estimated)', trim($estimate->text()));
        self::assertSame('/admin/suppliers/'.$unknown->getId(), $estimate->attr('href'), 'to enter the lead time on the supplier sheet');
        $terms = json_decode((string) $line->attr('data-terms'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([7, true], [$terms[$unknown->getId()]['leadDays'], $terms[$unknown->getId()]['leadEstimated']], 'the estimate the script shows when this supplier is chosen');
        self::assertSame([4, false], [$terms[$known->getId()]['leadDays'], $terms[$known->getId()]['leadEstimated']]);

        $orphanEstimate = $crawler->filter(\sprintf('[data-group="none"] [data-combination="%d"] [data-testid="replenishment-line-lead-time-estimated"]', $orphan->getId()));
        self::assertSame('7 day(s) (estimated)', trim($orphanEstimate->text()), 'no supplier at all: the default too');
        self::assertNull($orphanEstimate->attr('href'), 'no supplier sheet to link to');
    }

    public function testTheSettingsSaveTheDefaultLeadTimeAndRefuseAnythingButAWholeNumberOfDays(): void
    {
        if (!self::coreCountsADefaultLeadTime()) {
            self::markTestSkipped('The core does not count a default lead time yet.');
        }

        $supplier = $this->supplier('Replenishment default lead time');
        $article = $this->stocked(0.0);
        $this->link($supplier, $article);
        $crawler = $this->client->request('GET', self::LIST_URL);
        self::assertSame('7', $crawler->filter('[data-testid="replenishment-default-lead-time"]')->attr('value'), 'seeded at installation');
        self::assertSame('0', $crawler->filter('[data-testid="replenishment-default-lead-time"]')->attr('min'));
        $token = $this->token($crawler);

        $this->client->request('POST', self::LIST_URL.'/settings', ['_token' => $token, 'forecast_days' => '90', 'coverage_days' => '30', 'default_lead_time_days' => '12']);
        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertSame('12', ConfigQuery::read('replenishment_default_lead_time_days'));
        self::assertStringContainsString('12 day(s) (estimated)', $this->client->request('GET', self::LIST_URL)->filter(\sprintf('[data-combination="%d"] [data-testid="replenishment-line-lead-time"]', $article->getId()))->text(), 'the plan follows the setting at once');

        foreach (['2.5', 'soon', '-1', '3651', ''] as $refused) {
            $this->client->request('POST', self::LIST_URL.'/settings', ['_token' => $token, 'forecast_days' => '45', 'coverage_days' => '30', 'default_lead_time_days' => $refused]);
            self::assertSame('12', ConfigQuery::read('replenishment_default_lead_time_days'), \sprintf('"%s" refused', $refused));
            self::assertSame('90', ConfigQuery::read(ReplenishmentSettings::FORECAST_DAYS), 'nothing written, the durations neither');
        }

        self::assertStringContainsString('The default lead time is a whole number of days, from 0 to 3650.', $this->client->request('GET', self::LIST_URL)->filter('.alert-danger')->text());

        $this->client->request('POST', self::LIST_URL.'/settings', ['_token' => $token, 'forecast_days' => '90', 'coverage_days' => '30', 'default_lead_time_days' => '0']);
        self::assertSame('0', ConfigQuery::read('replenishment_default_lead_time_days'));
        $cell = $this->client->request('GET', self::LIST_URL)->filter(\sprintf('[data-combination="%d"] [data-testid="replenishment-line-lead-time"]', $article->getId()));
        self::assertStringContainsString('unknown lead time', $cell->text(), 'zero: as before the default');
    }

    public function testTheDefaultLeadTimeIsChangedOnlyWithTheRightToChangeTheScreen(): void
    {
        if (!self::coreCountsADefaultLeadTime()) {
            self::markTestSkipped('The core does not count a default lead time yet.');
        }

        $this->link($this->supplier('Replenishment read only'), $this->stocked(1.0));
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER_ORDER => [AccessManager::VIEW], AdminResources::SUPPLIER => self::ALL, AdminResources::PRODUCT => self::ALL]));

        $crawler = $this->client->request('GET', self::LIST_URL);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="replenishment-default-lead-time"]'), 'no settings without the right to change');

        $this->client->request('POST', self::LIST_URL.'/settings', ['_token' => $this->token($crawler), 'forecast_days' => '90', 'coverage_days' => '30', 'default_lead_time_days' => '20']);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame('7', ConfigQuery::read('replenishment_default_lead_time_days'));
    }

    public function testTheSettingsRefuseADurationOutOfOneToTenYears(): void
    {
        $this->supplier('Replenishment settings');
        $token = $this->token($this->client->request('GET', self::LIST_URL));

        $this->client->request('POST', self::LIST_URL.'/settings', ['_token' => $token, 'forecast_days' => '60', 'coverage_days' => '15']);
        self::assertSame('60', ConfigQuery::read(ReplenishmentSettings::FORECAST_DAYS));
        self::assertSame('15', ConfigQuery::read(ReplenishmentSettings::COVERAGE_DAYS));

        foreach ([['0', '20'], ['20', '3651']] as [$forecastDays, $coverageDays]) {
            $this->client->request('POST', self::LIST_URL.'/settings', ['_token' => $token, 'forecast_days' => $forecastDays, 'coverage_days' => $coverageDays]);
            self::assertSame('60', ConfigQuery::read(ReplenishmentSettings::FORECAST_DAYS), 'nothing written');
            self::assertSame('15', ConfigQuery::read(ReplenishmentSettings::COVERAGE_DAYS));
        }

        self::assertSame('3650', $this->client->request('GET', self::LIST_URL)->filter('#replenishment-coverage-days')->attr('max'));
    }

    public function testTheSettingsChooseTheSalesForecastAndEachLineSaysWhichOneServed(): void
    {
        if (!method_exists(ReplenishmentSettings::class, 'forecastMode')) {
            self::markTestSkipped('The core does not forecast the sales by season yet.');
        }

        $supplier = $this->supplier('Replenishment seasonal');
        $young = $this->stocked(0.0);
        $seasonal = $this->stocked(0.0);
        $this->link($supplier, $young);
        $this->link($supplier, $seasonal);
        $today = new \DateTimeImmutable('today');
        $yearAgo = $today->modify(\sprintf('-%d days', SeasonalSalesForecast::daysInTheYearBefore($today)));
        $seasonal->getProduct()->setCreatedAt($today->modify('-2 years'))->save($this->getPropelConnection());
        $this->sold($seasonal, 10.0, $yearAgo->modify('+1 day'));
        $this->sold($seasonal, 10.0, $yearAgo->modify('-1 day'));
        $this->sold($seasonal, 10.0, $today->modify('-1 day'));

        $crawler = $this->client->request('GET', self::LIST_URL);
        self::assertSame('simple', $crawler->filter('#replenishment-forecast-mode option[selected]')->attr('value'), 'simple by default');
        self::assertCount(0, $crawler->filter('[data-testid="replenishment-line-forecast"]'), 'no mention while every line is simple');
        $token = $this->token($crawler);

        $this->client->request('POST', self::LIST_URL.'/settings', ['_token' => $token, 'forecast_days' => '90', 'coverage_days' => '30', 'forecast_mode' => 'weekly']);
        self::assertSame('simple', ConfigQuery::read(ReplenishmentSettings::FORECAST_MODE, 'simple'), 'an unknown mode is refused');

        $this->client->request('POST', self::LIST_URL.'/settings', ['_token' => $token, 'forecast_days' => '90', 'coverage_days' => '30', 'forecast_mode' => 'seasonal']);
        self::assertSame('seasonal', ConfigQuery::read(ReplenishmentSettings::FORECAST_MODE));

        $crawler = $this->client->request('GET', self::LIST_URL);
        self::assertSame('seasonal', $crawler->filter('#replenishment-forecast-mode option[selected]')->attr('value'));
        $youngLine = $crawler->filter(\sprintf('[data-combination="%d"] [data-testid="replenishment-line-forecast"]', $young->getId()));
        self::assertSame('simple', $youngLine->attr('data-method'));
        self::assertSame(SeasonalSalesForecast::NEW_ARTICLE, $youngLine->attr('data-fallback'));
        self::assertStringContainsString('article less than fifteen months old', $youngLine->text());
        $seasonalLine = $crawler->filter(\sprintf('[data-combination="%d"] [data-testid="replenishment-line-forecast"]', $seasonal->getId()));
        self::assertSame('seasonal', $seasonalLine->attr('data-method'));
        self::assertNull($seasonalLine->attr('data-fallback'));

        $this->client->request('POST', self::LIST_URL.'/settings', ['_token' => $token, 'forecast_days' => '90', 'coverage_days' => '30', 'forecast_mode' => 'simple']);
        self::assertCount(0, $this->client->request('GET', self::LIST_URL)->filter('[data-testid="replenishment-line-forecast"]'), 'back to simple');
    }

    public function testTheDashboardCardGivesTheFiguresOfTheScreenOnceASupplierExists(): void
    {
        SupplierQuery::create()->deleteAll($this->getPropelConnection());
        self::assertCount(0, $this->client->request('GET', '/admin')->filter('[data-testid="dashboard-purchasing"]'), 'no card before a first supplier');

        $supplier = $this->supplier('Replenishment dashboard');
        $this->link($supplier, $this->stocked(1.0));

        $screen = $this->client->request('GET', self::LIST_URL);
        $count = $screen->filter('[data-testid="replenishment-line-quantity"]')->reduce(static fn ($input): bool => (float) $input->attr('value') > 0)->count();
        $card = $this->client->request('GET', '/admin')->filter('[data-testid="dashboard-purchasing"]');

        self::assertCount(1, $card);
        self::assertSame((string) $count, trim($card->filter('[data-testid="dashboard-to-order-count"]')->text()));
        self::assertSame('0', trim($card->filter('[data-testid="dashboard-late-supplier-orders-count"]')->text()));
        self::assertStringEndsWith('/admin/supplier-orders?late=1', (string) $card->filter('[data-testid="dashboard-late-supplier-orders"] a')->attr('href'), 'the late orders open the list filtered on them');
        self::assertCount(1, $this->client->request('GET', self::LIST_URL)->filter('[data-testid="bo-nav-purchasing-replenishment"]'));
    }

    public function testTheLateCountOfTheDashboardIsTheSizeOfTheFilteredList(): void
    {
        $supplier = $this->supplier('Replenishment late');
        $service = $this->getService(SupplierOrderService::class);
        $today = new \DateTimeImmutable('today');

        // The date of the order is past but its line is up to date; the second order has a late line.
        foreach ([['-5 days', '+3 days'], ['+2 days', '-1 day']] as [$orderDate, $lineDate]) {
            $order = $service->createDraft($supplier->getId());
            $service->addLine($order->getId(), $this->stocked(1.0)->getId(), 1.0, 'en_US');
            $service->markSent($order->getId(), $today->modify('-10 days'));
            $service->setExpectedOn($order->getId(), $today->modify($orderDate));
            SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->update(['ExpectedOn' => $today->modify($lineDate)]);
        }

        $card = $this->client->request('GET', '/admin')->filter('[data-testid="dashboard-purchasing"]');
        $shown = (int) trim($card->filter('[data-testid="dashboard-late-supplier-orders-count"]')->text());
        $list = $this->client->request('GET', '/admin/supplier-orders?late=1');
        preg_match('/\d+/', $list->filter('[data-testid="supplier-orders-total"]')->text(), $found);

        self::assertGreaterThanOrEqual(1, $shown);
        self::assertSame($shown, (int) $found[0], 'the dashboard counts what the late filter lists');
    }

    public function testWithoutTheRightOnTheSupplierOrdersNeitherScreenNorCard(): void
    {
        $this->link($this->supplier('Replenishment hidden'), $this->stocked(1.0));
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => self::ALL, AdminResources::PRODUCT => self::ALL]));

        $this->client->request('GET', self::LIST_URL);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $home = $this->client->request('GET', '/admin');
        self::assertCount(0, $home->filter('[data-testid="dashboard-purchasing"]'));
        self::assertCount(0, $home->filter('[data-testid="bo-nav-purchasing-replenishment"]'));

        $this->client->request('POST', self::LIST_URL.'/create-orders', ['_token' => 'x', 'lines' => []]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testTheFormThatCreatesTheOrdersCannotBeSentTwice(): void
    {
        $supplier = $this->supplier('Replenishment once');
        $this->link($supplier, $this->stocked(1.0));

        $form = $this->client->request('GET', self::LIST_URL)->filter('[data-testid="replenishment-form"]');

        self::assertCount(1, $form);
        self::assertStringContainsString('bo-submit-once', (string) $form->attr('data-controller'), 'a double click creates the drafts twice');
        self::assertStringContainsString('submit->bo-submit-once#lock', (string) $form->attr('data-action'));
        self::assertStringContainsString('bo-replenishment', (string) $form->attr('data-controller'), 'the preview keeps its controller');
    }

    public function testTheOrderedQuantityLeavesTheDraftsOutAndShowsThemInABadge(): void
    {
        $supplier = $this->supplier('Replenishment ordered');
        $mixed = $this->stocked(0.0);
        $draftOnly = $this->stocked(0.0);
        $plain = $this->stocked(0.0);
        // The 10 sent units must not cover the threshold, or the article leaves the screen.
        $mixed->setLowStockThreshold(20)->save($this->getPropelConnection());
        foreach ([$mixed, $draftOnly, $plain] as $article) {
            $this->link($supplier, $article);
        }
        $service = $this->getService(SupplierOrderService::class);
        $sent = $service->createDraft($supplier->getId());
        $service->addLine($sent->getId(), $mixed->getId(), 10.0, 'en_US');
        $service->markSent($sent->getId(), new \DateTimeImmutable('today'));
        $draft = $service->createDraft($supplier->getId());
        $service->addLine($draft->getId(), $mixed->getId(), 4.0, 'en_US');
        $service->addLine($draft->getId(), $draftOnly->getId(), 4.0, 'en_US');

        foreach (['en_US' => ['Ordered', '4 in draft'], 'fr_FR' => ['Commandé', '4 en brouillon']] as $locale => [$header, $badge]) {
            $crawler = $this->client->request('GET', self::LIST_URL.'?lang='.$locale);
            $cell = static fn (ProductSaleElements $article, string $testid) => $crawler->filter(\sprintf('[data-combination="%d"] [data-testid="%s"]', $article->getId(), $testid));

            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $locale);
            self::assertStringContainsString($header, $crawler->filter('thead')->text(), $locale);
            self::assertStringNotContainsString('%quantity%', (string) $cell($mixed, 'replenishment-line-in-draft')->html(), $locale.': no raw key');
            self::assertSame('10', preg_replace('/\D.*$/s', '', trim($cell($mixed, 'replenishment-line-expected')->text())), $locale.': ordered without the draft');
            self::assertStringContainsString($badge, $cell($mixed, 'replenishment-line-in-draft')->text(), $locale);
            self::assertSame('0', preg_replace('/\D.*$/s', '', trim($cell($draftOnly, 'replenishment-line-expected')->text())), $locale.': a draft alone orders nothing');
            self::assertCount(1, $cell($draftOnly, 'replenishment-line-in-draft'), $locale);
            self::assertCount(0, $cell($plain, 'replenishment-line-in-draft'), $locale.': no draft, no badge');
            self::assertStringNotContainsString($locale === 'en_US' ? 'Expected' : 'Attendu', $crawler->filter('thead')->text(), $locale);
        }
    }

    public function testTheOrderedAndDraftQuantitiesKeepTheirDecimals(): void
    {
        $supplier = $this->supplier('Replenishment decimals');
        $article = $this->stocked(0.0);
        $article->setQuantityDecimals(1)->save($this->getPropelConnection());
        $this->link($supplier, $article);
        $service = $this->getService(SupplierOrderService::class);
        $sent = $service->createDraft($supplier->getId());
        $service->addLine($sent->getId(), $article->getId(), 2.5, 'en_US');
        $service->markSent($sent->getId(), new \DateTimeImmutable('today'));
        $draft = $service->createDraft($supplier->getId());
        $service->addLine($draft->getId(), $article->getId(), 1.5, 'en_US');
        // The article is now counted by the unit: what was ordered must not be rounded with it.
        $article->setQuantityDecimals(0)->save($this->getPropelConnection());

        foreach (['en_US' => ['2.5', '1.5 in draft'], 'fr_FR' => ['2,5', '1,5 en brouillon']] as $locale => [$ordered, $badge]) {
            $crawler = $this->client->request('GET', self::LIST_URL.'?lang='.$locale);
            $cell = static fn (string $testid): string => trim($crawler->filter(\sprintf('[data-combination="%d"] [data-testid="%s"]', $article->getId(), $testid))->text());

            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $locale);
            self::assertSame($ordered.' '.$badge, $cell('replenishment-line-expected'), $locale);
            self::assertSame($badge, $cell('replenishment-line-in-draft'), $locale);
        }
    }

    /**
     * @param array<string, string> $values
     */
    private function supplier(string $name, array $values = []): Supplier
    {
        $supplier = new Supplier();
        $supplier
            ->setName($name)
            ->setActive(1)
            ->setCurrencyId(Currency::getDefaultCurrency()->getId())
            ->setFreeShippingAmount($values['freeShippingAmount'] ?? null)
            ->save($this->getPropelConnection());

        return $supplier;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function link(Supplier $supplier, ProductSaleElements $saleElements, array $values = []): ProductSaleElementsSupplier
    {
        $link = new ProductSaleElementsSupplier();
        $link
            ->setSupplierId($supplier->getId())
            ->setProductSaleElementsId($saleElements->getId())
            ->setPrice($values['price'] ?? null)
            ->setPackQuantity($values['packQuantity'] ?? null)
            ->setMinimumQuantity($values['minimumQuantity'] ?? null)
            ->setLeadTimeDays($values['leadTimeDays'] ?? null)
            ->setSupplierRef($values['supplierRef'] ?? null)
            ->setIsMain(isset($values['position']) ? 0 : 1)
            ->setPosition($values['position'] ?? 0)
            ->save($this->getPropelConnection());

        return $link;
    }

    private function sold(ProductSaleElements $saleElements, float $quantity, \DateTimeImmutable $day): void
    {
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setCreatedAt($day->setTime(12, 0))->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['productSaleElementsId' => $saleElements->getId(), 'quantity' => $quantity, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);
    }

    private function stocked(float $stock): ProductSaleElements
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency(), ['ref' => 'REPLENISHMENT-'.uniqid('', false)]);
        $saleElements = $product->getDefaultSaleElements();
        $saleElements->setQuantity($stock)->setLowStockThreshold(null)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save($this->getPropelConnection());

        return $saleElements;
    }

    /**
     * @param array<string, list<string>> $grants
     */
    private function restrictedAdmin(array $grants): Admin
    {
        $admin = $this->factory->restrictedAdmin($grants);
        $admin->eraseCredentials();

        return $admin;
    }

    /** The core of the shop counts a default lead time, the screen then offers it: not the published core yet. */
    private static function coreCountsADefaultLeadTime(): bool
    {
        return method_exists(ReplenishmentSettings::class, 'defaultLeadTimeDays');
    }

    private function token(\Symfony\Component\DomCrawler\Crawler $crawler): string
    {
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', (string) $crawler->html(), $matches), 'The page renders the back-office token.');

        return $matches[1];
    }
}
