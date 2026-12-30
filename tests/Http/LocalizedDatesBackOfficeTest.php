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

use BackOfficeDefaultTwigBundle\Repository\OrderRepository;
use BackOfficeDefaultTwigBundle\Service\Order\OrderAccess;
use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;
use BackOfficeDefaultTwigBundle\Tests\Support\BuildsQuotes;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Model\AdminLog;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Newsletter;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The lists of the back office write their dates the way the language of the administrator does.
 */
final class LocalizedDatesBackOfficeTest extends WebIntegrationTestCase
{
    use BuildsQuotes;

    private const ISO_DATE = '/\d{4}-\d{2}-\d{2} \d{2}:\d{2}/';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
        $admin = $this->factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheNewsletterList(): void
    {
        $subscriber = (new Newsletter())->setEmail('dates-'.bin2hex(random_bytes(4)).'@example.com')->setLocale('fr_FR');
        $subscriber->save($this->getPropelConnection());

        $page = $this->client->request('GET', '/admin/newsletter?lang=fr_FR')->filter('body')->text();

        self::assertStringContainsString((string) $subscriber->getEmail(), $page);
        self::assertDoesNotMatchRegularExpression(self::ISO_DATE, $page);
    }

    public function testTheAdministrationLog(): void
    {
        (new AdminLog())->setAdminLogin('dates')->setAdminFirstname('-')->setAdminLastname('-')->setResource('admin.configuration')->setAction('VIEW')->setMessage('dated line')->setRequest('-')->save($this->getPropelConnection());

        $results = $this->client->request('POST', '/admin/configuration/adminLogs/logger?lang=fr_FR')->filter('[data-testid="admin-logs-results"]')->text();

        self::assertStringContainsString('dated line', $results);
        self::assertDoesNotMatchRegularExpression(self::ISO_DATE, $results);
    }

    public function testTheQuoteList(): void
    {
        $quote = $this->aQuote($this->factory->customer($this->factory->customerTitle()), ['validUntil' => '2031-03-25']);

        $page = $this->client->request('GET', '/admin/quotes?lang=fr_FR&q='.urlencode((string) $quote->getRef()))->filter('body')->text();

        self::assertStringContainsString('25 mars 2031', $page);
        self::assertStringNotContainsString('25/03/2031', $page);
    }

    public function testTheDaysOfTheDashboardChart(): void
    {
        $range = new DateRange(new \DateTimeImmutable('2031-03-25 00:00:00'), new \DateTimeImmutable('2031-03-25 23:59:59'), DateRange::PRESET_CUSTOM);
        $orders = new OrderRepository(new OrderAccess(new AdminSaleUnitScope()));

        self::assertSame(['25/03'], $orders->getDailyBuckets($range, 'fr_FR')['labels']);
        self::assertSame(['03/25'], $orders->getDailyBuckets($range, 'en_US')['labels']);
    }
}
