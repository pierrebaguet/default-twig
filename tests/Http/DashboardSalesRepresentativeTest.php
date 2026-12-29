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
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The top sellers on the home page of a sales representative count their portfolio only.
 */
final class DashboardSalesRepresentativeTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private Admin $administrator;

    private Admin $representative;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());

        $this->administrator = $this->factory->admin();
        $this->administrator->eraseCredentials();
        $this->representative = $this->factory->admin();
        $this->representative->setIsSalesRep(1)->save();
        $this->representative->eraseCredentials();

        $own = $this->factory->customer($this->factory->customerTitle());
        $this->getService(SalesRepPortfolioService::class)->assignCustomers((int) $this->representative->getId(), [(int) $own->getId()]);

        $this->sell($own, 'REF-OF-THE-PORTFOLIO', '10.000000');
        $this->sell($this->factory->customer($this->factory->customerTitle()), 'REF-OUT-OF-REACH', '543210.000000');
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheTopSellersOfARepresentativeCountTheirPortfolioOnly(): void
    {
        $page = $this->home($this->representative)->filter('body')->text();

        self::assertStringContainsString('REF-OF-THE-PORTFOLIO', $page);
        self::assertStringNotContainsString('REF-OUT-OF-REACH', $page);
        self::assertStringContainsString('REF-OUT-OF-REACH', $this->home($this->administrator)->filter('body')->text());
    }

    private function home(Admin $admin): Crawler
    {
        $this->injector->setAdmin($admin);
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(200);

        return $crawler;
    }

    private function sell(Customer $customer, string $reference, string $price): void
    {
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $this->factory->orderProduct($order, ['productRef' => $reference, 'price' => $price]);
    }
}
