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
use Thelia\Core\Serializer\SerializerManager;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\DataTransfer\ExportHandler;
use Thelia\Domain\Purchasing\Replenishment\OverstockCalculator;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\ExportQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\Supplier;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The overstock screen of the back office: the items that cover more days of sales than the duration
 * asked, for the administrators who read the products, with the value of the surplus only for
 * those who also hold the right on the purchase prices and margins.
 */
final class OverstockBackOfficeTest extends WebIntegrationTestCase
{
    private const ALL = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!class_exists(OverstockCalculator::class)) {
            self::markTestSkipped('The core does not compute the overstock yet.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
        ConfigQuery::write('replenishment_forecast_days', '90');
        ConfigQuery::write('sales_forecast_mode', 'simple');
        ConfigQuery::write('overstock_coverage_days', '180');
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheScreenListsTheItemAndHidesTheValueFromAnAdministratorWithoutThePurchasePriceRight(): void
    {
        $item = $this->selling(400.0, '2.500000');

        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/reports/overstock');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $row = $this->rowOf($crawler, $item);
        self::assertStringContainsString('400', $row->filter('[data-testid="overstock-coverage"]')->text());
        self::assertStringContainsString('220', $row->filter('[data-testid="overstock-surplus"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="overstock-value"]'), 'no value column');
        self::assertCount(0, $crawler->filter('[data-testid="overstock-total-value"]'));
        self::assertCount(0, $crawler->filter('[data-testid="overstock-sort-value"]'));
        self::assertStringNotContainsString('550', $crawler->filter('[data-testid="report-overstock"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="bo-nav-overstock-report"]'), 'no menu entry of its own: the overstock is a tab of the stock report');
    }

    public function testTheValueIsShownWithTheRightOnThePurchasePrices(): void
    {
        $known = $this->selling(400.0, '2.500000');
        $unknown = $this->selling(400.0, null);

        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW], AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/reports/overstock');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('550', $this->rowOf($crawler, $known)->filter('[data-testid="overstock-value"]')->text());
        self::assertStringContainsString('Unknown', $this->rowOf($crawler, $unknown)->filter('[data-testid="overstock-value"]')->text(), 'an unknown value, never a zero');
        self::assertStringContainsString('550', $crawler->filter('[data-testid="overstock-total-value"]')->text(), 'the known values added up, the unknown one left out');
        self::assertCount(1, $crawler->filter('[data-testid="overstock-sort-value"]'));
    }

    public function testTheScreenIsClosedWithoutTheRightOnTheProducts(): void
    {
        $this->as([AdminResources::ORDER => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $this->client->request('GET', '/admin/reports/overstock');

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testTheDurationOfTheScreenChangesWhatIsListed(): void
    {
        $item = $this->selling(400.0, null);
        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW]]);

        $crawler = $this->client->request('GET', '/admin/reports/overstock?days=500');
        self::assertNull($this->findRow($crawler, $item), '400 days of sales are under the 500 allowed');

        $crawler = $this->client->request('GET', '/admin/reports/overstock?days=100');
        self::assertStringContainsString('300', $this->rowOf($crawler, $item)->filter('[data-testid="overstock-surplus"]')->text());
        self::assertSame('100', $crawler->filter('[data-testid="overstock-days"]')->attr('value'));

        $crawler = $this->client->request('GET', '/admin/reports/overstock?days=abc&sort=nonsense&page=999');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'a value that is not a duration, a sort or a page reads as the default');
        self::assertSame('180', $crawler->filter('[data-testid="overstock-days"]')->attr('value'));
    }

    public function testAnInvalidDurationIsToldAndTheDefaultIsApplied(): void
    {
        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW]]);

        foreach (['0', '-5', 'abc', '3651', '1.5'] as $days) {
            $crawler = $this->client->request('GET', '/admin/reports/overstock?days='.urlencode($days));

            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertCount(1, $crawler->filter('[data-testid="overstock-days-refused"]'), 'days='.$days);
            self::assertStringContainsString('between 1 and 3650 days: 180 days applied', $crawler->filter('[data-testid="overstock-days-refused"]')->text());
            self::assertSame('180', $crawler->filter('[data-testid="overstock-days"]')->attr('value'));
        }

        foreach (['/admin/reports/overstock', '/admin/reports/overstock?days=120', '/admin/reports/overstock?days=3650'] as $url) {
            $crawler = $this->client->request('GET', $url);

            self::assertCount(0, $crawler->filter('[data-testid="overstock-days-refused"]'), $url);
        }
    }

    public function testTheLargestValueComesFirstAndTheExportCarriesTheDuration(): void
    {
        $cheap = $this->selling(400.0, '1.000000');
        $dear = $this->selling(400.0, '9.000000');

        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW], AdminResources::PURCHASE_PRICE => [AccessManager::VIEW], AdminResources::EXPORT => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/reports/overstock?days=150');

        $refs = $crawler->filter('[data-testid="overstock-row"]')->each(static fn ($row): string => $row->text());
        $positions = [];

        foreach ([$dear, $cheap] as $item) {
            foreach ($refs as $index => $text) {
                if (str_contains($text, $item->getRef())) {
                    $positions[$item->getId()] = $index;
                }
            }
        }

        self::assertLessThan($positions[$cheap->getId()], $positions[$dear->getId()], 'the larger value first');
        self::assertCount(1, $crawler->filter('[data-testid="report-export-form"] input[name="filters[coverage_days]"][value="150"]'));
    }

    public function testWithoutTheRightOnThePurchasePricesTheOrderIsNeverTheOneOfTheValues(): void
    {
        $longer = $this->selling(1000.0, '1.000000');
        $dearer = $this->selling(400.0, '9.000000');

        foreach (['/admin/reports/overstock', '/admin/reports/overstock?sort=value', '/admin/reports/overstock?sort=value&direction=asc'] as $url) {
            $this->as([AdminResources::PRODUCT => [AccessManager::VIEW]]);
            $crawler = $this->client->request('GET', $url);
            $texts = $crawler->filter('[data-testid="overstock-row"]')->each(static fn ($row): string => $row->text());
            $position = static function (ProductSaleElements $item) use ($texts): int {
                foreach ($texts as $index => $text) {
                    if (str_contains($text, $item->getRef())) {
                        return $index;
                    }
                }

                return -1;
            };

            self::assertLessThan($position($dearer), $position($longer), $url.': the longer coverage first');
        }

        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW], AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/reports/overstock');
        $texts = $crawler->filter('[data-testid="overstock-row"]')->each(static fn ($row): string => $row->text());
        $first = null;

        foreach ($texts as $index => $text) {
            foreach ([$longer, $dearer] as $item) {
                if (str_contains($text, $item->getRef())) {
                    $first ??= $item;
                }
            }
        }

        self::assertSame($dearer->getId(), $first?->getId(), 'with the right: the larger value first');
    }

    public function testTheFormOfAScheduledReportHidesThePeriodOfAnExportWithoutRange(): void
    {
        $this->as([AdminResources::EXPORT => self::ALL, AdminResources::ORDER => self::ALL]);
        $crawler = $this->client->request('GET', '/admin/scheduled-reports/new');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('bo-report-period', $crawler->filter('[data-testid="scheduled-report-form"]')->attr('data-controller'));
        $overstock = $crawler->filter('option[value="thelia.export.overstock"]');
        self::assertCount(1, $overstock);
        self::assertSame('0', $overstock->attr('data-date-range'), 'no date range: the screen hides the period');
        self::assertStringContainsString('coverage duration allowed', (string) $overstock->attr('data-period-note'), 'the duration is the setting of the shop');
        self::assertStringNotContainsString('overstock_coverage_days', (string) $overstock->attr('data-period-note'), 'a merchant reads no variable name');
        self::assertSame('1', $crawler->filter('option[value="thelia.export.orders"]')->attr('data-date-range'));
        self::assertSame('', (string) $crawler->filter('option[value="thelia.export.orders"]')->attr('data-period-note'));
        self::assertCount(1, $crawler->filter('[data-bo-report-period-target="period"]'));
        self::assertCount(1, $crawler->filter('[data-testid="report-period-note"]'));
    }

    public function testTheOpenOrderOfTheItemIsLinkedOnlyToWhoCanOpenTheSupplierOrders(): void
    {
        $item = $this->selling(150.0, null);
        $service = $this->getService(SupplierOrderService::class);
        $supplier = (new Supplier())->setName('Textiles Martin')->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $supplier->save($this->getPropelConnection());
        $order = $service->createDraft($supplier->getId());
        $service->addLine($order->getId(), $item->getId(), 100.0, 'en_US');
        $service->markSent($order->getId(), new \DateTimeImmutable('today'));

        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW], AdminResources::SUPPLIER_ORDER => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/reports/overstock');
        $cell = $this->rowOf($crawler, $item)->filter('[data-testid="overstock-orders"]');

        self::assertStringContainsString('Textiles Martin', $cell->text());
        self::assertSame('/admin/supplier-orders/'.$order->getId(), $cell->filter('a')->attr('href'));

        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/reports/overstock');
        $cell = $this->rowOf($crawler, $item)->filter('[data-testid="overstock-orders"]');

        self::assertStringContainsString($order->getRef(), $cell->text());
        self::assertCount(0, $cell->filter('a'));
    }

    public function testTheOrderedQuantityLeavesTheDraftsOutAndShowsThemInABadge(): void
    {
        [$mixed, $plain] = $this->withOrderAndDraft();
        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW]]);

        foreach (['en_US' => ['Ordered', '4 in draft'], 'fr_FR' => ['Commandé', '4 en brouillon']] as $locale => [$header, $badge]) {
            $crawler = $this->client->request('GET', '/admin/reports/overstock?lang='.$locale);

            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $locale);
            self::assertStringContainsString($header, $crawler->filter('thead')->text(), $locale);
            self::assertStringNotContainsString('%quantity%', (string) $crawler->html(), $locale.': no raw key');
            self::assertSame('10', preg_replace('/\D.*$/s', '', trim($this->rowOf($crawler, $mixed)->filter('[data-testid="overstock-expected"]')->text())), $locale.': ordered without the draft');
            self::assertStringContainsString($badge, $this->rowOf($crawler, $mixed)->filter('[data-testid="overstock-in-draft"]')->text(), $locale);
            self::assertCount(0, $this->rowOf($crawler, $plain)->filter('[data-testid="overstock-in-draft"]'), $locale.': no draft, no badge');
        }

        self::assertStringNotContainsString('Ordered', $this->client->request('GET', '/admin/reports/overstock?lang=fr_FR')->filter('thead')->text(), 'no raw English header in French');
    }

    public function testNothingOrderedReadsAsADashAndKeepsTheDraftBadge(): void
    {
        [, $plain] = $this->withOrderAndDraft();
        $drafted = $this->selling(400.0, null);
        $service = $this->getService(SupplierOrderService::class);
        $supplier = (new Supplier())->setName('Overstock draft only')->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $supplier->save($this->getPropelConnection());
        $service->addLine($service->createDraft($supplier->getId())->getId(), $drafted->getId(), 4.0, 'en_US');

        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/reports/overstock');

        $cell = $this->rowOf($crawler, $plain)->filter('[data-testid="overstock-expected"]');
        self::assertSame('-', trim($cell->text()));
        self::assertCount(1, $cell->filter('span.text-muted'));

        $cell = $this->rowOf($crawler, $drafted)->filter('[data-testid="overstock-expected"]');
        self::assertSame('-', trim($cell->filter('span.text-muted')->text()));
        self::assertStringContainsString('4 in draft', $cell->filter('[data-testid="overstock-in-draft"]')->text());
    }

    public function testTheOrderedAndDraftQuantitiesKeepTheirDecimals(): void
    {
        $item = $this->selling(400.0, null);
        $item->setQuantityDecimals(1)->save($this->getPropelConnection());
        $service = $this->getService(SupplierOrderService::class);
        $supplier = (new Supplier())->setName('Overstock decimals')->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $supplier->save($this->getPropelConnection());
        $sent = $service->createDraft($supplier->getId());
        $service->addLine($sent->getId(), $item->getId(), 2.5, 'en_US');
        $service->markSent($sent->getId(), new \DateTimeImmutable('today'));
        $service->addLine($service->createDraft($supplier->getId())->getId(), $item->getId(), 1.5, 'en_US');
        $item->setQuantityDecimals(0)->save($this->getPropelConnection());
        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW]]);

        foreach (['en_US' => '2.5 1.5 in draft', 'fr_FR' => '2,5 1,5 en brouillon'] as $locale => $expected) {
            $row = $this->rowOf($this->client->request('GET', '/admin/reports/overstock?lang='.$locale), $item);

            self::assertSame($expected, trim($row->filter('[data-testid="overstock-expected"]')->text()), $locale);
        }
    }

    public function testTheOrderedQuantityAndTheBadgeOfTheScreenAreThoseOfTheExport(): void
    {
        [$mixed] = $this->withOrderAndDraft();
        $this->as([AdminResources::PRODUCT => [AccessManager::VIEW]]);
        $row = $this->rowOf($this->client->request('GET', '/admin/reports/overstock'), $mixed);

        $event = $this->getService(ExportHandler::class)->export(
            ExportQuery::create()->findOneByRef('thelia.export.overstock') ?? self::fail('No overstock export.'),
            $this->getService(SerializerManager::class)->get('thelia.csv'),
            null,
            LangQuery::create()->findOneByLocale('en_US'),
            false,
            false,
            null,
            null,
            null,
            null,
            false,
        );
        $handle = fopen($event->getFilePath(), 'r');
        $headers = fgetcsv($handle, null, ',', '"', '');
        $exported = null;

        while (false !== ($line = fgetcsv($handle, null, ',', '"', ''))) {
            if (\count($line) === \count($headers) && $mixed->getRef() === array_combine($headers, $line)['Reference']) {
                $exported = array_combine($headers, $line);
            }
        }

        fclose($handle);
        @unlink($event->getFilePath());

        self::assertNotNull($exported, 'the item is in the export');
        self::assertSame($exported['On order'], preg_replace('/\D.*$/s', '', trim($row->filter('[data-testid="overstock-expected"]')->text())));
        self::assertSame($exported['In draft'], preg_replace('/\D.*$/s', '', trim($row->filter('[data-testid="overstock-in-draft"]')->text())));
    }

    /**
     * @return array{ProductSaleElements, ProductSaleElements} an item at 10 ordered and 4 in draft, then one without any
     */
    private function withOrderAndDraft(): array
    {
        $mixed = $this->selling(400.0, null);
        $plain = $this->selling(400.0, null);
        $service = $this->getService(SupplierOrderService::class);
        $supplier = (new Supplier())->setName('Overstock ordered')->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $supplier->save($this->getPropelConnection());
        $sent = $service->createDraft($supplier->getId());
        $service->addLine($sent->getId(), $mixed->getId(), 10.0, 'en_US');
        $service->markSent($sent->getId(), new \DateTimeImmutable('today'));
        $draft = $service->createDraft($supplier->getId());
        $service->addLine($draft->getId(), $mixed->getId(), 4.0, 'en_US');

        return [$mixed, $plain];
    }

    private function rowOf(\Symfony\Component\DomCrawler\Crawler $crawler, ProductSaleElements $item): \Symfony\Component\DomCrawler\Crawler
    {
        return $this->findRow($crawler, $item) ?? self::fail(\sprintf('%s is not on the screen.', $item->getRef()));
    }

    private function findRow(\Symfony\Component\DomCrawler\Crawler $crawler, ProductSaleElements $item): ?\Symfony\Component\DomCrawler\Crawler
    {
        foreach ($crawler->filter('[data-testid="overstock-row"]') as $node) {
            $row = new \Symfony\Component\DomCrawler\Crawler($node);

            if (str_contains($row->text(), $item->getRef())) {
                return $row;
            }
        }

        return null;
    }

    /**
     * An item that sells once a day over the 90 days of the forecast, with a main supplier at the cost given.
     */
    private function selling(float $stock, ?string $cost): ProductSaleElements
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency());
        $item = $product->getDefaultSaleElements();
        $item->setQuantity($stock)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save($this->getPropelConnection());
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setCreatedAt(new \DateTimeImmutable('-10 days'))->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['productSaleElementsId' => $item->getId(), 'quantity' => 90.0, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);

        if (null !== $cost) {
            $supplier = (new Supplier())->setName('Overstock supplier')->setCurrencyId(Currency::getDefaultCurrency()->getId());
            $supplier->save($this->getPropelConnection());
            (new ProductSaleElementsSupplier())
                ->setSupplierId($supplier->getId())
                ->setProductSaleElementsId($item->getId())
                ->setPrice($cost)
                ->setIsMain(1)
                ->save($this->getPropelConnection());
        }

        return $item;
    }

    /**
     * @param array<string, list<string>> $grants
     */
    private function as(array $grants): void
    {
        $admin = $this->factory->restrictedAdmin($grants);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }
}
