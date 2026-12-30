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

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Catalog\Bundle\BundleCompositionService;
use Thelia\Domain\Purchasing\Margin\MarginCalculator;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Order;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\Supplier;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Integration\Domain\Catalog\Bundle\BuildsBundles;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The margins of the back office: beside the prices of the combinations, on the order sheet and
 * in the margin report, for the administrators who hold the right on the purchase prices and
 * margins, and nowhere for the others.
 */
final class MarginBackOfficeTest extends WebIntegrationTestCase
{
    use BuildsBundles;

    private const ALL = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!class_exists(MarginCalculator::class)) {
            self::markTestSkipped('The core does not compute margins yet.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheCombinationShowsTheMarginOfItsPriceAndOfItsSalePrice(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $saleElements = $this->costedSaleElements('10.000000');

        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$saleElements->getProductId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $row = $crawler->filter(\sprintf('tbody[data-testid="combinations-row-%d"]', $saleElements->getId()));
        self::assertSame('10.000000', $row->attr('data-bo-pse-margin-cost-value'));
        $priceLine = $row->filter(\sprintf('[data-testid="combinations-margin-price-%d"]', $saleElements->getId()));
        self::assertCount(1, $priceLine);
        self::assertStringContainsString('15', $priceLine->text(), 'Sold 25 excl. tax, bought 10.');
        self::assertStringContainsString('60', $priceLine->text());
        self::assertStringContainsString('2.50', $priceLine->text());
        self::assertCount(0, $priceLine->filter('input'), 'The margin is shown, never a field that would be submitted.');
    }

    public function testTheMarginOfTheSalePriceIsShownOnlyWhileTheCombinationIsOnPromotion(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $saleElements = $this->costedSaleElements('10.000000');
        $selector = \sprintf('[data-testid="combinations-margin-sale-price-%d"]', $saleElements->getId());
        $url = '/admin/products/combinations/tab?product_id='.$saleElements->getProductId();

        $saleElements->setPromo(0)->save($this->getPropelConnection());
        $crawler = $this->client->request('GET', $url);
        self::assertSame('', trim($crawler->filter($selector)->text()), 'A sale price that is not active has no margin.');

        $saleElements->setPromo(1)->save($this->getPropelConnection());
        $crawler = $this->client->request('GET', $url);
        self::assertStringContainsString('10', $crawler->filter($selector)->text(), 'Sold 20 on promotion, bought 10.');
        self::assertStringContainsString('50', $crawler->filter($selector)->text());
    }

    public function testABundleShowsTheSumOfTheCostsOfItsComponentsAndNothingWhenOneHasNone(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $example = $this->exampleBundle($this->factory, $this->getService(BundleCompositionService::class));
        $this->costOf($example['bikeProduct']->getDefaultSaleElements(), '100.000000');
        $bundleSaleElements = $example['bundle']->getDefaultSaleElements();
        $rowSelector = \sprintf('tbody[data-testid="combinations-row-%d"]', $bundleSaleElements->getId());

        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$example['bundle']->getId());
        self::assertCount(0, $crawler->filter($rowSelector.'[data-bo-pse-margin-cost-value]'), 'A component without cost: the bundle has no cost, never a partial sum.');

        $this->costOf($example['helmetProduct']->getDefaultSaleElements(), '5.000000');
        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$example['bundle']->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('110.000000', $crawler->filter($rowSelector)->attr('data-bo-pse-margin-cost-value'), '1 bike at 100 and 2 helmets at 5: the default composition.');
    }

    public function testWithoutTheRightOrWithoutCostNoMarginIsShown(): void
    {
        $costed = $this->costedSaleElements('10.000000');
        $uncosted = $this->costedSaleElements(null);

        $this->as([AdminResources::PRODUCT => self::ALL]);
        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$costed->getProductId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-bo-pse-margin-target]'));
        self::assertStringNotContainsString('10.000000', (string) $this->client->getResponse()->getContent());

        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$uncosted->getProductId());
        self::assertCount(0, $crawler->filter('[data-bo-pse-margin-target]'), 'Without cost: no margin, not a margin of zero.');
    }

    public function testTheOrderSheetShowsItsMarginToWhoMaySeeIt(): void
    {
        $order = $this->orderWithACost();

        $this->as([AdminResources::ORDER => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/order/update/'.$order->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('15', $crawler->filter('[data-testid="order-margin-amount"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="order-margin-without-cost"]'), 'The line without cost is signalled.');
        self::assertCount(0, $crawler->filter('[data-testid="order-margin-indicative"]'), 'A paid order has a firm margin.');

        $this->as([AdminResources::ORDER => self::ALL]);
        $crawler = $this->client->request('GET', '/admin/order/update/'.$order->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="order-margin-card"]'));
    }

    public function testTheMarginCardOfAnUnpaidOrderSaysItIsIndicative(): void
    {
        $order = $this->orderWithACost();
        $order->setStatusId(OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_NOT_PAID)->getId())->save($this->getPropelConnection());

        $this->as([AdminResources::ORDER => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/order/update/'.$order->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Unpaid order: indicative margin', $crawler->filter('[data-testid="order-margin-indicative"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="order-margin-card"]'));
    }

    public function testTheMarginReportIsOpenToTheRightOnThePurchasePricesOnly(): void
    {
        $this->orderWithACost();

        $this->as([AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/reports/margin?period=today&by=product');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="report-margin-table"]'));
        self::assertStringContainsString('MARGIN-COSTED', $crawler->filter('[data-testid="report-margin-table"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="bo-nav-margin-report"]'));

        $this->as([AdminResources::ORDER => self::ALL, AdminResources::EXPORT => self::ALL]);
        $this->client->request('GET', '/admin/reports/margin');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testTheMarginReportListsAPageOfProductsUnderTheTotalOfThePeriod(): void
    {
        $order = $this->orderWithACost();
        for ($index = 1; $index <= 30; ++$index) {
            $this->factory->orderProduct($order, ['productRef' => 'MARGIN-PAGED-'.$index, 'price' => '3.000000', 'promoPrice' => '3.000000', 'quantity' => 1.0])
                ->setUnitCost('1.000000')
                ->save($this->getPropelConnection());
        }
        $this->as([AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        $url = '/admin/reports/margin?period=custom&from='.$today.'&to='.$today.'&by=product';

        $first = $this->client->request('GET', $url);
        self::assertCount(25, $first->filter('[data-testid="report-margin-row"]'));
        $pages = $first->filter('[data-testid="report-pagination"]');
        self::assertCount(1, $pages);
        self::assertStringContainsString('by=product', (string) $pages->filter('a[href*="page=2"]')->first()->attr('href'));
        self::assertStringContainsString('from='.$today, (string) $pages->filter('a[href*="page=2"]')->first()->attr('href'));

        $second = $this->client->request('GET', $url.'&page=2');
        $references = static fn (Crawler $page): array => $page->filter('[data-testid="report-margin-row"] td:first-child')->each(static fn (Crawler $cell): string => trim($cell->text()));
        self::assertNotEmpty($references($second));
        self::assertSame([], array_intersect($references($first), $references($second)));
        self::assertSame($first->filter('[data-testid="report-margin-total"]')->text(), $second->filter('[data-testid="report-margin-total"]')->text(), 'The total is the one of the period, not of the page.');

        $beyond = $this->client->request('GET', $url.'&page=9999');
        self::assertGreaterThan(0, $beyond->filter('[data-testid="report-margin-row"]')->count(), 'A page beyond the last shows the last.');
    }

    public function testTheMarginReportOfASalesRepresentativeCountsTheirPortfolioOnly(): void
    {
        if ((new \ReflectionMethod(MarginCalculator::class, 'report'))->getNumberOfParameters() < 6) {
            self::markTestSkipped('The margin report of this core takes no portfolio.');
        }

        $this->orderWithACost();
        $url = '/admin/reports/margin?period=today&by=product';

        $this->as([AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        self::assertStringContainsString('MARGIN-COSTED', $this->client->request('GET', $url)->filter('body')->text());

        $rep = $this->factory->restrictedAdmin([AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $this->getService(SalesRepPortfolioService::class)->markSalesRep((int) $rep->getId(), true);
        $rep->setIsSalesRep(1);
        $rep->eraseCredentials();
        $this->getService(PortfolioResolver::class)->reset();
        $this->injector->setAdmin($rep);

        $page = $this->client->request('GET', $url)->filter('body')->text();
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('MARGIN-COSTED', $page, 'The order is of nobody in the portfolio.');
    }

    /**
     * @param array<string, list<int>> $grants
     */
    private function as(array $grants): void
    {
        $admin = $this->factory->restrictedAdmin($grants);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    private function costedSaleElements(?string $cost): ProductSaleElements
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency());
        $saleElements = $product->getDefaultSaleElements();
        ProductPriceQuery::create()
            ->filterByProductSaleElementsId($saleElements->getId())
            ->filterByCurrencyId(Currency::getDefaultCurrency()->getId())
            ->findOneOrCreate()
            ->setPrice('25.000000')
            ->setPromoPrice('20.000000')
            ->setFromDefaultCurrency(0)
            ->save($this->getPropelConnection());

        if (null !== $cost) {
            $supplier = (new Supplier())->setName('Margin supplier')->setCurrencyId(Currency::getDefaultCurrency()->getId());
            $supplier->save($this->getPropelConnection());
            (new ProductSaleElementsSupplier())
                ->setSupplierId($supplier->getId())
                ->setProductSaleElementsId($saleElements->getId())
                ->setPrice($cost)
                ->setIsMain(1)
                ->save($this->getPropelConnection());
        }

        return $saleElements;
    }

    private function costOf(ProductSaleElements $saleElements, string $cost): void
    {
        $supplier = (new Supplier())->setName('Margin supplier')->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $supplier->save($this->getPropelConnection());
        (new ProductSaleElementsSupplier())
            ->setSupplierId($supplier->getId())
            ->setProductSaleElementsId($saleElements->getId())
            ->setPrice($cost)
            ->setIsMain(1)
            ->save($this->getPropelConnection());
    }

    private function orderWithACost(): Order
    {
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $this->factory->orderProduct($order, ['productRef' => 'MARGIN-COSTED', 'title' => 'Margin costed', 'price' => '25.000000', 'promoPrice' => '25.000000'])
            ->setUnitCost('10.000000')->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['productRef' => 'MARGIN-UNCOSTED', 'title' => 'Margin uncosted', 'price' => '20.000000', 'promoPrice' => '20.000000']);

        return $order;
    }
}
