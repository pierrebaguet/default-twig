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

use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierOrderWriteGate;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Order;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The supplier orders a customer order asked for when it was paid: the block of the order sheet,
 * shown only with the right to read the supplier orders, its warning once the customer order is
 * cancelled after a sending, and the way back from the supplier order (on a core that gathers
 * the sales in one draft per supplier: from each line, to the customer orders that asked for it).
 */
final class SaleTriggeredSupplierOrdersBackOfficeTest extends WebIntegrationTestCase
{
    private const ALL = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private const LINKS_CLASS = 'Thelia\\Model\\SupplierOrderLineOrder';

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
        if (class_exists(self::LINKS_CLASS)) {
            self::markTestSkipped('With the links to the lines the customer orders are named on each line: see the line tests.');
        }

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

    public function testALineAskedByThreeCustomerOrdersNamesThemWithALinkAndTheirQuantity(): void
    {
        $this->skipWithoutTheLinks();
        $this->loginAs($this->factory->admin());
        [$first, $second, $third] = [$this->factory->order(), $this->factory->order(), $this->factory->order()];
        $article = $this->article();
        $draft = $this->supplierOrderOf($this->supplier('Three'), [[$first, $article, 2.0], [$second, $article, 3.0], [$third, $article, 4.0]]);

        $crawler = $this->client->request('GET', '/admin/supplier-orders/'.$draft->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="supplier-order-source-order"]'), 'No customer order on the header: each line names its own.');
        $links = $crawler->filter('[data-testid="line-customer-order"]');
        self::assertCount(3, $links);
        self::assertSame(
            ['/admin/order/update/'.$first->getId(), '/admin/order/update/'.$second->getId(), '/admin/order/update/'.$third->getId()],
            $links->each(static fn ($link): string => (string) $link->attr('href')),
        );
        self::assertSame([(string) $first->getRef(), (string) $second->getRef(), (string) $third->getRef()], $links->each(static fn ($link): string => trim($link->text())));
        self::assertSame(['×2', '×3', '×4'], $crawler->filter('[data-testid="line-customer-order-quantity"]')->each(static fn ($quantity): string => trim($quantity->text())));
    }

    public function testWhoMayOnlyViewTheSupplierOrdersSeesThemWithoutPriceNorCustomerData(): void
    {
        $this->skipWithoutTheLinks();
        $order = $this->factory->order();
        $draft = $this->supplierOrderOf($this->supplier('ViewOnly'), [[$order, $this->article(), 2.0]]);
        $this->loginAs($this->factory->restrictedAdmin([SupplierOrderWriteGate::RESOURCE => [AccessManager::VIEW]]));

        $crawler = $this->client->request('GET', '/admin/supplier-orders/'.$draft->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('/admin/order/update/'.$order->getId(), $crawler->filter('[data-testid="line-customer-order"]')->attr('href'));
        self::assertCount(0, $crawler->filter('[data-testid="line-price"], [data-testid="line-total"]'), 'No purchase price without its right.');
        $email = (string) $order->getCustomer()->getEmail();
        self::assertNotSame('', $email);
        self::assertStringNotContainsString($email, (string) $crawler->html());
        self::assertStringNotContainsString((string) $order->getCustomer()->getLastname(), (string) $crawler->html());
    }

    public function testTheOrderSheetFindsTheDraftThroughTheLinesOfEveryCustomerOrderThatAskedForIt(): void
    {
        $this->skipWithoutTheLinks();
        $this->loginAs($this->factory->admin());
        [$first, $second, $other] = [$this->factory->order(), $this->factory->order(), $this->factory->order()];
        $draft = $this->supplierOrderOf($this->supplier('Shared'), [[$first, $this->article(), 1.0], [$second, $this->article(), 1.0]]);

        foreach ([$first, $second] as $asking) {
            $card = $this->client->request('GET', '/admin/order/update/'.$asking->getId())->filter('[data-testid="order-supplier-orders-card"]');
            self::assertSame('/admin/supplier-orders/'.$draft->getId(), $card->filter('[data-testid="order-supplier-order-row-'.$draft->getId().'"] a')->attr('href'));
        }

        $crawler = $this->client->request('GET', '/admin/order/update/'.$other->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString($draft->getRef(), (string) $crawler->html(), 'An order that asked for nothing does not list the draft.');
    }

    public function testACancelledCustomerOrderIsNotToldAsTheOneOfAnotherOrderOfTheSameSupplierOrder(): void
    {
        $this->skipWithoutTheLinks();
        $this->loginAs($this->factory->admin());
        [$cancelled, $kept] = [$this->factory->order(), $this->factory->order()];
        $sent = $this->supplierOrderOf($this->supplier('SharedSent'), [[$cancelled, $this->article(), 1.0], [$kept, $this->article(), 1.0]]);
        $sent->setState('sent')->setAlert('source_order_cancelled')->save($this->getPropelConnection());

        $message = $this->client->request('GET', '/admin/order/update/'.$kept->getId())->filter('[data-testid="order-supplier-orders-cancelled"]')->text();
        self::assertStringNotContainsString('This order was cancelled', $message);
        self::assertStringContainsString('tell the supplier', $message);

        $sheet = $this->client->request('GET', '/admin/supplier-orders/'.$sent->getId())->filter('[data-testid="supplier-order-alert"]')->text();
        self::assertStringNotContainsString('cancel or close this order', $sheet, 'The other customer order still waits for it.');
        self::assertStringContainsString('tell the supplier', $sheet);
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

    private function skipWithoutTheLinks(): void
    {
        if (!class_exists(self::LINKS_CLASS)) {
            self::markTestSkipped('The core does not link the supplier order lines to the customer orders yet.');
        }
    }

    private function article(): ProductSaleElements
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency(), ['ref' => 'ST-'.uniqid('', false)]);

        return $this->factory->productSaleElement($product, ['ref' => 'STP-'.uniqid('', false), 'quantity' => 5]);
    }

    /**
     * The draft the sales open at a supplier, written by the core as a sale does it, with the
     * customer orders that asked for each line.
     *
     * @param list<array{Order, ProductSaleElements, float}> $asks
     */
    private function supplierOrderOf(Supplier $supplier, array $asks): SupplierOrder
    {
        $draft = null;
        foreach ($asks as [$order, $article, $quantity]) {
            $draft = $this->getService(SupplierOrderService::class)->addSaleToDraft(
                (int) $supplier->getId(),
                (int) $order->getId(),
                static fn (): array => [(int) $article->getId() => $quantity],
                'en_US',
            );
        }

        return $draft ?? throw new \LogicException('Nothing was asked.');
    }

    /**
     * A supplier order of a customer order in a given state: through the links to the lines on a
     * core that has them, on the supplier order itself on one that does not.
     */
    private function supplierOrder(Supplier $supplier, Order $order, string $state, ?string $alert): SupplierOrder
    {
        if (class_exists(self::LINKS_CLASS)) {
            $draft = $this->supplierOrderOf($supplier, [[$order, $this->article(), 1.0]]);
            $draft->setState($state)->setAlert($alert)->save($this->getPropelConnection());

            return $draft;
        }

        $supplierOrder = (new SupplierOrder())
            ->setRef('PO-'.uniqid('', false))
            ->setSupplierId((int) $supplier->getId())
            ->setCurrencyId((int) $supplier->getCurrencyId())
            ->setState($state)
            ->setAlert($alert);
        $supplierOrder->fromArray(['OrderId' => (int) $order->getId()]);
        $supplierOrder->save($this->getPropelConnection());

        return $supplierOrder;
    }
}
