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
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\Trait\RecordsSqlQueries;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The dashboard lists the eight newest orders with their customer. They are found on the index of
 * the creation date before their customer is read: joined from the start, the database walked the
 * customers and sorted every order of the shop (over a second at 200,000 orders).
 */
final class DashboardRecentOrdersTest extends WebIntegrationTestCase
{
    use RecordsSqlQueries;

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
    }

    public function testTheEightNewestOrdersAreListedNewestFirstWithTheirCustomer(): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $customer = $factory->customer($factory->customerTitle());
        $connection = Propel::getConnection();

        // Ten orders of the future, a day apart: newer than every other order of the test shop.
        $refsNewestFirst = [];
        for ($day = 1; $day <= 10; ++$day) {
            $order = $factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
            $connection->exec(\sprintf(
                "UPDATE `order` SET created_at = '%s' WHERE id = %d",
                (new \DateTimeImmutable('2099-01-01'))->modify(\sprintf('+%d days', $day))->format('Y-m-d 10:00:00'),
                (int) $order->getId(),
            ));
            array_unshift($refsNewestFirst, (string) $order->getRef());
        }

        $statements = $this->recordSqlQueries(function (): void {
            $this->client->request('GET', '/admin');
        });
        $crawler = $this->client->getCrawler();

        self::assertResponseStatusCodeSame(200);
        $listed = $crawler->filter('[data-testid="dashboard-recent-order"]');
        self::assertSame(
            \array_slice($refsNewestFirst, 0, 8),
            $listed->each(static fn ($item): string => trim($item->filter('a')->first()->text())),
        );
        self::assertStringContainsString(
            $customer->getFirstname().' '.$customer->getLastname(),
            $listed->first()->text(),
        );

        $sortedWithTheirCustomers = array_filter(
            $statements,
            static fn (string $statement): bool => str_contains($statement, 'INNER JOIN `customer`')
                && str_contains($statement, 'ORDER BY `order`.`created_at` DESC')
                && !str_contains($statement, '`order`.`id` IN ('),
        );
        self::assertSame([], array_values($sortedWithTheirCustomers), 'The orders are sorted before their customers are joined.');
    }
}
