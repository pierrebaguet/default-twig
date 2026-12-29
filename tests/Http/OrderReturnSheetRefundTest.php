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
use Thelia\Core\Event\OrderReturn\OrderReturnEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The amounts on the sheet of a return: the returns of one order never refund more than it cost,
 * and the three figures of the card say the same thing.
 */
final class OrderReturnSheetRefundTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped(
                'The Twig back-office is not the active admin template of the test shop: its routes are not registered.',
            );
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());

        ConfigQuery::write('order_return_enabled', '1');
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->injector->clear();
        }

        ConfigQuery::resetCache();
        parent::tearDown();
    }

    /**
     * 2.5 kg at 14.82 were charged 37.05: the first half refunds 18.53, the second one 18.52.
     */
    public function testTheSecondReturnOfALineShowsTheSameCappedAmountEverywhere(): void
    {
        $order = $this->factory->order(
            $this->factory->customer($this->factory->customerTitle()),
            ['statusCode' => OrderStatus::CODE_PAID],
        );
        $orderProduct = $this->lineSoldByWeight($order);

        $this->openedReturn($order, $orderProduct);
        $second = $this->openedReturn($order, $orderProduct);
        $this->receive($second);

        $sheet = $this->sheet($second);

        self::assertStringStartsWith('€18.52', $this->text($sheet, 'order-return-refund-amount'));
        self::assertStringStartsWith('€18.52', $this->text($sheet, 'order-return-computed-refund'));
        self::assertStringStartsWith('€18.52', $this->text($sheet, 'order-return-received-refund'));
    }

    private function lineSoldByWeight(Order $order): OrderProduct
    {
        $orderProduct = (new OrderProduct())
            ->setOrderId((int) $order->getId())
            ->setProductRef('REF-'.uniqid())
            ->setProductSaleElementsRef('PSE-'.uniqid())
            ->setTitle('A product sold by weight')
            ->setQuantity(2.5)
            ->setQuantityDecimals(2)
            ->setPrice('14.820000')
            ->setPromoPrice('14.820000')
            ->setWasNew(1)
            ->setWasInPromo(0)
            ->setVirtual(0);
        $orderProduct->save($this->getPropelConnection());

        return $orderProduct;
    }

    private function openedReturn(Order $order, OrderProduct $orderProduct): OrderReturn
    {
        $return = (new OrderReturn())
            ->setOrder($order)
            ->setCustomer($order->getCustomer())
            ->setCreatedByAdmin(true);
        $return->addOrderReturnLine((new OrderReturnLine())->setOrderProduct($orderProduct)->setQuantity(1.25));

        $this->getService(EventDispatcherInterface::class)->dispatch(new OrderReturnEvent($return), TheliaEvents::ORDER_RETURN_CREATE);

        return $return;
    }

    private function receive(OrderReturn $return): void
    {
        $return
            ->setStatusId((int) OrderReturnStatusQuery::create()->findIdByCode(OrderReturnStatus::CODE_ACCEPTED))
            ->save($this->getPropelConnection());

        $event = (new OrderReturnEvent($return))->setReceivedLines([
            (int) $return->getOrderReturnLines()->getFirst()->getId() => ['quantity' => 1.25],
        ]);
        $this->getService(EventDispatcherInterface::class)->dispatch($event, TheliaEvents::ORDER_RETURN_RECEIVE);
    }

    private function sheet(OrderReturn $return): Crawler
    {
        $admin = $this->factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $crawler = $this->client->request('GET', '/admin/return/'.$return->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return $crawler;
    }

    private function text(Crawler $crawler, string $testid): string
    {
        return trim($crawler->filter('[data-testid="'.$testid.'"]')->text());
    }
}
