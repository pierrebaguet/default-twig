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
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\CatalogRestriction;
use Thelia\Model\CatalogRestrictionQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\PriceList;
use Thelia\Model\PriceListAssignment;
use Thelia\Model\PriceListAssignmentQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The price lists and the assortment rules of a customer out of the portfolio do not exist for a
 * sales representative, neither to write them, nor to remove them, nor to list them.
 */
final class SalesRepresentativePricingWritesTest extends WebIntegrationTestCase
{
    private const array ALL = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private Customer $mine;

    private Customer $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());

        $title = $this->factory->customerTitle();
        $this->mine = $this->factory->customer($title);
        $this->theirs = $this->factory->customer($title);

        $representative = $this->factory->restrictedAdmin(array_fill_keys([
            AdminResources::CUSTOMER, AdminResources::ORDER, AdminResources::PRICING, AdminResources::PRODUCT,
        ], self::ALL));
        $representative->eraseCredentials();
        $portfolios = $this->getService(SalesRepPortfolioService::class);
        $portfolios->markSalesRep((int) $representative->getId(), true);
        $representative->setIsSalesRep(1);
        $portfolios->assignCustomers((int) $representative->getId(), [(int) $this->mine->getId()]);
        $this->getService(PortfolioResolver::class)->reset();
        $this->injector->setAdmin($representative);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testAPriceListIsAssignedToACustomerOfThePortfolioOnly(): void
    {
        $list = $this->priceList();
        $add = $this->url('admin.pricing.price_list.assignment_customer_add', ['price_list_id' => $list->getId()]);

        $this->post($add, ['customer_id' => $this->theirs->getId()]);
        $this->post($add, ['customer_id' => $this->mine->getId()]);

        self::assertSame(0, PriceListAssignmentQuery::create()->filterByPriceListId($list->getId())->filterByCustomerId($this->theirs->getId())->count());
        self::assertSame(1, PriceListAssignmentQuery::create()->filterByPriceListId($list->getId())->filterByCustomerId($this->mine->getId())->count());
    }

    public function testTheAssignmentOfACustomerOutOfThePortfolioIsNotRemoved(): void
    {
        $list = $this->priceList();
        $assignment = (new PriceListAssignment())->setPriceListId($list->getId())->setCustomerId($this->theirs->getId());
        $assignment->save($this->getPropelConnection());

        $this->post($this->url('admin.pricing.price_list.assignment_delete', ['price_list_id' => $list->getId(), 'assignment_id' => $assignment->getId()]));

        self::assertSame(1, PriceListAssignmentQuery::create()->filterById($assignment->getId())->count());
    }

    public function testAnAssortmentRuleIsWrittenForACustomerOfThePortfolioOnly(): void
    {
        $category = $this->factory->category();
        foreach ([$this->theirs, $this->mine] as $customer) {
            $this->post($this->url('admin.pricing.catalog_restriction.create'), [
                'scope_type' => 'customer',
                'customer_id' => $customer->getId(),
                'target_type' => 'category',
                'category_id' => $category->getId(),
                'mode' => 'deny',
            ]);
        }

        self::assertSame(0, CatalogRestrictionQuery::create()->filterByCustomerId($this->theirs->getId())->count());
        self::assertSame(1, CatalogRestrictionQuery::create()->filterByCustomerId($this->mine->getId())->count());
    }

    public function testTheAssortmentRuleOfACustomerOutOfThePortfolioIsNeitherListedNorRemoved(): void
    {
        $theirs = $this->restriction($this->theirs);
        $mine = $this->restriction($this->mine);

        $page = $this->client->request('GET', '/admin/pricing/catalog-restrictions')->filter('body')->text();
        self::assertStringNotContainsString('#'.$this->theirs->getId(), $page);
        self::assertStringContainsString($this->mine->getEmail(), $page);

        $this->post($this->url('admin.pricing.catalog_restriction.delete'), ['restriction_id' => $theirs->getId()]);
        $this->post($this->url('admin.pricing.catalog_restriction.delete'), ['restriction_id' => $mine->getId()]);

        self::assertSame(1, CatalogRestrictionQuery::create()->filterById($theirs->getId())->count());
        self::assertSame(0, CatalogRestrictionQuery::create()->filterById($mine->getId())->count());
    }

    private function priceList(): PriceList
    {
        $list = new PriceList();
        $list->setCode('rep-'.bin2hex(random_bytes(3)))->setCurrencyId(Currency::getDefaultCurrency()->getId())->setActive(1)->save($this->getPropelConnection());

        return $list;
    }

    private function restriction(Customer $customer): CatalogRestriction
    {
        $restriction = new CatalogRestriction();
        $restriction->setCustomerId($customer->getId())->setCategoryId($this->factory->category()->getId())->setMode('deny')->save($this->getPropelConnection());

        return $restriction;
    }

    private function url(string $route, array $parameters = []): string
    {
        return $this->getService('router')->generate($route, $parameters);
    }

    private function post(string $address, array $fields = []): void
    {
        $html = (string) $this->client->request('GET', '/admin/orders')->html();
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches));
        $this->client->request('POST', $address, $fields + ['_token' => $matches[1]]);
    }
}
