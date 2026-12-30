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
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Admin;
use Thelia\Model\CatalogPriceRule;
use Thelia\Model\CatalogPriceRuleCustomerQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CouponQuery;
use Thelia\Model\Customer;
use Thelia\Model\Sale;
use Thelia\Model\SaleCustomerQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * A sales representative who saves a list of targeted customers, by the screens themselves, leaves
 * the customers out of their portfolio in it: the pickers do not offer them.
 */
final class SalesRepresentativeAudienceTest extends WebIntegrationTestCase
{
    private const array ALL = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private Customer $mine;

    private Customer $theirs;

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

        $title = $this->factory->customerTitle();
        $this->mine = $this->factory->customer($title);
        $this->theirs = $this->factory->customer($title);

        $this->representative = $this->factory->restrictedAdmin(array_fill_keys([
            AdminResources::CUSTOMER, AdminResources::ORDER, AdminResources::SALES, AdminResources::COUPON, AdminResources::CATALOG_PRICE_RULE,
        ], self::ALL));
        $this->representative->eraseCredentials();
        $this->getService(SalesRepPortfolioService::class)->markSalesRep((int) $this->representative->getId(), true);
        $this->representative->setIsSalesRep(1);
        $this->getService(SalesRepPortfolioService::class)->assignCustomers((int) $this->representative->getId(), [(int) $this->mine->getId()]);
        $this->getService(PortfolioResolver::class)->reset();
        $this->injector->setAdmin($this->representative);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testAReservedSaleKeepsTheCustomersOutOfThePortfolio(): void
    {
        $sale = $this->factory->sale(['audienceMode' => Sale::AUDIENCE_MODE_CUSTOMERS]);
        $this->factory->saleCustomer($sale, $this->mine);
        $this->factory->saleCustomer($sale, $this->theirs);

        $page = $this->open('/admin/sale/update/'.$sale->getId());
        self::assertStringContainsString('1 customer', $page->filter('[data-testid="sale-customers-out-of-reach"]')->text());
        $this->client->submit($page->filter('form[action*="/admin/sale/save/"]')->first()->form());

        self::assertEqualsCanonicalizing(
            [(int) $this->mine->getId(), (int) $this->theirs->getId()],
            array_map('intval', SaleCustomerQuery::create()->filterBySaleId($sale->getId())->select('CustomerId')->find()->getData()),
        );
    }

    public function testASaleReservedToCustomersOutOfThePortfolioCanStillBeSaved(): void
    {
        $sale = $this->factory->sale(['audienceMode' => Sale::AUDIENCE_MODE_CUSTOMERS]);
        $this->factory->saleCustomer($sale, $this->theirs);

        $this->client->submit($this->open('/admin/sale/update/'.$sale->getId())->filter('form[action*="/admin/sale/save/"]')->first()->form());
        $flashed = $this->client->followRedirect()->filter('body')->text();

        self::assertStringNotContainsString('at least one customer', $flashed);
        self::assertSame(1, SaleCustomerQuery::create()->filterBySaleId($sale->getId())->filterByCustomerId($this->theirs->getId())->count());
    }

    public function testAReservedPriceRuleKeepsTheCustomersOutOfThePortfolio(): void
    {
        $rule = $this->factory->catalogPriceRule(['audienceMode' => CatalogPriceRule::AUDIENCE_MODE_CUSTOMERS]);
        $rule->setAudienceMode(CatalogPriceRule::AUDIENCE_MODE_CUSTOMERS)->save($this->getPropelConnection());
        $this->factory->catalogPriceRuleCustomer($rule, $this->mine);
        $this->factory->catalogPriceRuleCustomer($rule, $this->theirs);

        $page = $this->open('/admin/catalog-price-rule/update/'.$rule->getId());
        self::assertStringContainsString('1 customer', $page->filter('[data-testid="catalog-price-rule-customers-out-of-reach"]')->text());
        $form = $page->filter('form[action*="/save"]')->first()->form();
        $form['thelia_catalog_price_rule[percentage_value]'] = '10';
        $this->client->submit($form);

        self::assertEqualsCanonicalizing(
            [(int) $this->mine->getId(), (int) $this->theirs->getId()],
            array_map('intval', CatalogPriceRuleCustomerQuery::create()->filterByCatalogPriceRuleId($rule->getId())->select('CustomerId')->find()->getData()),
        );
    }

    public function testACouponConditionKeepsTheCustomersOutOfThePortfolio(): void
    {
        $coupon = $this->factory->coupon();
        $save = function (array $customers, array $fields = []) use ($coupon): void {
            $this->client->request('POST', '/admin/coupon/'.$coupon->getId().'/condition/save', [
                'categoryCondition' => 'thelia.condition.for_some_customers',
                'customers' => ['operator' => 'in', 'value' => array_map(static fn (Customer $customer): string => (string) $customer->getId(), $customers)],
                '_token' => $this->token(),
            ] + $fields);
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
        };
        $stored = static function () use ($coupon): array {
            $conditions = json_decode((string) base64_decode((string) CouponQuery::create()->findPk($coupon->getId())?->getSerializedConditions(), true), true, 512, \JSON_THROW_ON_ERROR);

            return $conditions[0]['values']['customers'];
        };

        $administrator = $this->factory->admin();
        $administrator->eraseCredentials();
        $this->injector->setAdmin($administrator);
        $save([$this->mine, $this->theirs]);

        $this->injector->setAdmin($this->representative);
        $page = $this->open('/admin/coupon/draw/update/conditionInputs/'.$coupon->getId().'/0');
        self::assertStringContainsString('1 customer', $page->filter('[data-testid="coupon-customers-out-of-reach"]')->text());

        // What the picker offers the representative: their own customer only.
        $save([$this->mine], ['conditionIndex' => '0']);
        self::assertEqualsCanonicalizing([(int) $this->mine->getId(), (int) $this->theirs->getId()], $stored());

        // Their own customer taken off: the others stay.
        $save([], ['conditionIndex' => '0']);
        self::assertSame([(int) $this->theirs->getId()], $stored());
    }

    private function open(string $address): Crawler
    {
        $crawler = $this->client->request('GET', $address);
        self::assertResponseStatusCodeSame(200);

        return $crawler;
    }

    private function token(): string
    {
        $html = (string) $this->client->request('GET', '/admin/orders')->html();
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches));

        return $matches[1];
    }
}
