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
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Order;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The supplier orders a customer order created when it was paid: the block of the order sheet,
 * shown only with the right to read the supplier orders, its warning once the customer order is
 * cancelled after a sending, and the way back from the supplier order.
 */
final class SaleTriggeredSupplierOrdersBackOfficeTest extends WebIntegrationTestCase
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

        if (!class_exists(SupplierOrderQuery::class)) {
            self::markTestSkipped('The core does not carry the supplier orders yet.');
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

    public function testTheOrderSheetListsItsSupplierOrdersAndAsksToTellTheSupplierOfACancellation(): void
    {
        $this->loginAs($this->factory->admin());
        $order = $this->factory->order();
        $draft = $this->supplierOrder($this->supplier('Draft'), $order, 'cancelled', null);
        $sent = $this->supplierOrder($this->supplier('Sent'), $order, 'sent', 'source_order_cancelled');

        $crawler = $this->client->request('GET', '/admin/order/update/'.$order->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $card = $crawler->filter('[data-testid="order-supplier-orders-card"]');
        self::assertCount(1, $card);
        self::assertStringContainsString((string) $draft->getRef(), $card->filter('[data-testid="order-supplier-order-row-'.$draft->getId().'"]')->text());
        self::assertSame('/admin/supplier-orders/'.$sent->getId(), $card->filter('[data-testid="order-supplier-order-row-'.$sent->getId().'"] a')->attr('href'));
        self::assertCount(1, $card->filter('[data-testid="order-supplier-orders-cancelled"]'));
        self::assertCount(1, $card->filter('[data-testid="order-supplier-order-alert-'.$sent->getId().'"]'));
        self::assertCount(0, $card->filter('[data-testid="order-supplier-order-alert-'.$draft->getId().'"]'));
    }

    public function testWithoutTheRightOnTheSupplierOrdersTheOrderSheetShowsNone(): void
    {
        $order = $this->factory->order();
        $this->supplierOrder($this->supplier('Hidden'), $order, 'draft', null);
        $this->loginAs($this->factory->restrictedAdmin([AdminResources::ORDER => self::ALL]));

        $crawler = $this->client->request('GET', '/admin/order/update/'.$order->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="order-supplier-orders-card"]'));
    }

    public function testTheSupplierOrderLeadsBackToItsCustomerOrderAndSaysItWasCancelled(): void
    {
        $this->loginAs($this->factory->admin());
        $order = $this->factory->order();
        $sent = $this->supplierOrder($this->supplier('Back'), $order, 'sent', 'source_order_cancelled');

        $crawler = $this->client->request('GET', '/admin/supplier-orders/'.$sent->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $link = $crawler->filter('[data-testid="supplier-order-source-order"]');
        self::assertSame('/admin/order/update/'.$order->getId(), $link->attr('href'));
        self::assertSame((string) $order->getRef(), trim($link->text()));
        self::assertStringContainsString('tell the supplier', $crawler->filter('[data-testid="supplier-order-alert"]')->text());
    }

    public function testALoweredCustomerOrderIsToldOnBothSheets(): void
    {
        $this->loginAs($this->factory->admin());
        $order = $this->factory->order();
        $sent = $this->supplierOrder($this->supplier('Lowered'), $order, 'sent', 'source_order_reduced');

        $card = $this->client->request('GET', '/admin/order/update/'.$order->getId())->filter('[data-testid="order-supplier-orders-card"]');

        self::assertCount(1, $card->filter('[data-testid="order-supplier-orders-reduced"]'));
        self::assertCount(1, $card->filter('[data-testid="order-supplier-order-alert-'.$sent->getId().'"]'));

        $sheet = $this->client->request('GET', '/admin/supplier-orders/'.$sent->getId());

        self::assertStringContainsString('was lowered after it was sent', $sheet->filter('[data-testid="supplier-order-alert"]')->text());
    }

    private function loginAs(\Thelia\Model\Admin $admin): void
    {
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    private function supplier(string $name): Supplier
    {
        $supplier = (new Supplier())->setName($name.' '.uniqid('', false))->setCurrencyId((int) Currency::getDefaultCurrency()->getId());
        $supplier->save($this->getPropelConnection());

        return $supplier;
    }

    private function supplierOrder(Supplier $supplier, Order $order, string $state, ?string $alert): SupplierOrder
    {
        $supplierOrder = (new SupplierOrder())
            ->setRef('PO-'.uniqid('', false))
            ->setSupplierId((int) $supplier->getId())
            ->setCurrencyId((int) $supplier->getCurrencyId())
            ->setOrderId((int) $order->getId())
            ->setState($state)
            ->setAlert($alert);
        $supplierOrder->save($this->getPropelConnection());

        return $supplierOrder;
    }
}
