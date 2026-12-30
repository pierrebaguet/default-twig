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

use BackOfficeDefaultTwigBundle\Service\Purchasing\PurchasingSupport;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Supplier\SupplierData;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkData;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkService;
use Thelia\Domain\Purchasing\Supplier\SupplierService;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\Currency;
use Thelia\Model\ImportQuery;
use Thelia\Model\Map\ProductSaleElementsSupplierTableMap;
use Thelia\Model\Map\SupplierTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierClosureQuery;
use Thelia\Model\SupplierQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The supplier screens of the back office: the purchasing menu, the list and the sheet of a
 * supplier, the suppliers tab of the product sheet, and the filter of the product list.
 */
final class SupplierBackOfficeTest extends WebIntegrationTestCase
{
    private const LIST_URL = '/admin/suppliers';

    private const ALL = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private SupplierService $suppliers;

    private SupplierLinkService $links;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!class_exists(SupplierQuery::class)) {
            self::markTestSkipped('The core does not carry the suppliers yet.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $admin = $this->factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $this->suppliers = new SupplierService($this->getService(EventDispatcherInterface::class));
        $this->links = new SupplierLinkService($this->getService(EventDispatcherInterface::class));
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testBeforeAnySupplierTheMenuOnlyOffersTheSuppliers(): void
    {
        SupplierQuery::create()->deleteAll($this->getPropelConnection());

        $crawler = $this->client->request('GET', self::LIST_URL);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="suppliers-empty"]'));
        $menu = $crawler->filter('[data-testid="bo-nav-purchasing"]');
        self::assertCount(1, $menu);
        self::assertCount(1, $menu->filter('a.nav-link[href]')->reduce(static fn ($link): bool => str_ends_with((string) $link->attr('href'), self::LIST_URL)));
        self::assertCount(1, $menu->filter('ul a'), 'Only the suppliers entry before a first supplier.');
    }

    public function testTheOtherPurchasingEntriesWaitForAFirstSupplier(): void
    {
        SupplierQuery::create()->deleteAll($this->getPropelConnection());
        $support = new PurchasingSupport();

        self::assertTrue($support->isAvailable());
        self::assertFalse($support->hasSuppliers());

        $this->supplier('First of all');
        self::assertFalse($support->hasSuppliers(), 'Read once per request.');

        $support->reset();
        self::assertTrue($support->hasSuppliers());
    }

    public function testASupplierIsCreatedWithItsNameAloneAndItsSheetSaved(): void
    {
        $token = $this->sessionToken();

        $this->client->request('POST', self::LIST_URL.'/create', ['_token' => $token, 'name' => 'Textiles Martin']);
        $supplier = SupplierQuery::create()->findOneByName('Textiles Martin');
        self::assertNotNull($supplier);
        self::assertTrue($this->client->getResponse()->isRedirect(self::LIST_URL.'/'.$supplier->getId()));

        $this->client->request('POST', self::LIST_URL.'/'.$supplier->getId().'/save', [
            '_token' => $token,
            'name' => 'Textiles Martin',
            'order_email' => 'achats@martin.example',
            'lead_time_days' => '10',
            'minimum_order_amount' => '150,5',
            'currency_id' => (string) Currency::getDefaultCurrency()->getId(),
            'sending_mode' => 'automatic',
        ]);
        SupplierTableMap::clearInstancePool();
        $stored = SupplierQuery::create()->findPk($supplier->getId());
        self::assertSame('achats@martin.example', $stored?->getOrderEmail());
        self::assertSame(10, (int) $stored?->getLeadTimeDays());
        self::assertSame('150.500000', $stored?->getMinimumOrderAmount());
        self::assertSame('automatic', $stored?->getSendingMode());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$supplier->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('Textiles Martin', $crawler->filter('[data-testid="supplier-name"]')->attr('value'));
    }

    public function testTheSendingTimeShowsForAnAutomaticSupplierAndNotForAManualOneAndIsSaved(): void
    {
        if (!class_exists('Thelia\\Model\\SupplierOrderLineOrder')) {
            self::markTestSkipped('The core does not send the sales once a day yet: its suppliers have no sending time.');
        }

        $token = $this->sessionToken();
        $manual = $this->suppliers->create(new SupplierData(name: 'Manual '.uniqid('', false), currencyId: (int) Currency::getDefaultCurrency()->getId()));
        $automatic = $this->suppliers->create(new SupplierData(name: 'Automatic '.uniqid('', false), orderEmail: 'achats@auto.example', currencyId: (int) Currency::getDefaultCurrency()->getId(), sendingMode: SupplierSendingMode::Automatic));

        $sheet = $this->client->request('GET', self::LIST_URL.'/'.$manual->getId());
        self::assertCount(0, $sheet->filter('[data-testid="supplier-sending-time"]'));
        self::assertStringNotContainsString('Sent at once', $sheet->html(), 'The automatic mode no longer sends at once.');

        $sheet = $this->client->request('GET', self::LIST_URL.'/'.$automatic->getId());
        self::assertSame('17:00', $sheet->filter('[data-testid="supplier-sending-time"]')->attr('value'), 'The default hour of a supplier.');
        self::assertStringContainsString('Sent daily', $sheet->filter('#supplier-sending-mode')->text());

        $this->client->request('POST', self::LIST_URL.'/'.$automatic->getId().'/save', [
            '_token' => $token,
            'name' => (string) $automatic->getName(),
            'order_email' => 'achats@auto.example',
            'currency_id' => (string) Currency::getDefaultCurrency()->getId(),
            'sending_mode' => 'automatic',
            'sending_time' => '09:30',
        ]);

        self::assertSame('09:30', $this->client->request('GET', self::LIST_URL.'/'.$automatic->getId())->filter('[data-testid="supplier-sending-time"]')->attr('value'));
        SupplierTableMap::clearInstancePool();
        self::assertSame('09:30:00', SupplierQuery::create()->findPk($automatic->getId())?->getSendingTime('H:i:s'));
    }

    public function testAnHourThatIsNotOneIsRefusedAndNothingIsWritten(): void
    {
        if (!class_exists('Thelia\\Model\\SupplierOrderLineOrder')) {
            self::markTestSkipped('The core does not send the sales once a day yet: its suppliers have no sending time.');
        }

        $token = $this->sessionToken();
        $supplier = $this->suppliers->create(new SupplierData(name: 'Refused '.uniqid('', false), orderEmail: 'achats@refused.example', currencyId: (int) Currency::getDefaultCurrency()->getId(), sendingMode: SupplierSendingMode::Automatic));

        $this->client->request('POST', self::LIST_URL.'/'.$supplier->getId().'/save', [
            '_token' => $token,
            'name' => 'Renamed',
            'order_email' => 'achats@refused.example',
            'currency_id' => (string) Currency::getDefaultCurrency()->getId(),
            'sending_mode' => 'automatic',
            'sending_time' => '25:99',
        ]);

        SupplierTableMap::clearInstancePool();
        $stored = SupplierQuery::create()->findPk($supplier->getId());
        self::assertSame('17:00:00', $stored?->getSendingTime('H:i:s'));
        self::assertNotSame('Renamed', $stored?->getName(), 'A refused sheet writes nothing.');
    }

    public function testASupplierKeepsACountryTheShopHidesFromItsBuyers(): void
    {
        $token = $this->sessionToken();
        $supplier = $this->supplier('Far away');
        $country = CountryQuery::create()->findOneByVisible(1, $this->getPropelConnection());
        self::assertNotNull($country);
        $supplier->setCountryId($country->getId())->save($this->getPropelConnection());
        $country->setVisible(0)->save($this->getPropelConnection());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$supplier->getId());

        self::assertCount(1, $crawler->filter('select[name="country_id"] option[value="'.$country->getId().'"][selected]'), 'Saving the sheet again keeps the country.');
    }

    public function testAnAmountTooLargeIsRefusedWithAMessageNotAServerError(): void
    {
        $supplier = $this->supplier('Huge');

        $this->client->request('POST', self::LIST_URL.'/'.$supplier->getId().'/save', ['_token' => $this->sessionToken(), 'name' => 'Huge', 'minimum_order_amount' => '99999999999']);

        self::assertResponseStatusCodeSame(422);
        $crawler = $this->client->getCrawler();
        self::assertStringContainsString('10,000,000,000', $crawler->filter('body')->text(), 'The rule is told to the administrator.');
        SupplierTableMap::clearInstancePool();
        self::assertNull(SupplierQuery::create()->findPk($supplier->getId())?->getMinimumOrderAmount());
    }

    public function testAClosureShowsAsTheNextOneAndAWrongOneIsRefused(): void
    {
        $supplier = $this->supplier('Closed');
        $token = $this->sessionToken();
        $start = (new \DateTimeImmutable('+10 days'))->format('Y-m-d');
        $end = (new \DateTimeImmutable('+30 days'))->format('Y-m-d');

        $this->client->request('POST', self::LIST_URL.'/'.$supplier->getId().'/closures', ['_token' => $token, 'starts_on' => $start, 'ends_on' => $end, 'label' => 'Summer']);
        $this->client->request('POST', self::LIST_URL.'/'.$supplier->getId().'/closures', ['_token' => $token, 'starts_on' => $end, 'ends_on' => $start]);

        self::assertSame(1, SupplierClosureQuery::create()->filterBySupplierId($supplier->getId())->count(), 'A closure that ends before it starts is refused.');
        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$supplier->getId());
        self::assertCount(1, $crawler->filter('[data-testid="supplier-next-closure"]'));
    }

    public function testADeactivatedSupplierIsNoLongerOfferedOnTheProductButKeepsItsLinks(): void
    {
        [$product, $saleElements] = $this->product(1);
        $supplier = $this->supplier('Sleeping');
        $this->links->attach((int) $supplier->getId(), (int) $saleElements[0]->getId(), new SupplierLinkData());

        $this->client->request('POST', self::LIST_URL.'/'.$supplier->getId().'/toggle-active', ['_token' => $this->sessionToken()]);

        SupplierTableMap::clearInstancePool();
        self::assertSame(0, (int) SupplierQuery::create()->findPk($supplier->getId())?->getActive());
        self::assertSame(1, ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->count());
        $crawler = $this->client->request('GET', '/admin/products/'.$product->getId().'/suppliers');
        self::assertCount(0, $crawler->filter('select[name="supplier_id"] option[value="'.$supplier->getId().'"]'), 'An inactive supplier is not offered.');
        self::assertStringContainsString('Sleeping', $crawler->filter('[data-testid="product-suppliers-table"]')->text(), 'Its link stays.');
    }

    public function testTheProductTabLinksCopiesAndKeepsOneMain(): void
    {
        [$product, $sizes] = $this->product(8);
        $first = $this->supplier('First');
        $second = $this->supplier('Second');
        $token = $this->sessionToken();
        $tab = '/admin/products/'.$product->getId().'/suppliers';

        $this->client->request('POST', $tab, ['_token' => $token, 'supplier_id' => $first->getId(), 'product_sale_elements_id' => $sizes[0]->getId(), 'supplier_ref' => ['new' => 'TS'], 'price' => ['new' => '4,5'], 'pack_quantity' => ['new' => '6']]);
        $link = ProductSaleElementsSupplierQuery::create()->filterBySupplierId($first->getId())->findOneByProductSaleElementsId($sizes[0]->getId());
        self::assertNotNull($link);
        self::assertSame(1, (int) $link->getIsMain());
        self::assertSame('4.500000', $link->getPrice());

        $this->client->request('POST', $tab.'/'.$link->getId().'/copy', ['_token' => $token]);
        self::assertSame(8, ProductSaleElementsSupplierQuery::create()->filterBySupplierId($first->getId())->count(), 'The eight combinations are filled.');

        $this->client->request('POST', $tab, ['_token' => $token, 'supplier_id' => $second->getId(), 'product_sale_elements_id' => $sizes[0]->getId()]);
        $secondLink = ProductSaleElementsSupplierQuery::create()->filterBySupplierId($second->getId())->findOneByProductSaleElementsId($sizes[0]->getId());
        $this->client->request('POST', $tab.'/'.$secondLink?->getId().'/main', ['_token' => $token]);

        ProductSaleElementsSupplierTableMap::clearInstancePool();
        self::assertSame(1, ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($sizes[0]->getId())->filterByIsMain(1)->count(), 'One main supplier stays.');
        self::assertSame(1, (int) ProductSaleElementsSupplierQuery::create()->findPk($secondLink?->getId())?->getIsMain());

        $crawler = $this->client->request('GET', '/admin/products/update?product_id='.$product->getId().'&current_tab=suppliers');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="product-tab-suppliers"]'));
        self::assertCount(8, $crawler->filter('[data-testid^="product-suppliers-combination-"]'));
    }

    public function testARefusedSupplierLinkKeepsWhatWasTyped(): void
    {
        [$product, $saleElements] = $this->product(1);
        $link = $this->links->attach((int) $this->supplier('Kept')->getId(), (int) $saleElements[0]->getId(), new SupplierLinkData());
        $token = $this->sessionToken();
        $id = (string) $link->getId();

        $page = $this->client->request('POST', '/admin/products/'.$product->getId().'/suppliers', ['_token' => $token, 'link_id' => $id, 'supplier_ref' => [$id => 'TYPED-REF'], 'pack_quantity' => [$id => 'many']]);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('TYPED-REF', $page->filter('input[name="supplier_ref['.$id.']"]')->attr('value'));
        self::assertSame('many', $page->filter('input[name="pack_quantity['.$id.']"]')->attr('value'));
    }

    public function testRemovingTheLastSupplierOfACombinationOrderedAtEachSaleWarnsThatNothingWillBeOrdered(): void
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency());
        $saleElements = $product->getDefaultSaleElements();
        $saleElements->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save();
        $token = $this->sessionToken();
        $this->client->request('POST', self::LIST_URL.'/quick-create', ['_token' => $token, 'name' => 'Only One', 'product_id' => $product->getId(), 'product_sale_elements_id' => $saleElements->getId()]);
        $link = ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($saleElements->getId())->findOne();

        $this->client->request('POST', '/admin/products/'.$product->getId().'/suppliers/'.$link?->getId().'/delete', ['_token' => $token]);

        $page = $this->client->followRedirect();
        self::assertStringContainsString('Nothing will be ordered from a supplier for '.$saleElements->getRef(), $page->filter('body')->text());
    }

    public function testALinkOfAnotherProductIsRefused(): void
    {
        [$product] = $this->product(1);
        [, $otherSaleElements] = $this->product(1);
        $link = $this->links->attach((int) $this->supplier('Other')->getId(), (int) $otherSaleElements[0]->getId(), new SupplierLinkData());

        $this->client->request('POST', '/admin/products/'.$product->getId().'/suppliers/'.$link->getId().'/delete', ['_token' => $this->sessionToken()]);

        self::assertNotNull(ProductSaleElementsSupplierQuery::create()->findPk($link->getId()));
    }

    public function testAProductQuickCreatesASupplierLinkedToItsCombination(): void
    {
        [$product, $saleElements] = $this->product(1);

        $this->client->request('POST', self::LIST_URL.'/quick-create', ['_token' => $this->sessionToken(), 'name' => 'Quick One', 'product_id' => $product->getId(), 'product_sale_elements_id' => $saleElements[0]->getId()]);

        self::assertTrue($this->client->getResponse()->isRedirect(), 'Back on the product sheet.');
        self::assertStringContainsString('current_tab=suppliers', (string) $this->client->getResponse()->headers->get('Location'));
        $supplier = SupplierQuery::create()->findOneByName('Quick One');
        self::assertNotNull($supplier);
        self::assertSame(1, (int) ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->findOne()?->getIsMain());
    }

    public function testAQuickCreationForAnUnknownCombinationCreatesNothing(): void
    {
        [$product] = $this->product(1);
        [, $otherSaleElements] = $this->product(1);
        $token = $this->sessionToken();

        $this->client->request('POST', self::LIST_URL.'/quick-create', ['_token' => $token, 'name' => 'Ghost One', 'product_id' => $product->getId(), 'product_sale_elements_id' => 999999]);
        self::assertTrue($this->client->getResponse()->isRedirect(), 'Back on the product, the refusal shown.');
        self::assertNull(SupplierQuery::create()->findOneByName('Ghost One'));

        $this->client->request('POST', self::LIST_URL.'/quick-create', ['_token' => $token, 'name' => 'Ghost Two', 'product_id' => $product->getId(), 'product_sale_elements_id' => $otherSaleElements[0]->getId()], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'A combination of another product is refused, not a server error.');
        self::assertNull(SupplierQuery::create()->findOneByName('Ghost Two'));
    }

    public function testAQuickCreationAskedInJsonAnswersTheNewSupplier(): void
    {
        $this->client->request('POST', self::LIST_URL.'/quick-create', ['_token' => $this->sessionToken(), 'name' => 'Json One'], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('Json One', $data['name']);
    }

    public function testWithoutThePurchasePriceRightTheTabShowsNoPriceAndKeepsTheStoredOne(): void
    {
        [$product, $saleElements] = $this->product(1);
        $link = $this->links->attach((int) $this->supplier('Priced')->getId(), (int) $saleElements[0]->getId(), new SupplierLinkData(price: '12.34'));
        $token = $this->sessionToken();
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => self::ALL, AdminResources::PRODUCT => self::ALL]));

        $crawler = $this->client->request('GET', '/admin/products/'.$product->getId().'/suppliers');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="product-supplier-price"]'));
        self::assertStringNotContainsString('12.34', (string) $this->client->getResponse()->getContent());

        $this->client->request('POST', '/admin/products/'.$product->getId().'/suppliers', ['_token' => $token, 'link_id' => $link->getId(), 'supplier_ref' => [(string) $link->getId() => 'NEW'], 'price' => [(string) $link->getId() => '1']]);

        ProductSaleElementsSupplierTableMap::clearInstancePool();
        $stored = ProductSaleElementsSupplierQuery::create()->findPk($link->getId());
        self::assertSame('NEW', $stored?->getSupplierRef());
        self::assertSame('12.340000', $stored?->getPrice(), 'A price sent without the right is ignored, even when the field is not shown.');
    }

    public function testCopyingWithoutThePurchasePriceRightKeepsThePricesOfTheOtherCombinations(): void
    {
        [$product, $sizes] = $this->product(2);
        $supplier = $this->supplier('Copied');
        $this->links->attach((int) $supplier->getId(), (int) $sizes[1]->getId(), new SupplierLinkData(price: '9'));
        $link = $this->links->attach((int) $supplier->getId(), (int) $sizes[0]->getId(), new SupplierLinkData(supplierRef: 'COPIED', price: '1'));
        $token = $this->sessionToken();
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => self::ALL, AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]));

        $this->client->request('POST', '/admin/products/'.$product->getId().'/suppliers/'.$link->getId().'/copy', ['_token' => $token]);

        ProductSaleElementsSupplierTableMap::clearInstancePool();
        $sibling = ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->findOneByProductSaleElementsId($sizes[1]->getId());
        self::assertSame('9.000000', $sibling?->getPrice());
        self::assertSame('COPIED', $sibling?->getSupplierRef(), 'The other values are copied.');
    }

    public function testWithoutTheSupplierRightNeitherMenuNorTabNorScreen(): void
    {
        [$product] = $this->product(1);
        $token = $this->sessionToken();
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::PRODUCT => self::ALL]));

        $this->client->request('GET', self::LIST_URL);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', self::LIST_URL.'/create', ['_token' => $token, 'name' => 'Nope']);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertNull(SupplierQuery::create()->findOneByName('Nope'));

        $crawler = $this->client->request('GET', '/admin/products/update?product_id='.$product->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="product-tab-suppliers"]'));
        self::assertCount(0, $crawler->filter('[data-testid="bo-nav-purchasing"]'));
    }

    public function testTheProductListFiltersBySupplier(): void
    {
        [$linked, $saleElements] = $this->product(1);
        [$other] = $this->product(1);
        $supplier = $this->supplier('Filter Supplier');
        $this->links->attach((int) $supplier->getId(), (int) $saleElements[0]->getId(), new SupplierLinkData());

        $crawler = $this->client->request('GET', '/admin/products?supplier_id='.$supplier->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $table = $crawler->filter('table tbody')->text('');
        self::assertStringContainsString((string) $linked->getRef(), $table);
        self::assertStringNotContainsString((string) $other->getRef(), $table);
        self::assertCount(1, $crawler->filter('[data-testid="product-filter-supplier"]'));
    }

    public function testWithoutTheSupplierRightTheProductListIgnoresTheSupplierFilter(): void
    {
        [$linked, $saleElements] = $this->product(1);
        [$other] = $this->product(1);
        $supplier = $this->supplier('Hidden Filter');
        $this->links->attach((int) $supplier->getId(), (int) $saleElements[0]->getId(), new SupplierLinkData());
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::PRODUCT => self::ALL]));

        $crawler = $this->client->request('GET', '/admin/products?supplier_id='.$supplier->getId().'&q=SUPPLIER-TEST');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $table = $crawler->filter('table tbody')->text('');
        self::assertStringContainsString((string) $linked->getRef(), $table);
        self::assertStringContainsString((string) $other->getRef(), $table, 'The filter is ignored: the products of no supplier are listed too.');
        self::assertCount(0, $crawler->filter('[data-testid="product-filter-supplier"]'), 'The selector is not rendered.');
        self::assertStringNotContainsString('Hidden Filter', (string) $this->client->getResponse()->getContent(), 'The name of the supplier is not sent.');
    }

    public function testTheSupplierLinksImportNeedsTheRightToUpdateTheSuppliers(): void
    {
        $import = ImportQuery::create()->findOneByRef('thelia.import.supplier_links');
        self::assertNotNull($import);
        $token = $this->sessionToken();
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::IMPORT => self::ALL, AdminResources::SUPPLIER => [AccessManager::VIEW]]));

        $crawler = $this->client->request('GET', '/admin/import/'.$import->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $formAction = '/admin/import/'.$import->getId();
        self::assertCount(0, $crawler->filter('form[action$="'.$formAction.'"][method="post"] [type="submit"]'), 'No launch is offered.');

        $this->client->request('POST', $formAction, ['_token' => $token]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode(), 'The right on the imports is not enough.');

        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::IMPORT => self::ALL, AdminResources::SUPPLIER => self::ALL]));
        $this->client->request('POST', $formAction, ['_token' => $token]);
        self::assertNotSame(403, $this->client->getResponse()->getStatusCode(), 'With the update right on the suppliers it goes on to the file checks.');
    }

    public function testWithoutTheSupplierRightTheSupplierLinksImportIsNeitherListedNorOpened(): void
    {
        $import = ImportQuery::create()->findOneByRef('thelia.import.supplier_links');
        self::assertNotNull($import);
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::IMPORT => self::ALL]));

        $crawler = $this->client->request('GET', '/admin/import');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('a[href$="/admin/import/'.$import->getId().'"]'), 'The import is not listed.');

        $this->client->request('GET', '/admin/import/'.$import->getId());
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/admin/import/'.$import->getId().'/template');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::IMPORT => self::ALL, AdminResources::SUPPLIER => [AccessManager::VIEW]]));
        $crawler = $this->client->request('GET', '/admin/import');
        self::assertCount(1, $crawler->filter('a.bo-action--upload[href$="/admin/import/'.$import->getId().'"]'), 'With the right on the suppliers it is listed.');
    }

    public function testASupplierAlreadyLinkedToACombinationIsNotOfferedAgainAndKeepsItsLine(): void
    {
        [$product, $sizes] = $this->product(2);
        $linked = $this->supplier('Linked');
        $free = $this->supplier('Free');
        $link = $this->links->attach((int) $linked->getId(), (int) $sizes[0]->getId(), new SupplierLinkData(supplierRef: 'KEEP', leadTimeDays: 4));
        $tab = '/admin/products/'.$product->getId().'/suppliers';

        $crawler = $this->client->request('GET', $tab);
        $offered = static fn (string $testId, int $supplierId): int => $crawler->filter('[data-testid="'.$testId.'"] select[name="supplier_id"] option[value="'.$supplierId.'"]')->count();
        self::assertSame(0, $offered('product-supplier-add-'.$sizes[0]->getId(), (int) $linked->getId()), 'Not offered on the combination that has it.');
        self::assertSame(1, $offered('product-supplier-add-'.$sizes[0]->getId(), (int) $free->getId()));
        self::assertSame(1, $offered('product-supplier-add-'.$sizes[1]->getId(), (int) $linked->getId()), 'Still offered on the other combination.');

        $this->client->request('POST', $tab, ['_token' => $this->sessionToken(), 'supplier_id' => $linked->getId(), 'product_sale_elements_id' => $sizes[0]->getId()]);

        ProductSaleElementsSupplierTableMap::clearInstancePool();
        $stored = ProductSaleElementsSupplierQuery::create()->findPk($link->getId());
        self::assertSame('KEEP', $stored?->getSupplierRef(), 'The line is not overwritten.');
        self::assertSame(4, (int) $stored?->getLeadTimeDays());
        self::assertSame(1, ProductSaleElementsSupplierQuery::create()->filterBySupplierId($linked->getId())->filterByProductSaleElementsId($sizes[0]->getId())->count());
    }

    public function testADisabledSupplierThatStaysMainSaysItIsNoLongerOrdered(): void
    {
        [$product, $sizes] = $this->product(1);
        $supplier = $this->supplier('Dormant');
        $this->links->attach((int) $supplier->getId(), (int) $sizes[0]->getId(), new SupplierLinkData());
        $tab = '/admin/products/'.$product->getId().'/suppliers';

        self::assertCount(0, $this->client->request('GET', $tab)->filter('[data-testid="product-supplier-main-disabled"]'));

        $this->client->request('POST', self::LIST_URL.'/'.$supplier->getId().'/toggle-active', ['_token' => $this->sessionToken()]);
        $crawler = $this->client->request('GET', $tab);

        self::assertCount(1, $crawler->filter('[data-testid="product-supplier-main"]'));
        self::assertCount(1, $crawler->filter('[data-testid="product-supplier-main-disabled"]'));
    }

    public function testTheListAndTheMessagesOfTheSheetAreInFrench(): void
    {
        $supplier = $this->supplier('Textiles');
        $crawler = $this->client->request('GET', self::LIST_URL.'?lang=fr_FR');
        $body = $crawler->filter('body')->text();
        $columns = $crawler->filter('table thead th')->each(static fn ($header): string => trim($header->text()));

        self::assertStringContainsString('Statut', $body);
        self::assertContains('Combinaisons', $columns, 'The column of the combinations supplied reads like the product sheet.');
        self::assertNotContains('Déclinaisons', $columns, 'A combination is not an attribute.');
        self::assertStringNotContainsString('État/région', $body);

        $token = $this->sessionToken();
        $save = self::LIST_URL.'/'.$supplier->getId().'/save';

        $this->client->request('POST', $save, ['_token' => $token, 'name' => 'Textiles', 'phone' => str_repeat('1', 21)]);
        $message = $this->client->getCrawler()->filter('body')->text();
        self::assertStringContainsString('La valeur dépasse 20 caractères.', $message);
        self::assertStringNotContainsString('The value is longer', $message);

        $this->client->request('POST', $save, ['_token' => $token, 'name' => 'Textiles', 'lead_time_days' => '-3']);
        self::assertStringContainsString('Le délai doit être un nombre de jours positif ou nul', $this->client->getCrawler()->filter('body')->text());
    }

    public function testTheTradeTermsOfTheSheetNeedTheRightOnThePurchasePricesAndAreKeptWithoutIt(): void
    {
        $supplier = $this->suppliers->create(new SupplierData(name: 'Terms '.uniqid('', false), minimumOrderAmount: '500.5', freeShippingAmount: '900.9'));
        $sheet = self::LIST_URL.'/'.$supplier->getId();

        $crawler = $this->client->request('GET', $sheet);
        self::assertSame('500.50', $crawler->filter('#supplier-minimum')->attr('value'));
        self::assertSame('900.90', $crawler->filter('#supplier-free-shipping')->attr('value'));

        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => self::ALL]));
        $crawler = $this->client->request('GET', $sheet);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('#supplier-minimum, #supplier-free-shipping'));
        self::assertStringNotContainsString('500.5', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('900.9', (string) $this->client->getResponse()->getContent());

        // The sheet saved without the fields does not clear them; posting them is ignored too.
        $this->client->request('POST', $sheet.'/save', ['_token' => $this->sessionToken(), 'name' => 'Terms renamed', 'minimum_order_amount' => '1', 'free_shipping_amount' => '2']);
        SupplierTableMap::clearInstancePool();
        $stored = SupplierQuery::create()->findPk($supplier->getId());
        self::assertSame('Terms renamed', $stored?->getName());
        self::assertSame('500.500000', $stored?->getMinimumOrderAmount());
        self::assertSame('900.900000', $stored?->getFreeShippingAmount());

        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]));
        self::assertCount(1, $this->client->request('GET', $sheet)->filter('#supplier-minimum'));
    }

    public function testTheQuickCreationAlsoNeedsTheRightToLinkASupplierToACombination(): void
    {
        [$product, $saleElements] = $this->product(1);
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => [AccessManager::VIEW, AccessManager::CREATE], AdminResources::PRODUCT => self::ALL]));
        $token = $this->sessionToken();

        // The product tab links with the right to update the suppliers: so does the quick creation.
        $this->client->request('POST', self::LIST_URL.'/quick-create', ['_token' => $token, 'name' => 'Quick Denied', 'product_id' => $product->getId(), 'product_sale_elements_id' => $saleElements[0]->getId()]);
        self::assertNull(SupplierQuery::create()->findOneByName('Quick Denied'), 'nothing is created');
        self::assertSame(0, ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($saleElements[0]->getId())->count());

        $this->client->request('POST', self::LIST_URL.'/quick-create', ['_token' => $token, 'name' => 'Quick Denied Json', 'product_id' => $product->getId(), 'product_sale_elements_id' => $saleElements[0]->getId()], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertNull(SupplierQuery::create()->findOneByName('Quick Denied Json'));

        // Creating a supplier alone stays what the right to create allows.
        $this->client->request('POST', self::LIST_URL.'/quick-create', ['_token' => $token, 'name' => 'Quick Alone'], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertNotNull(SupplierQuery::create()->findOneByName('Quick Alone'));
    }

    public function testAProfileThatMayUpdateThePricesWithoutSeeingThemKeepsThePriceOfALink(): void
    {
        [$product, $saleElements] = $this->product(1);
        $link = $this->links->attach((int) $this->supplier('Blind writer')->getId(), (int) $saleElements[0]->getId(), new SupplierLinkData(price: '12.34'));
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => self::ALL, AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::UPDATE]]));

        $crawler = $this->client->request('GET', '/admin/products/'.$product->getId().'/suppliers');
        self::assertCount(0, $crawler->filter('[data-testid="product-supplier-price"]'), 'the field is not shown without the right to see it');

        // What the tab posts: no price field.
        $this->client->request('POST', '/admin/products/'.$product->getId().'/suppliers', ['_token' => $this->sessionToken(), 'link_id' => $link->getId(), 'supplier_ref' => [(string) $link->getId() => 'KEPT']]);

        ProductSaleElementsSupplierTableMap::clearInstancePool();
        $stored = ProductSaleElementsSupplierQuery::create()->findPk($link->getId());
        self::assertSame('KEPT', $stored?->getSupplierRef());
        self::assertSame('12.340000', $stored?->getPrice(), 'a price that was not posted is not cleared');
    }

    public function testTheSheetFormatsItsDatesAndFiguresInTheLanguageOfTheBackOffice(): void
    {
        $supplier = $this->suppliers->create(new SupplierData(name: 'Formats '.uniqid('', false), currencyId: (int) Currency::getDefaultCurrency()->getId()));
        [, $saleElements] = $this->product(1);
        $this->links->attach((int) $supplier->getId(), (int) $saleElements[0]->getId(), new SupplierLinkData(price: '1.234567'));
        ProductSaleElementsQuery::create()->filterById($saleElements[0]->getId())->update(['Quantity' => 1234.5], $this->getPropelConnection());
        $this->suppliers->addClosure((int) $supplier->getId(), new \DateTimeImmutable('2031-03-04'), new \DateTimeImmutable('2031-03-18'), 'Holidays');
        $sheet = self::LIST_URL.'/'.$supplier->getId();

        $english = $this->client->request('GET', $sheet.'?lang=en')->filter('body')->text();
        self::assertStringContainsString('1.234567', $english, 'the price keeps its decimals');
        self::assertStringContainsString('1,234.5', $english, 'the stock keeps its decimals');
        self::assertStringContainsString('Mar 4, 2031', $english);
        self::assertStringNotContainsString('04/03/2031', $english);

        $french = $this->client->request('GET', $sheet.'?lang=fr')->filter('body')->text();
        self::assertStringContainsString('1,234567', $french);
        self::assertMatchesRegularExpression('/1[\x{202F}\x{00A0} ]234,5/u', $french);
        self::assertStringContainsString('4 mars 2031', $french);
    }

    private function supplier(string $name): Supplier
    {
        return $this->suppliers->create(new SupplierData(name: $name));
    }

    /**
     * @return array{Product, list<ProductSaleElements>}
     */
    private function product(int $combinations): array
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency(), ['ref' => 'SUPPLIER-TEST-'.uniqid('', false)]);
        $saleElements = [$product->getDefaultSaleElements()];

        for ($i = 1; $i < $combinations; ++$i) {
            $saleElements[] = $this->factory->productSaleElement($product);
        }

        return [$product, $saleElements];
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

    private function sessionToken(): string
    {
        $html = (string) $this->client->request('GET', self::LIST_URL)->html();
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches), 'The page renders the back-office token.');

        return $matches[1];
    }
}
