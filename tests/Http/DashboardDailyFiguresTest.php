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

use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderEditEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Order\DTO\OrderEdit;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The revenue, the orders and the chart of the dashboard are read day by day. A day that is over
 * is kept until one of its orders changes, so the sixty days of the default period and the one
 * before are not summed again at every visit; today is always read.
 */
final class DashboardDailyFiguresTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private Order $paidThreeDaysAgo;

    private Order $paidTwoDaysAgo;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        // The orders of the demo are not of the period: the ones below are the only ones.
        Propel::getConnection()->exec("UPDATE `order` SET created_at = '2000-01-01 10:00:00'");

        $factory = new FixtureFactory($this->getPropelConnection());
        $customer = $factory->customer($factory->customerTitle());
        $this->paidThreeDaysAgo = $this->placedDaysAgo($factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID, 'postage' => '100']), 3);
        $this->paidTwoDaysAgo = $this->placedDaysAgo($factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID, 'postage' => '40']), 2);
        $this->placedDaysAgo($factory->order($customer, ['statusCode' => OrderStatus::CODE_NOT_PAID, 'postage' => '7']), 2);
        $factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID, 'postage' => '5']);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testThePeriodAddsUpItsDays(): void
    {
        self::assertSame(['revenue' => '145.00', 'orders' => '4'], $this->kpis());
    }

    public function testADayThatIsOverIsReadOnceAndTodayEveryTime(): void
    {
        $this->kpis();

        // Written straight in the table: neither the order row of the day nor its update date move.
        $this->setPostageKeepingTheUpdateDate($this->paidThreeDaysAgo, '300');
        Propel::getConnection()->exec('UPDATE `order` SET postage = 25 WHERE created_at >= CURDATE() AND postage = 5');

        self::assertSame(['revenue' => '165.00', 'orders' => '4'], $this->kpis(), 'Three days ago is kept, today is read again.');
    }

    public function testAnOrderOfADayThatIsOverCountsAsSoonAsItChanges(): void
    {
        $this->kpis();

        $this->paidTwoDaysAgo
            ->setStatusId((int) OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_CANCELED)?->getId())
            ->save($this->getPropelConnection());

        self::assertSame(['revenue' => '105.00', 'orders' => '4'], $this->kpis());
    }

    public function testAnEditOfTheLinesOfAnOrderCountsAtOnce(): void
    {
        $this->kpis();

        // The editor writes the lines without the order row, then announces the edit.
        $this->setPostageKeepingTheUpdateDate($this->paidThreeDaysAgo, '300');
        $this->getService(EventDispatcherInterface::class)->dispatch(
            new OrderEditEvent($this->paidThreeDaysAgo, new OrderEdit(discount: '0')),
            TheliaEvents::ORDER_AFTER_EDIT,
        );

        self::assertSame(['revenue' => '345.00', 'orders' => '4'], $this->kpis());
    }

    /**
     * @return array{revenue: string, orders: string}
     */
    private function kpis(): array
    {
        $crawler = $this->client->request('GET', '/admin?period=7days');
        self::assertResponseStatusCodeSame(200);

        preg_match('/[\d,]+\.\d{2}/', $crawler->filter('[data-testid="kpi-revenue"] .h4')->text(), $revenue);

        return [
            'revenue' => str_replace(',', '', $revenue[0] ?? ''),
            'orders' => trim($crawler->filter('[data-testid="kpi-orders"] .h4')->text()),
        ];
    }

    private function placedDaysAgo(Order $order, int $days): Order
    {
        $placedOn = (new \DateTimeImmutable('today'))->modify(\sprintf('-%d days', $days))->setTime(10, 0)->format('Y-m-d H:i:s');
        Propel::getConnection()->exec(\sprintf(
            "UPDATE `order` SET created_at = '%s', updated_at = '%s' WHERE id = %d",
            $placedOn,
            $placedOn,
            (int) $order->getId(),
        ));

        $order->reload();

        return $order;
    }

    private function setPostageKeepingTheUpdateDate(Order $order, string $postage): void
    {
        Propel::getConnection()->exec(\sprintf(
            'UPDATE `order` SET postage = %s, updated_at = updated_at WHERE id = %d',
            $postage,
            (int) $order->getId(),
        ));
    }
}
