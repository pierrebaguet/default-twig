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

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Purchasing\Supplier\SupplierData;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkData;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkService;
use Thelia\Domain\Purchasing\Supplier\SupplierService;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\SupplierOrderLineTableMap;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Model\SupplierOrderReceptionQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The supplier order screens of the back office: the list, the sheet of a draft, its sending,
 * the confirmation of the supplier, the receptions and their cancellation, and the rights.
 */
final class SupplierOrderBackOfficeTest extends WebIntegrationTestCase
{
    private const LIST_URL = '/admin/supplier-orders';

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

        if (!class_exists(SupplierOrderQuery::class)) {
            self::markTestSkipped('The core does not carry the supplier orders yet.');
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

    public function testTheStateOfAnOrderIsLabelledAsAStatusInFrench(): void
    {
        $body = $this->client->request('GET', self::LIST_URL.'?lang=fr_FR')->filter('body')->text();

        self::assertStringContainsString('État', $body);
        self::assertStringNotContainsString('État/région', $body, 'The state of an order is not a region of an address.');
    }

    public function testADraftIsPreparedSentChangedConfirmedReceivedCancelledAndReceivedInFull(): void
    {
        $supplier = $this->supplier('Journey');
        [$pack] = $this->article($supplier, 'JOURNEY-PACK', packQuantity: 6.0, price: '2.5', stock: 10);
        [$scanned] = $this->article($supplier, 'JOURNEY-SCAN', ean: '3760000000017', price: '4', stock: 3);
        [$third] = $this->article($supplier, 'JOURNEY-THIRD', price: '1', stock: 0);
        $token = $this->sessionToken();

        // Draft: one order of the supplier, in its currency.
        $this->client->request('POST', self::LIST_URL.'/create', ['_token' => $token, 'supplier_id' => $supplier->getId()]);
        $order = SupplierOrderQuery::create()->filterBySupplierId($supplier->getId())->findOne();
        self::assertNotNull($order);
        self::assertSame('draft', $order->getState());
        self::assertTrue($this->client->getResponse()->isRedirect(self::LIST_URL.'/'.$order->getId()));
        $url = self::LIST_URL.'/'.$order->getId();

        // Search by the start of a reference, then add: 5 on a pack of 6 becomes 6.
        $this->client->request('GET', $url.'/search?q=JOURNEY-PA');
        $found = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertContains((int) $pack->getId(), array_column($found['results'], 'id'));
        $this->client->request('POST', $url.'/lines', ['_token' => $token, 'product_sale_elements_id' => $pack->getId(), 'quantity' => '5']);
        $packLine = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOneByProductSaleElementsId($pack->getId());
        self::assertSame(6.0, (float) $packLine?->getQuantity());

        // An exact EAN adds the line straight away and answers JSON, as the scanner does.
        $this->client->request('POST', $url.'/lines', ['_token' => $token, 'ean' => '3760000000017'], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['ok']);
        $this->client->request('POST', $url.'/lines', ['_token' => $token, 'product_sale_elements_id' => $third->getId(), 'quantity' => '2']);
        self::assertSame(3, SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->count());

        $crawler = $this->client->request('GET', $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(3, $crawler->filter('[data-so-line]'));
        self::assertStringContainsString('21', $crawler->filter('[data-testid="supplier-order-total"]')->text(), '6 x 2.5 + 1 x 4 + 2 x 1.');
        self::assertSame('', trim($crawler->filter('[data-testid="supplier-order-message"]')->text()), 'The message is empty: the e-mail template carries the greeting and the sentence.');

        // Send: marked as sent, each line dated.
        $this->client->request('POST', $url.'/mark-sent', ['_token' => $token]);
        $order = $this->reload($order);
        self::assertSame('sent', $order->getState());
        self::assertNotNull($order->getExpectedOn());

        // A quantity typed on a line is rounded up to the pack and the page is told so.
        $this->client->request('POST', $url.'/lines/'.$packLine?->getId(), ['_token' => $token, 'quantity' => '7'], [], ['HTTP_ACCEPT' => 'application/json']);
        $saved = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertEquals(12.0, $saved['quantity'], '7 on packs of 6 becomes 12');
        self::assertStringContainsString('12', (string) $saved['notice']);

        // Changed after it was sent: the shop is offered to send it again.
        $this->client->request('POST', $url.'/lines/'.$packLine?->getId(), ['_token' => $token, 'quantity' => '12', 'unit_price' => '2,5']);
        $crawler = $this->client->request('GET', $url);
        self::assertCount(1, $crawler->filter('[data-testid="supplier-order-resend-banner"]'));
        $this->client->request('POST', $url.'/mark-sent', ['_token' => $token]);
        self::assertSame(0, (int) $this->reload($order)->getResendNeeded());

        // Confirmation: 4 instead of 12 on a line, a later date. The block is folded by default.
        $crawler = $this->client->request('GET', $url);
        self::assertCount(1, $crawler->filter('#supplier-order-confirmation.collapse:not(.show)'));
        self::assertCount(0, $crawler->filter('[data-testid="supplier-order-lines"] [data-testid="confirm-quantity"]'), 'The confirmed columns only live in the folded block.');
        $later = (new \DateTimeImmutable('+40 days'))->format('Y-m-d');
        $this->client->request('POST', $url.'/confirm', ['_token' => $token, 'acknowledged_on' => date('Y-m-d'), 'acknowledgement_ref' => 'AR-1', 'lines' => [(string) $packLine?->getId() => ['quantity' => '4', 'date' => $later]]]);
        SupplierOrderLineTableMap::clearInstancePool();
        $confirmed = SupplierOrderLineQuery::create()->findPk($packLine?->getId());
        self::assertSame(4.0, (float) $confirmed?->getConfirmedQuantity());
        self::assertSame($later, $confirmed?->getConfirmedOn('Y-m-d'));
        $crawler = $this->client->request('GET', $url);
        self::assertCount(1, $crawler->filter('[data-testid="line-gap"]'), 'The gap between ordered and confirmed shows.');
        self::assertDoesNotMatchRegularExpression('/\d{4}-\d{2}-\d{2}/', $crawler->filter('[data-testid="supplier-order-ack-summary"]')->text(), 'The date of the acknowledgement is written like the other dates of the screen.');
        self::assertCount(
            ProductSaleElementsTableMap::getTableMap()->hasColumn('purchase_price') ? 1 : 0,
            $crawler->filter('[data-testid="receive-update-price"]'),
            'The purchase price box shows only where the shop stores a purchase price.',
        );

        // Receive two lines out of three: their stock goes up, the order is partially received.
        $scannedLine = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOneByProductSaleElementsId($scanned->getId());
        $this->client->request('POST', $url.'/receive', ['_token' => $token, 'update_purchase_price' => '0', 'received' => [(string) $packLine?->getId() => '4', (string) $scannedLine?->getId() => '1'], 'received_seen' => [(string) $packLine?->getId() => '0', (string) $scannedLine?->getId() => '0']]);
        $order = $this->reload($order);
        self::assertSame('partially_received', $order->getState());
        self::assertSame(14.0, $this->stockOf($pack));
        self::assertSame(4.0, $this->stockOf($scanned));
        $crawler = $this->client->request('GET', $url);
        self::assertCount(1, $crawler->filter('[data-testid="supplier-order-receptions"] tbody tr'));

        // Cancelling the reception puts the order back to sent and the stock back.
        $this->client->request('POST', $url.'/cancel-reception', ['_token' => $token, 'reception_id' => (string) SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($order->getId())->orderById('desc')->findOne()?->getId()]);
        self::assertSame('sent', $this->reload($order)->getState());
        self::assertSame(10.0, $this->stockOf($pack));
        $crawler = $this->client->request('GET', $url);
        self::assertSame('1', $crawler->filter('[data-testid="supplier-order-receptions"] tbody tr')->attr('data-cancelled'));

        // Everything received in one go.
        $this->client->request('POST', $url.'/receive-all', ['_token' => $token, 'update_purchase_price' => '0']);
        self::assertSame('received', $this->reload($order)->getState());
        self::assertSame(2, SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($order->getId())->count());
    }

    public function testTheReceptionStartsEmptyAndRefusesToReceiveNothing(): void
    {
        $supplier = $this->supplier('Blank');
        [$article] = $this->article($supplier, 'BLANK-A', price: '1', stock: 0);
        $order = $this->sentOrder($supplier, [$article]);
        $url = self::LIST_URL.'/'.$order->getId();
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne();

        $crawler = $this->client->request('GET', $url);
        self::assertSame('', $crawler->filter('[data-testid="receive-quantity"]')->attr('value'), 'Nothing is pre-filled: what arrived is typed, or taken whole by the other button.');

        $this->client->request('POST', $url.'/receive', ['_token' => $this->sessionToken(), 'update_purchase_price' => '0', 'received' => [(string) $line?->getId() => ''], 'received_seen' => [(string) $line?->getId() => '0']]);
        self::assertSame('sent', $this->reload($order)->getState());
        self::assertSame(0, SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($order->getId())->count());
        self::assertStringContainsString('Nothing to receive', (string) $this->client->getCrawler()->text());
    }

    public function testARefusedReceptionKeepsTheBoxOfTheAverageCostUnticked(): void
    {
        $supplier = $this->supplier('Box');
        [$article] = $this->article($supplier, 'BOX-A', price: '9', stock: 10);
        $order = $this->sentOrder($supplier, [$article]);
        $line = (string) SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne()?->getId();

        $form = $this->client->request('GET', self::LIST_URL.'/'.$order->getId())->filter('[data-testid="supplier-order-receive"]')->form();
        self::assertSame('1', $form['update_purchase_price']->getValue(), 'The box starts ticked.');
        $form['update_purchase_price']->untick();
        $form['received['.$line.']'] = '1.5';
        $again = $this->client->submit($form)->filter('[data-testid="supplier-order-receive"]')->form();

        self::assertResponseStatusCodeSame(422);
        self::assertSame('1.5', $again['received['.$line.']']->getValue());
        self::assertFalse($again['update_purchase_price']->hasValue(), 'What was unticked stays unticked.');
    }

    public function testAnArticleAddedAfterARefusalIsReadOnTheSheetNotAtTheAddressOfTheRefusedForm(): void
    {
        $supplier = $this->supplier('Refused');
        [$article] = $this->article($supplier, 'REFUSED-A', price: '1');
        $order = $this->draft($supplier, []);
        $url = self::LIST_URL.'/'.$order->getId();
        $token = $this->sessionToken();

        $page = $this->client->request('POST', $url.'/settings', ['_token' => $token, 'expected_on' => 'not a day']);
        self::assertResponseStatusCodeSame(422);
        $sheet = (string) $page->filter('[data-controller="bo-supplier-order"]')->attr('data-bo-supplier-order-sheet-url-value');
        self::assertSame($url, $sheet);

        $this->client->request('POST', $url.'/lines', ['_token' => $token, 'product_sale_elements_id' => $article->getId(), 'quantity' => '2']);
        $region = $this->client->request('GET', $sheet)->filter('[data-bo-supplier-order-target="region"]');
        self::assertStringContainsString('REFUSED-A', $region->text());

        $script = (string) file_get_contents(__DIR__.'/../../assets/controllers/bo-supplier-order_controller.js');
        self::assertStringContainsString('fetch(this.sheetUrlValue', $script);
        self::assertStringNotContainsString('window.location.href', $script);
        self::assertStringNotContainsString('window.location.reload', $script);
    }

    public function testAPartiallyReceivedOrderIsClosedAndTheRestIsGivenUp(): void
    {
        $supplier = $this->supplier('Closing');
        [$first] = $this->article($supplier, 'CLOSING-A', price: '1');
        [$second] = $this->article($supplier, 'CLOSING-B', price: '1');
        $order = $this->sentOrder($supplier, [$first, $second]);
        $token = $this->sessionToken();
        $url = self::LIST_URL.'/'.$order->getId();
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOneByProductSaleElementsId($first->getId());

        $this->client->request('POST', $url.'/receive', ['_token' => $token, 'update_purchase_price' => '0', 'received' => [(string) $line?->getId() => '1'], 'received_seen' => [(string) $line?->getId() => '0']]);
        self::assertSame('partially_received', $this->reload($order)->getState());

        $this->client->request('POST', $url.'/close', ['_token' => $token]);
        self::assertSame('closed', $this->reload($order)->getState());
    }

    public function testASurplusIsAcceptedWithAWarning(): void
    {
        $supplier = $this->supplier('Surplus');
        [$article] = $this->article($supplier, 'SURPLUS-A', price: '1', stock: 0);
        $order = $this->sentOrder($supplier, [$article]);
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne();

        $this->client->request('POST', self::LIST_URL.'/'.$order->getId().'/receive', ['_token' => $this->sessionToken(), 'update_purchase_price' => '0', 'received' => [(string) $line?->getId() => '5'], 'received_seen' => [(string) $line?->getId() => '0']]);

        self::assertSame(5.0, $this->stockOf($article), 'The surplus is in stock.');
        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$order->getId());
        self::assertStringContainsString('SURPLUS-A', $crawler->filter('[data-testid="bo-flash-warning"]')->text());
    }

    public function testAReceptionFormSentTwiceBringsTheGoodsInOnce(): void
    {
        $supplier = $this->supplier('Twice');
        [$article] = $this->article($supplier, 'TWICE-A', price: '1', stock: 0);
        $order = $this->sentOrder($supplier, [$article]);
        $url = self::LIST_URL.'/'.$order->getId();

        $form = $this->client->request('GET', $url)->filter('[data-testid="supplier-order-receive"]')->form();
        self::assertSame('0', $form->get('received_seen['.SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne()?->getId().']')->getValue(), 'the form carries what it showed received');
        $form->setValues(['received' => [(string) SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne()?->getId() => '2']]);

        $this->client->submit($form);
        $this->client->submit($form);

        self::assertSame(2.0, $this->stockOf($article), 'the goods are in once');
        self::assertSame(1, SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($order->getId())->count());
        $crawler = $this->client->request('GET', $url);
        self::assertStringContainsString('received meanwhile', $crawler->filter('[data-testid="bo-flash-danger"]')->text());
    }

    public function testTheSupplierAndProductSheetsLeadToTheirOrders(): void
    {
        $supplier = $this->supplier('Sheets');
        [$first, $product] = $this->article($supplier, 'SHEETS-A', price: '1');
        $sent = $this->sentOrder($supplier, [$first], 4.0);
        $draft = $this->draft($supplier, [$first], 2.0);
        $received = $this->sentOrder($supplier, [$first], 1.0);
        $this->client->request('POST', self::LIST_URL.'/'.$received->getId().'/receive-all', ['_token' => $this->sessionToken(), 'update_purchase_price' => '0']);
        self::assertSame('received', $this->reload($received)->getState());

        $crawler = $this->client->request('GET', '/admin/suppliers/'.$supplier->getId());
        $link = $crawler->filter('[data-testid="supplier-orders-link"]');
        self::assertSame(self::LIST_URL.'?supplier_id='.$supplier->getId(), $link->attr('href'));
        self::assertStringContainsString('(3)', $link->text());

        $tab = $this->client->request('GET', '/admin/products/'.$product->getId().'/suppliers');
        self::assertResponseIsSuccessful();
        $rows = $tab->filter('[data-testid="product-supplier-orders"] tbody tr');
        self::assertCount(2, $rows, 'the open orders, the draft included, not the received one');
        self::assertSame(self::LIST_URL.'/'.$sent->getId(), $rows->eq(0)->filter('a')->attr('href'), 'the dated one first');
        self::assertSame('4', trim($rows->eq(0)->filter('td')->eq(3)->text()));
        self::assertNotSame('-', trim($rows->eq(0)->filter('td')->eq(4)->text()));
        self::assertSame(self::LIST_URL.'/'.$draft->getId(), $rows->eq(1)->filter('a')->attr('href'));
        self::assertCount(1, $rows->eq(1)->filter('.badge'), 'the draft says so');

        // Without the right on the supplier orders, neither shows.
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => [AccessManager::VIEW]]));
        self::assertCount(0, $this->client->request('GET', '/admin/suppliers/'.$supplier->getId())->filter('[data-testid="supplier-orders-link"]'));
        self::assertCount(0, $this->client->request('GET', '/admin/products/'.$product->getId().'/suppliers')->filter('[data-testid="product-supplier-orders"]'));
    }

    public function testTheProductSheetShowsTheOrderedQuantityAndTheDraftOfEachCombination(): void
    {
        $supplier = $this->supplier('Ordered sheet');
        [$article, $product] = $this->article($supplier, 'ORDERED-A', price: '1');
        $this->sentOrder($supplier, [$article], 10.0);
        $this->draft($supplier, [$article], 4.0);
        $url = '/admin/products/'.$product->getId().'/suppliers';

        // A product whose only order is sent: the quantity shows, the draft badge does not.
        [$sentOnlyArticle, $sentOnlyProduct] = $this->article($supplier, 'ORDERED-B', price: '1');
        $this->sentOrder($supplier, [$sentOnlyArticle], 7.0);
        $sentOnlyTab = $this->client->request('GET', '/admin/products/'.$sentOnlyProduct->getId().'/suppliers');
        $sentOnlyBlock = $sentOnlyTab->filter(\sprintf('[data-testid="product-suppliers-combination-%d"] [data-testid="product-combination-ordered"]', $sentOnlyArticle->getId()));
        self::assertCount(1, $sentOnlyBlock);
        self::assertSame('7', preg_replace('/\D.*$/s', '', trim($sentOnlyBlock->text())));
        self::assertCount(0, $sentOnlyTab->filter('[data-testid="product-combination-in-draft"]'));

        // A product with no order and no draft: neither the ordered quantity nor the draft badge.
        [$idleArticle, $idleProduct] = $this->article($supplier, 'ORDERED-C', price: '1');
        $idleTab = $this->client->request('GET', '/admin/products/'.$idleProduct->getId().'/suppliers');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $idleTab->filter(\sprintf('[data-testid="product-suppliers-combination-%d"]', $idleArticle->getId())));
        self::assertCount(0, $idleTab->filter('[data-testid="product-combination-ordered"]'));
        self::assertCount(0, $idleTab->filter('[data-testid="product-combination-in-draft"]'));

        foreach (['en_US' => '4 in draft', 'fr_FR' => '4 en brouillon'] as $locale => $badge) {
            $tab = $this->client->request('GET', $url.'?lang='.$locale);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $locale);
            $ordered = $tab->filter(\sprintf('[data-testid="product-suppliers-combination-%d"] [data-testid="product-combination-ordered"]', $article->getId()));
            self::assertCount(1, $ordered, $locale.': one block for the combination');
            self::assertSame('10', preg_replace('/\D.*$/s', '', trim($ordered->text())), $locale.': ordered without the draft');
            self::assertStringContainsString($badge, $tab->filter('[data-testid="product-combination-in-draft"]')->text(), $locale);
            if ($locale === 'fr_FR') {
                self::assertStringContainsString('Commandé', (string) $tab->html(), $locale.': the header is translated');
                self::assertStringNotContainsString('>Ordered<', (string) $tab->html(), $locale.': no raw key');
                self::assertStringNotContainsString('in draft', (string) $tab->html(), $locale.': the draft label is translated');
            }
            self::assertStringNotContainsString('%quantity%', (string) $tab->html(), $locale.': no raw key');

            // The existing block is intact.
            $rows = $tab->filter('[data-testid="product-supplier-orders"] tbody tr');
            self::assertCount(2, $rows, $locale);
            self::assertSame('10', trim($rows->eq(0)->filter('td')->eq(3)->text()), $locale.': the sent order, still expected');
            self::assertSame('4', trim($rows->eq(1)->filter('td')->eq(3)->text()), $locale.': the draft');
            self::assertCount(1, $rows->eq(1)->filter('.badge'), $locale);
        }

        // Without the right on the supplier orders, nothing new shows.
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => [AccessManager::VIEW]]));
        $tab = $this->client->request('GET', $url);
        self::assertCount(0, $tab->filter('[data-testid="product-combination-ordered"]'));
        self::assertCount(0, $tab->filter('[data-testid="product-combination-in-draft"]'));
    }

    public function testTheProductSheetKeepsTheDecimalsOfTheOrderedAndDraftQuantities(): void
    {
        $supplier = $this->supplier('Decimal sheet');
        [$article, $product] = $this->article($supplier, 'DECIMAL-A', price: '1');
        $article->setQuantityDecimals(1)->save($this->getPropelConnection());
        $this->sentOrder($supplier, [$article], 2.5);
        $this->draft($supplier, [$article], 1.5);
        $article->setQuantityDecimals(0)->save($this->getPropelConnection());

        foreach (['en_US' => '2.5 1.5 in draft', 'fr_FR' => '2,5 1,5 en brouillon'] as $locale => $expected) {
            $tab = $this->client->request('GET', '/admin/products/'.$product->getId().'/suppliers?lang='.$locale);
            $block = $tab->filter(\sprintf('[data-testid="product-suppliers-combination-%d"] [data-testid="product-combination-ordered"]', $article->getId()));

            self::assertSame($expected, trim($block->text()), $locale);
        }
    }

    public function testTheBoxAndTheValuePostedToWriteThePurchasePriceNeedTheRightOnPurchasePrices(): void
    {
        $supplier = $this->supplier('Priced');
        [$first, $second] = [$this->article($supplier, 'PRICED-A', price: '1')[0], $this->article($supplier, 'PRICED-B', price: '1')[0]];
        $buyer = [AdminResources::SUPPLIER_ORDER => self::ALL];

        // Without the right: no box, and the posted value is ignored, the reception passes.
        $this->injector->setAdmin($this->restrictedAdmin($buyer));
        $order = $this->sentOrder($supplier, [$first]);
        $url = self::LIST_URL.'/'.$order->getId();
        $crawler = $this->client->request('GET', $url);
        self::assertCount(0, $crawler->filter('[data-testid="receive-update-price"]'), 'the box is for who may write purchase prices');
        self::assertCount(0, $crawler->filter('[data-testid="receive-update-price-help"]'), 'its help goes with it');
        $this->client->request('POST', $url.'/receive-all', ['_token' => $this->sessionToken(), 'update_purchase_price' => '1']);
        self::assertSame('received', $this->reload($order)->getState());
        self::assertNull($this->purchasePriceOf($first), 'the posted value is ignored');

        // With the right: the box shows, and the posted value is followed.
        $this->injector->setAdmin($this->restrictedAdmin($buyer + [AdminResources::PURCHASE_PRICE => [AccessManager::VIEW, AccessManager::UPDATE]]));
        $other = $this->sentOrder($supplier, [$second]);
        $otherUrl = self::LIST_URL.'/'.$other->getId();
        $crawler = $this->client->request('GET', $otherUrl);
        self::assertCount(1, $crawler->filter('[data-testid="receive-update-price"]'));
        self::assertSame('Recalculate the average cost', trim($crawler->filter('label[for="supplier-order-update-price"]')->text()));
        self::assertStringContainsString('average of its stock and of what arrives', $crawler->filter('[data-testid="receive-update-price-help"]')->text());
        self::assertSame('supplier-order-update-price-help', $crawler->filter('[data-testid="receive-update-price"]')->attr('aria-describedby'), 'the help is read with the box');
        $this->client->request('POST', $otherUrl.'/receive-all', ['_token' => $this->sessionToken(), 'update_purchase_price' => '1']);
        self::assertSame('received', $this->reload($other)->getState());
        self::assertSame('1.000000', $this->purchasePriceOf($second), 'the price of the line is the purchase price now');
    }

    private function purchasePriceOf(ProductSaleElements $saleElements): ?string
    {
        ProductSaleElementsTableMap::clearInstancePool();

        return ProductSaleElementsQuery::create()->findPk($saleElements->getId())?->getPurchasePrice();
    }

    public function testTheListFiltersBySupplierStateAndLateAndSumsTheTotalsInSql(): void
    {
        $martin = $this->supplier('Filter Martin');
        $other = $this->supplier('Filter Other');
        [$article] = $this->article($martin, 'FILTER-A', price: '2');
        [$otherArticle] = $this->article($other, 'FILTER-B', price: '2');
        $late = $this->sentOrder($martin, [$article], 3.0);
        $draft = $this->draft($other, [$otherArticle]);
        // A line still expected after its date.
        SupplierOrderLineQuery::create()->filterBySupplierOrderId($late->getId())->update(['ExpectedOn' => new \DateTimeImmutable('-3 days')], $this->getPropelConnection());

        $crawler = $this->client->request('GET', self::LIST_URL.'?supplier_id='.$martin->getId());
        self::assertStringContainsString($late->getRef(), $crawler->filter('table')->text());
        self::assertStringNotContainsString($draft->getRef(), $crawler->filter('table')->text());
        self::assertStringContainsString('6', $crawler->filter('table tbody')->text(), '3 x 2 summed in SQL.');

        $crawler = $this->client->request('GET', self::LIST_URL.'?state=draft&supplier_id='.$other->getId());
        self::assertStringContainsString($draft->getRef(), $crawler->filter('table')->text());

        $crawler = $this->client->request('GET', self::LIST_URL.'?late=1');
        self::assertStringContainsString($late->getRef(), $crawler->filter('table')->text());
        self::assertStringNotContainsString($draft->getRef(), $crawler->filter('table')->text());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$late->getId());
        self::assertCount(1, $crawler->filter('[data-testid="supplier-order-late"]'));
    }

    public function testTheSearchIsByPrefixAndStopsAtTwentyResults(): void
    {
        $supplier = $this->supplier('Search');
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency(), ['ref' => 'PFX-ROOT-'.uniqid('', false)]);
        for ($i = 0; $i < 22; ++$i) {
            $this->factory->productSaleElement($product, ['ref' => 'PFXSEARCH-'.$i]);
        }
        $order = $this->draft($supplier, []);

        $this->client->request('GET', self::LIST_URL.'/'.$order->getId().'/search?q=PFXSEARCH-');
        self::assertCount(20, json_decode((string) $this->client->getResponse()->getContent(), true)['results']);

        $this->client->request('GET', self::LIST_URL.'/'.$order->getId().'/search?q=SEARCH-1');
        self::assertCount(0, json_decode((string) $this->client->getResponse()->getContent(), true)['results'], 'The middle of a reference does not match.');
    }

    public function testABundleIsNeitherFoundNorAddedToAnOrder(): void
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency());
        $bundle = $this->factory->productSaleElement($product, ['ref' => 'BUNDLESEARCH-1']);
        $product->setIsBundle(1)->save($this->getPropelConnection());
        $order = $this->draft($this->supplier('Bundle'), []);
        $url = self::LIST_URL.'/'.$order->getId();

        $this->client->request('GET', $url.'/search?q=BUNDLESEARCH-');
        self::assertSame([], json_decode((string) $this->client->getResponse()->getContent(), true)['results']);

        $this->client->request('POST', $url.'/lines', ['_token' => $this->sessionToken(), 'product_sale_elements_id' => $bundle->getId(), 'quantity' => '5'], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('A bundle is not ordered from a supplier: order its components.', json_decode((string) $this->client->getResponse()->getContent(), true)['error']);
    }

    public function testASendWithoutAnAddressIsRefusedAndTheDraftIsIntact(): void
    {
        $supplier = $this->supplier('No address');
        [$article] = $this->article($supplier, 'NOADDR-A', price: '1');
        $order = $this->draft($supplier, [$article]);

        $this->client->request('POST', self::LIST_URL.'/'.$order->getId().'/send', ['_token' => $this->sessionToken(), 'message' => 'Hello']);

        self::assertSame('draft', $this->reload($order)->getState());
        self::assertNull($this->reload($order)->getSentAt());
    }

    public function testAReceivedOrderShowsTheUnitPriceWithTheDecimalsItWasAgreedAt(): void
    {
        $supplier = $this->supplier('Decimals');
        [$precise] = $this->article($supplier, 'DECIMALS-PRECISE', price: '80.125');
        [$plain] = $this->article($supplier, 'DECIMALS-PLAIN', price: '2.5');
        $order = $this->sentOrder($supplier, [$precise, $plain], 2.0);
        $this->client->request('POST', self::LIST_URL.'/'.$order->getId().'/receive-all', ['_token' => $this->sessionToken(), 'update_purchase_price' => '0']);

        $prices = $this->client->request('GET', self::LIST_URL.'/'.$order->getId())->filter('[data-so-fixed-price]')->each(static fn ($price): string => (string) preg_replace('/[^\d.,]/u', '', $price->text()));

        self::assertSame(['80.125', '2.50'], str_replace(',', '.', $prices));
    }

    public function testThePurchaseOrderIsServedInPdf(): void
    {
        $supplier = $this->supplier('Pdf');
        [$article] = $this->article($supplier, 'PDF-A', price: '1');
        $order = $this->draft($supplier, [$article]);

        $this->client->request('GET', self::LIST_URL.'/'.$order->getId().'/pdf');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
    }

    public function testThePurchaseOrderIsRefusedWithoutTheRightOnPurchasePrices(): void
    {
        $supplier = $this->supplier('Blind pdf');
        [$article] = $this->article($supplier, 'BLIND-PDF', price: '1');
        $order = $this->draft($supplier, [$article]);
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER_ORDER => self::ALL]));

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$order->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="supplier-order-pdf"]'), 'No link to a document full of purchase prices.');

        $this->client->request('GET', self::LIST_URL.'/'.$order->getId().'/pdf');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testTheDayOfAReceptionIsWrittenTheWayOfTheLanguage(): void
    {
        $supplier = $this->supplier('Dated');
        [$article] = $this->article($supplier, 'DATED-A', price: '1', stock: 0);
        $order = $this->sentOrder($supplier, [$article]);
        $this->client->request('POST', self::LIST_URL.'/'.$order->getId().'/receive-all', ['_token' => $this->sessionToken()]);

        $cell = $this->client->request('GET', self::LIST_URL.'/'.$order->getId().'?lang=fr_FR')
            ->filter('[data-testid="supplier-order-receptions"] tbody tr td')->first()->text();

        self::assertNotSame('', $cell);
        self::assertDoesNotMatchRegularExpression('/\d{4}-\d{2}-\d{2}/', $cell);
    }

    public function testWithoutTheSupplierOrderRightNothingIsShownOrWritten(): void
    {
        $supplier = $this->supplier('Rights');
        [$article] = $this->article($supplier, 'RIGHTS-A', price: '1');
        $order = $this->draft($supplier, [$article]);
        $token = $this->sessionToken();
        $before = SupplierOrderQuery::create()->count();
        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => self::ALL]));

        foreach (['', '/'.$order->getId(), '/'.$order->getId().'/search?q=R', '/'.$order->getId().'/pdf'] as $path) {
            $this->client->request('GET', self::LIST_URL.$path);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), 'GET '.$path);
        }

        $this->client->request('POST', self::LIST_URL.'/create', ['_token' => $token, 'supplier_id' => $supplier->getId()]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', self::LIST_URL.'/'.$order->getId().'/mark-sent', ['_token' => $token]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', self::LIST_URL.'/'.$order->getId().'/cancel', ['_token' => $token]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        self::assertSame($before, SupplierOrderQuery::create()->count());
        self::assertSame('draft', $this->reload($order)->getState());

        $crawler = $this->client->request('GET', '/admin/suppliers');
        self::assertCount(0, $crawler->filter('[data-testid="bo-nav-purchasing-supplier-orders"]'), 'No menu entry without the right.');
    }

    public function testAWriteWithoutTheTokenChangesNothing(): void
    {
        $supplier = $this->supplier('Token');
        [$article] = $this->article($supplier, 'TOKEN-A', price: '1');
        $order = $this->sentOrder($supplier, [$article]);
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne();
        $before = SupplierOrderQuery::create()->count();
        $url = self::LIST_URL.'/'.$order->getId();

        $this->client->request('POST', self::LIST_URL.'/create', ['supplier_id' => $supplier->getId()]);
        $this->client->request('POST', $url.'/lines', ['product_sale_elements_id' => $article->getId(), 'quantity' => '9']);
        $this->client->request('POST', $url.'/lines/'.$line?->getId(), ['quantity' => '9']);
        $this->client->request('POST', $url.'/receive', ['received' => [(string) $line?->getId() => '1']]);
        $this->client->request('POST', $url.'/receive-all');
        $this->client->request('POST', $url.'/close');
        $this->client->request('POST', $url.'/cancel');

        self::assertSame($before, SupplierOrderQuery::create()->count());
        SupplierOrderLineTableMap::clearInstancePool();
        self::assertSame(3.0, (float) SupplierOrderLineQuery::create()->findPk($line?->getId())?->getQuantity());
        self::assertSame(0.0, (float) SupplierOrderLineQuery::create()->findPk($line?->getId())?->getReceivedQuantity());
        self::assertSame('sent', $this->reload($order)->getState());
    }

    public function testWithoutTheRightOnPurchasePricesTheListAndTheSheetShowNeitherPriceNorTotalNorTradeTerms(): void
    {
        $supplier = $this->suppliers->create(new SupplierData(name: 'Blind '.uniqid('', false), currencyId: (int) Currency::getDefaultCurrency()->getId(), minimumOrderAmount: '500.5', freeShippingAmount: '900.9'));
        [$dear] = $this->article($supplier, 'BLIND-A', price: '7.77');
        [$cheap] = $this->article($supplier, 'BLIND-B', price: '1.11');
        $big = $this->draft($supplier, [$dear], 4.0);
        $small = $this->draft($supplier, [$cheap], 1.0);
        $buyer = [AdminResources::SUPPLIER_ORDER => self::ALL];

        // With the right on the prices: the total is there and sorts the list.
        $crawler = $this->client->request('GET', self::LIST_URL.'?order=total&direction=desc');
        self::assertStringContainsString('31.08', $crawler->filter('table tbody')->text());
        self::assertSame($big->getRef(), trim($crawler->filter('table tbody tr[data-row-id]')->eq(0)->filter('td:not(.bo-datatable__details-col)')->eq(0)->text()), 'sorted by total, the dearest first');

        $this->injector->setAdmin($this->restrictedAdmin($buyer));

        $crawler = $this->client->request('GET', self::LIST_URL.'?order=total&direction=desc');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('Total excl. tax', $crawler->filter('table thead')->text(), 'no total column');
        self::assertStringNotContainsString('31.08', (string) $this->client->getResponse()->getContent());
        self::assertSame($small->getRef(), trim($crawler->filter('table tbody tr[data-row-id]')->eq(0)->filter('td:not(.bo-datatable__details-col)')->eq(0)->text()), 'the sort by total is not available: the list keeps its default order, the latest first');

        $url = self::LIST_URL.'/'.$big->getId();
        $crawler = $this->client->request('GET', $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $html = (string) $this->client->getResponse()->getContent();
        foreach (['7.77', '31.08', '500.5', '900.9'] as $figure) {
            self::assertStringNotContainsString($figure, $html, $figure.' is a purchase figure');
        }
        self::assertCount(0, $crawler->filter('[data-testid="line-price"], [data-testid="line-total"], [data-testid="supplier-order-total"], [data-so-price]'));
        self::assertStringNotContainsString('Unit price excl. tax', $crawler->filter('[data-testid="supplier-order-lines"] thead')->text());

        $this->client->request('GET', $url.'/search?q=BLIND-A');
        $found = json_decode((string) $this->client->getResponse()->getContent(), true)['results'];
        self::assertNotEmpty($found);
        self::assertArrayNotHasKey('price', $found[0], 'the search does not give the price of the supplier');

        $this->injector->setAdmin($this->factory->admin());
        $this->client->request('GET', $url.'/search?q=BLIND-A');
        $found = json_decode((string) $this->client->getResponse()->getContent(), true)['results'];
        self::assertArrayHasKey('price', $found[0]);
    }

    public function testAPriceIsOnlyWrittenOnALineByWhoMayUpdateThePurchasePrices(): void
    {
        $supplier = $this->supplier('Writer');
        [$article] = $this->article($supplier, 'WRITER-A', price: '7.77');
        $order = $this->draft($supplier, [$article], 4.0);
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne();
        $url = self::LIST_URL.'/'.$order->getId().'/lines/'.$line?->getId();
        $buyer = [AdminResources::SUPPLIER_ORDER => self::ALL];

        // No right on the prices: the price posted is ignored, the line keeps its own.
        $this->injector->setAdmin($this->restrictedAdmin($buyer));
        $this->client->request('POST', $url, ['_token' => $this->sessionToken(), 'quantity' => '4', 'unit_price' => '0.01'], [], ['HTTP_ACCEPT' => 'application/json']);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue($answer['ok']);
        self::assertArrayNotHasKey('unit_price', $answer, 'the answer does not give the price back');
        self::assertSame('7.77', $this->priceOfLine($line));

        // The field is not even posted by the sheet: the quantity alone does not clear the price.
        $this->client->request('POST', $url, ['_token' => $this->sessionToken(), 'quantity' => '5']);
        self::assertSame('7.77', $this->priceOfLine($line));

        // The right to see them is not the right to change them.
        $this->injector->setAdmin($this->restrictedAdmin($buyer + [AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]));
        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$order->getId());
        self::assertCount(0, $crawler->filter('[data-testid="line-price"]'), 'the price is shown, not editable');
        self::assertStringContainsString('7.77', $crawler->filter('[data-testid="supplier-order-lines"]')->text());
        $this->client->request('POST', $url, ['_token' => $this->sessionToken(), 'quantity' => '4', 'unit_price' => '0.01']);
        self::assertSame('7.77', $this->priceOfLine($line));

        // With the right to change them, the price posted is the price of the line.
        $this->injector->setAdmin($this->restrictedAdmin($buyer + [AdminResources::PURCHASE_PRICE => [AccessManager::VIEW, AccessManager::UPDATE]]));
        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$order->getId());
        self::assertCount(1, $crawler->filter('[data-testid="line-price"]'));
        $this->client->request('POST', $url, ['_token' => $this->sessionToken(), 'quantity' => '4', 'unit_price' => '3,5']);
        self::assertSame('3.5', $this->priceOfLine($line));
    }

    private function priceOfLine(?\Thelia\Model\SupplierOrderLine $line): ?string
    {
        SupplierOrderLineTableMap::clearInstancePool();
        $price = SupplierOrderLineQuery::create()->findPk($line?->getId())?->getUnitPrice();

        return null === $price ? null : rtrim(rtrim((string) $price, '0'), '.');
    }

    public function testOnlyTheLastReceptionShownCanBeCancelledAndOnlyOnce(): void
    {
        $supplier = $this->supplier('Cancelling');
        [$article] = $this->article($supplier, 'CANCELLING-A', price: '1', stock: 0);
        $order = $this->sentOrder($supplier, [$article], 4.0);
        $url = self::LIST_URL.'/'.$order->getId();
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne();
        $token = $this->sessionToken();

        $this->client->request('POST', $url.'/receive', ['_token' => $token, 'update_purchase_price' => '0', 'received' => [(string) $line?->getId() => '1'], 'received_seen' => [(string) $line?->getId() => '0']]);
        $this->client->request('POST', $url.'/receive', ['_token' => $token, 'update_purchase_price' => '0', 'received' => [(string) $line?->getId() => '1'], 'received_seen' => [(string) $line?->getId() => '1']]);
        $receptions = SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($order->getId())->orderById()->find();
        self::assertCount(2, $receptions);
        [$first, $second] = [$receptions[0], $receptions[1]];

        // The form names the reception it asks to cancel, and cannot be sent twice.
        $crawler = $this->client->request('GET', $url);
        $form = $crawler->filter('[data-testid="cancel-reception-modal"] form');
        self::assertSame((string) $second->getId(), $form->filter('input[name="reception_id"]')->attr('value'));
        self::assertStringContainsString('bo-submit-once', (string) $form->attr('data-controller'));

        // Twice the same form: one reception is cancelled, not two.
        $this->client->request('POST', $url.'/cancel-reception', ['_token' => $token, 'reception_id' => (string) $second->getId()]);
        $this->client->request('POST', $url.'/cancel-reception', ['_token' => $token, 'reception_id' => (string) $second->getId()]);
        self::assertSame(1, SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($order->getId())->filterByCancelledAt(null, Criteria::ISNULL)->count(), 'the first reception stands');
        self::assertStringContainsString('no longer the last', $this->client->followRedirect()->filter('[data-testid="bo-flash-danger"]')->text(), 'a refusal is shown, not a server error');
        self::assertSame(1.0, $this->stockOf($article));

        // Without any id nothing is cancelled either.
        $this->client->request('POST', $url.'/cancel-reception', ['_token' => $token]);
        self::assertSame(1, SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($order->getId())->filterByCancelledAt(null, Criteria::ISNULL)->count());
        self::assertSame(1.0, $this->stockOf($article));

        // The one standing now is the first: its id cancels it.
        $this->client->request('POST', $url.'/cancel-reception', ['_token' => $token, 'reception_id' => (string) $first->getId()]);
        self::assertSame(0, SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($order->getId())->filterByCancelledAt(null, Criteria::ISNULL)->count());
    }

    public function testADateOrANumberThatIsNotOneIsRefusedAndNothingIsWritten(): void
    {
        $supplier = $this->supplier('Invalid input');
        [$article] = $this->article($supplier, 'INVALID-A', price: '1');
        $order = $this->sentOrder($supplier, [$article]);
        $url = self::LIST_URL.'/'.$order->getId();
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne();
        $token = $this->sessionToken();
        $expected = $this->reload($order)->getExpectedOn('Y-m-d');

        $this->client->request('POST', $url.'/settings', ['_token' => $token, 'expected_on' => '2026-02-31', 'updates_restock_date' => '0']);
        $page = $this->client->getCrawler();
        self::assertStringContainsString('not a valid date', $page->filter('[data-testid="bo-flash-danger"]')->text());
        self::assertCount(0, $page->filter('[data-testid="bo-flash-success"]'), 'no success is announced');
        self::assertSame($expected, $this->reload($order)->getExpectedOn('Y-m-d'));
        self::assertSame(1, (int) $this->reload($order)->getUpdatesRestockDate(), 'nothing of the form is written');

        $this->client->request('POST', $url.'/confirm', ['_token' => $token, 'acknowledgement_ref' => 'AR-9', 'lines' => [(string) $line?->getId() => ['quantity' => 'abc', 'date' => '']]]);
        self::assertStringContainsString('not a valid number', $this->client->getCrawler()->filter('[data-testid="bo-flash-danger"]')->text());
        self::assertSame('', (string) $this->reload($order)->getAcknowledgementRef(), 'the confirmation is not noted');

        $this->client->request('POST', $url.'/receive', ['_token' => $token, 'update_purchase_price' => '0', 'received' => [(string) $line?->getId() => '1x'], 'received_seen' => [(string) $line?->getId() => '0']]);
        self::assertStringContainsString('not a valid number', $this->client->getCrawler()->filter('[data-testid="bo-flash-danger"]')->text());
        self::assertSame(0, SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($order->getId())->count());

        $this->client->request('POST', $url.'/settings', ['_token' => $token, 'expected_on' => '2027-03-04', 'updates_restock_date' => '0']);
        $this->client->followRedirect();
        self::assertSame('2027-03-04', $this->reload($order)->getExpectedOn('Y-m-d'), 'a valid date is still written');

        $this->client->request('POST', $url.'/settings', ['_token' => $token, 'expected_on' => '', 'updates_restock_date' => '0']);
        $page = $this->client->getCrawler();
        self::assertCount(0, $page->filter('[data-testid="bo-flash-success"]'), 'an emptied date is not announced as saved');
        self::assertStringContainsString('cannot be removed', $page->filter('[data-testid="bo-flash-danger"]')->text());
        self::assertSame('2027-03-04', $this->reload($order)->getExpectedOn('Y-m-d'));
    }

    public function testTheSupplierFilterOfTheListIsOnlyOfferedToWhoMayReadTheSuppliers(): void
    {
        $this->supplier('Filter right');

        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER_ORDER => self::ALL]));
        $crawler = $this->client->request('GET', self::LIST_URL);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('#supplier-order-filter-supplier'), 'the filter would be dropped on the way: it is not offered');
        self::assertCount(1, $crawler->filter('#supplier-order-filter-state'));

        $this->injector->setAdmin($this->restrictedAdmin([AdminResources::SUPPLIER_ORDER => self::ALL, AdminResources::SUPPLIER => [AccessManager::VIEW]]));
        self::assertCount(1, $this->client->request('GET', self::LIST_URL)->filter('#supplier-order-filter-supplier'));
    }

    public function testTheSheetCarriesTheTextTheScriptSaysWhenARequestFails(): void
    {
        $supplier = $this->supplier('Failing');
        [$article] = $this->article($supplier, 'FAILING-A', price: '1');
        $order = $this->draft($supplier, [$article]);

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$order->getId().'?lang=en');
        self::assertSame('The request failed. Check your connection and try again.', $crawler->filter('[data-controller="bo-supplier-order"]')->attr('data-bo-supplier-order-error-value'));

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$order->getId().'?lang=fr');
        self::assertStringContainsString('La requête a échoué', (string) $crawler->filter('[data-controller="bo-supplier-order"]')->attr('data-bo-supplier-order-error-value'));
    }

    private function supplier(string $name): Supplier
    {
        return $this->suppliers->create(new SupplierData(name: $name.' '.uniqid('', false), currencyId: (int) Currency::getDefaultCurrency()->getId()));
    }

    /**
     * @return array{ProductSaleElements, Product}
     */
    private function article(Supplier $supplier, string $ref, ?float $packQuantity = null, ?string $price = null, ?string $ean = null, float $stock = 5): array
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency(), ['ref' => $ref.'-'.uniqid('', false)]);
        $saleElements = $this->factory->productSaleElement($product, ['ref' => $ref, 'quantity' => $stock, 'eanCode' => $ean]);
        $this->links->attach((int) $supplier->getId(), (int) $saleElements->getId(), new SupplierLinkData(supplierRef: 'S-'.$ref, price: $price, packQuantity: $packQuantity));

        return [$saleElements, $product];
    }

    /**
     * @param list<ProductSaleElements> $articles
     */
    private function draft(Supplier $supplier, array $articles, float $quantity = 3.0): SupplierOrder
    {
        $token = $this->sessionToken();
        $this->client->request('POST', self::LIST_URL.'/create', ['_token' => $token, 'supplier_id' => $supplier->getId()]);
        $order = SupplierOrderQuery::create()->filterBySupplierId($supplier->getId())->orderById('desc')->findOne();
        self::assertNotNull($order);

        foreach ($articles as $article) {
            $this->client->request('POST', self::LIST_URL.'/'.$order->getId().'/lines', ['_token' => $token, 'product_sale_elements_id' => $article->getId(), 'quantity' => (string) $quantity]);
        }

        return $order;
    }

    /**
     * @param list<ProductSaleElements> $articles
     */
    private function sentOrder(Supplier $supplier, array $articles, float $quantity = 3.0): SupplierOrder
    {
        $order = $this->draft($supplier, $articles, $quantity);
        $this->client->request('POST', self::LIST_URL.'/'.$order->getId().'/mark-sent', ['_token' => $this->sessionToken()]);
        self::assertSame('sent', $this->reload($order)->getState());

        return $order;
    }

    private function reload(SupplierOrder $order): SupplierOrder
    {
        SupplierOrderTableMap::clearInstancePool();

        return SupplierOrderQuery::create()->findPk($order->getId()) ?? throw new \LogicException('The order is gone.');
    }

    private function stockOf(ProductSaleElements $saleElements): float
    {
        ProductSaleElementsTableMap::clearInstancePool();

        return (float) ProductSaleElementsQuery::create()->findPk($saleElements->getId())?->getQuantity();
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
