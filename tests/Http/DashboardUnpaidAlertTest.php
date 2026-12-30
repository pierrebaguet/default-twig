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

use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupSettings;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The unpaid orders alert starts at the first step of the follow-up, two days without one.
 */
final class DashboardUnpaidAlertTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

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
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();

        ConfigQuery::resetCache();
    }

    public function testTheAlertStartsAtTheFirstStepOfTheFollowUp(): void
    {
        $this->orderPlacedThirtyHoursAgo();
        ConfigQuery::write(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY, '[{"delay_hours":24,"type":"reminder","message":"order_unpaid_reminder"}]', false);

        $crawler = $this->client->request('GET', '/admin');

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('1 unpaid orders over 24h', $crawler->text());
    }

    public function testWithoutAFollowUpTheAlertWaitsForTwoDays(): void
    {
        $this->orderPlacedThirtyHoursAgo();
        ConfigQuery::write(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY, '', false);

        $crawler = $this->client->request('GET', '/admin');

        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString('unpaid orders over', $crawler->text());
    }

    public function testWithoutAFollowUpTheAlertCountsAnOrderPastTwoDays(): void
    {
        $this->orderPlacedThirtyHoursAgo()->setCreatedAt(new \DateTime('-50 hours'))->save($this->getPropelConnection());
        ConfigQuery::write(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY, '', false);

        $crawler = $this->client->request('GET', '/admin');

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('1 unpaid orders over 48h', $crawler->text());
    }

    /**
     * @return iterable<string, array{int, int, ?string}>
     */
    public static function ordersOfAModuleNeverFollowedUp(): iterable
    {
        yield 'past the first step only' => [24, 30, null];
        yield 'past two days' => [24, 50, '1 unpaid orders over 24h'];
        yield 'past two days, before a later first step' => [72, 50, '1 unpaid orders over 48h'];
    }

    #[DataProvider('ordersOfAModuleNeverFollowedUp')]
    public function testTheOrdersOfAModuleNeverFollowedUpWaitForTwoDays(int $firstStep, int $age, ?string $alert): void
    {
        $order = $this->orderPlacedThirtyHoursAgo();
        $order->setCreatedAt(new \DateTime('-'.$age.' hours'))->save($this->getPropelConnection());
        ConfigQuery::write(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY, '[{"delay_hours":'.$firstStep.',"type":"cancel"}]', false);
        ConfigQuery::write(UnpaidFollowupSettings::EXCLUDED_PAYMENT_MODULES_CONFIG_KEY, (string) $order->getModuleRelatedByPaymentModuleId()?->getCode(), false);

        $text = $this->client->request('GET', '/admin')->text();

        self::assertResponseStatusCodeSame(200);
        null === $alert
            ? self::assertStringNotContainsString('unpaid orders over', $text)
            : self::assertStringContainsString($alert, $text);
    }

    public function testAnAuthorizedPaymentAwaitingItsCaptureIsNotAnUnpaidOrder(): void
    {
        $this->orderPlacedThirtyHoursAgo(OrderStatus::CODE_AWAITING_CAPTURE);
        ConfigQuery::write(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY, '[{"delay_hours":24,"type":"cancel"}]', false);

        $crawler = $this->client->request('GET', '/admin');

        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString('unpaid orders over', $crawler->text());
    }

    private function orderPlacedThirtyHoursAgo(string $statusCode = OrderStatus::CODE_NOT_PAID): Order
    {
        // The orders of the demo are recent ones from here: the one below is the only old one.
        Propel::getConnection()->exec('UPDATE `order` SET created_at = NOW()');
        $factory = new FixtureFactory($this->getPropelConnection());
        $order = $factory->order($factory->customer($factory->customerTitle()), ['statusCode' => $statusCode]);
        $order->setCreatedAt(new \DateTime('-30 hours'))->save($this->getPropelConnection());

        return $order;
    }
}
