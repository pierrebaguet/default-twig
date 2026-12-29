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
use Thelia\Model\Admin;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderSettlement;
use Thelia\Model\TradeTerms;
use Thelia\Model\TradeTermsAssignment;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The credit side of the customer screens: the account tab of a customer with its position, its
 * orders and its settlements, and the decisions of the shop (block, one-off overrun).
 */
final class CustomerCreditBackOfficeTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->admin = $this->factory->admin();
        $this->admin->eraseCredentials();
        $this->injector->setAdmin($this->admin);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheAccountShowsTheTermsTheirOriginTheLimitTheOutstandingAndTheAvailable(): void
    {
        $customer = $this->customer();
        $terms = $this->termsFor($customer, 'net30-account', ['PaymentDelayDays' => 30, 'PaymentDelayStart' => 'end_of_month', 'CreditLimit' => '2000']);
        $this->order($customer, '800');

        $crawler = $this->client->request('GET', $this->accountUrl($customer));

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('net30-account', trim($crawler->filter('[data-testid="account-terms-link"]')->text()));
        self::assertSame('The customer', trim($crawler->filter('[data-testid="account-terms-origin"]')->text()), 'The set and the origin that produce the terms are named.');
        self::assertStringContainsString('30 days', $crawler->filter('[data-testid="account-terms-delay"]')->text());
        self::assertSame('120000', $this->digits($crawler->filter('[data-testid="account-available-value"]')->text()), 'The available is the limit less the outstanding.');
        self::assertSame('200000', $this->digits($crawler->filter('[data-testid="account-limit-value"]')->text()));
        self::assertSame('80000', $this->digits($crawler->filter('[data-testid="account-outstanding-value"]')->text()));
        self::assertSame('80000', $this->digits($crawler->filter('[data-testid="account-ageing-not_due"] td')->text()), 'An order with no due date is not due.');
        self::assertNotNull($terms->getId());

        $crawler = $this->client->request('GET', $this->accountUrl($customer).'?recalculate=1');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="account-outstanding-note"]'), 'The recalculation says the figure was read again.');
        self::assertSame('80000', $this->digits($crawler->filter('[data-testid="account-outstanding-value"]')->text()));
    }

    public function testACustomerWithoutTermsHasNoCreditAndTheAccountSaysSo(): void
    {
        $customer = $this->customer();

        $crawler = $this->client->request('GET', $this->accountUrl($customer));

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="account-terms-none"]'));
        self::assertSame('-', trim($crawler->filter('[data-testid="account-limit-value"]')->text()));
        self::assertCount(1, $crawler->filter('[data-testid="account-orders-empty"]'));
    }

    public function testTheEarlyPaymentDiscountIsWrittenInTheLanguageOfTheAdministrator(): void
    {
        $customer = $this->customer();
        $this->termsFor($customer, 'net30-discount', ['PaymentDelayDays' => 30, 'EarlyPaymentDiscount' => '1.25']);

        foreach (['fr_FR' => '1,25 %', 'en_US' => '1.25 %'] as $lang => $expected) {
            self::assertSame($expected, trim($this->client->request('GET', $this->accountUrl($customer).'?lang='.$lang)->filter('[data-testid="account-terms-discount"]')->text()));
        }
    }

    public function testTheOrdersMakingUpTheOutstandingAreListedWithTheirBalanceAndLateness(): void
    {
        $customer = $this->customer();
        $this->termsFor($customer, 'net-orders', ['CreditLimit' => '5000']);
        $late = $this->order($customer, '500.5');
        $late->setDueDate(new \DateTimeImmutable('-40 days'))->save($this->getPropelConnection());
        $this->settle($late, '100.25');
        $settled = $this->order($customer, '70');
        $this->settle($settled, '70');

        $crawler = $this->client->request('GET', $this->accountUrl($customer));

        $row = $crawler->filter('[data-testid="account-order-'.$late->getId().'"]');
        self::assertCount(1, $row);
        self::assertSame('40025', $this->digits($row->filter('[data-testid="account-order-balance"]')->text()), 'The balance is the total less the settlements, to the cent: 500.50 - 100.25.');
        self::assertSame('40', trim($row->filter('[data-testid="account-order-late"]')->text()));
        self::assertCount(0, $crawler->filter('[data-testid="account-order-'.$settled->getId().'"]'), 'An order that is settled is no longer listed.');
        self::assertSame('40025', $this->digits($crawler->filter('[data-testid="account-ageing-31_60"] td')->text()));

        // The history keeps both settlements, the cancelled one struck through with who cancelled it and why.
        $this->settle($late, '10', cancelled: true, note: '<script>alert(1)</script>');
        $crawler = $this->client->request('GET', $this->accountUrl($customer));
        $html = $crawler->filter('[data-testid="account-settlements"]')->html();
        self::assertStringNotContainsString('<script>', $html, 'The note of a settlement is escaped.');
        self::assertStringContainsString('&lt;script&gt;', $html);
        $cancelled = $crawler->filter('[data-cancelled="1"]');
        self::assertCount(1, $cancelled);
        self::assertStringContainsString('entered twice', $cancelled->text());
        self::assertCount(1, $cancelled->filter('.text-decoration-line-through')->reduce(static fn ($cell): bool => str_contains($cell->text(), '10')), 'The amount of a cancelled settlement is struck through.');
        self::assertCount(3, $crawler->filter('[data-testid="account-settlements"] tbody tr'));
    }

    public function testAnAdministratorRestrictedToSaleUnitsSeesTheOrdersAndSettlementsOfTheirUnitsOnly(): void
    {
        $customer = $this->customer();
        $this->termsFor($customer, 'net-units', ['CreditLimit' => '5000']);
        $mine = $this->factory->saleUnit();
        $reached = $this->order($customer, '100');
        $reached->setSaleUnitId($mine->getId())->save($this->getPropelConnection());
        $elsewhere = $this->order($customer, '200');
        $elsewhere->setSaleUnitId($this->factory->saleUnit()->getId())->save($this->getPropelConnection());
        $national = $this->order($customer, '300');
        $kept = $this->settle($reached, '10');
        $this->settle($elsewhere, '20');
        $this->settle($national, '30');

        $everything = $this->client->request('GET', $this->accountUrl($customer));
        self::assertCount(3, $everything->filter('tr[data-testid^="account-order-"]'));
        self::assertCount(3, $everything->filter('tr[data-testid^="settlement-"]'));
        self::assertCount(0, $everything->filter('[data-testid="account-sale-units-notice"]'), 'Nothing is left out for an administrator who is not restricted.');

        $admin = $this->factory->restrictedAdmin([AdminResources::CUSTOMER_CREDIT => [AccessManager::VIEW]]);
        $this->factory->adminSaleUnit($admin, $mine);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $crawler = $this->client->request('GET', $this->accountUrl($customer));

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(['account-order-'.$reached->getId()], $crawler->filter('tr[data-testid^="account-order-"]')->each(static fn ($row): string => (string) $row->attr('data-testid')));
        self::assertSame(['settlement-'.$kept->getId()], $crawler->filter('tr[data-testid^="settlement-"]')->each(static fn ($row): string => (string) $row->attr('data-testid')));
        self::assertSame('1', trim($crawler->filter('[data-testid="account-orders"] .card-header .badge')->text()));
        self::assertSame('1', trim($crawler->filter('[data-testid="account-settlements"] .card-header .badge')->text()));
        self::assertStringNotContainsString((string) $elsewhere->getRef(), $crawler->html());
        self::assertSame('54000', $this->digits($crawler->filter('[data-testid="account-outstanding-value"]')->text()), 'The outstanding stays the one of the whole customer.');
        self::assertStringContainsString('whole customer', $crawler->filter('[data-testid="account-sale-units-notice"]')->text());
    }

    public function testTheOrdersOfTheOutstandingArePaginated(): void
    {
        $customer = $this->customer();
        $this->termsFor($customer, 'net-many', ['CreditLimit' => '5000']);
        foreach (range(1, 26) as $i) {
            $this->order($customer, (string) $i);
        }

        $first = $this->client->request('GET', $this->accountUrl($customer));
        self::assertCount(25, $first->filter('[data-testid^="account-order-"]')->reduce(static fn ($row): bool => str_starts_with((string) $row->attr('data-testid'), 'account-order-') && 'tr' === $row->nodeName()));
        $second = $this->client->request('GET', $this->accountUrl($customer).'?orders_page=2');
        self::assertCount(1, $second->filter('tr[data-testid^="account-order-"]'), 'The second page holds the order left over.');
    }

    public function testTurningThePageOfOneListOfTheAccountKeepsThePageOfTheOther(): void
    {
        $customer = $this->customer();
        $this->termsFor($customer, 'net-both', ['CreditLimit' => '5000']);
        foreach (range(1, 26) as $i) {
            $order = $this->order($customer, (string) $i);
        }
        foreach (range(1, 21) as $i) {
            $this->settle($order, '0.01');
        }

        $page = $this->client->request('GET', $this->accountUrl($customer).'?orders_page=2&settlements_page=2');

        self::assertStringContainsString('settlements_page=2', (string) $page->filter('[data-testid="account-orders-pagination"] a')->first()->attr('href'));
        self::assertStringContainsString('orders_page=2', (string) $page->filter('[data-testid="account-settlements-pagination"] a')->first()->attr('href'));
    }

    public function testTheShopBlocksAndUnblocksACustomerAndTheTraceNamesTheAdministrator(): void
    {
        $customer = $this->customer();
        $this->termsFor($customer, 'net-block', ['CreditLimit' => '1000']);
        $token = $this->sessionToken($customer);

        $this->client->request('POST', $this->accountUrl($customer).'/block', ['_token' => $token]);
        self::assertSame(1, $this->stored($customer)->getCreditBlocked(), 'The customer is blocked in the database.');
        $crawler = $this->client->request('GET', $this->accountUrl($customer));
        self::assertCount(1, $crawler->filter('[data-testid="account-blocked-badge"]'));
        self::assertCount(1, $crawler->filter('[data-testid="account-unblock"]'));

        $log = AdminLogQuery::create()->filterByResource(AdminResources::CUSTOMER_CREDIT)->filterByAction(AccessManager::UPDATE)->filterByMessage('%blocked%', \Propel\Runtime\ActiveQuery\Criteria::LIKE)->orderById(\Propel\Runtime\ActiveQuery\Criteria::DESC)->findOne();
        self::assertNotNull($log, 'The block is in the admin log.');
        self::assertSame($this->admin->getLogin(), $log->getAdminLogin(), 'The log names the administrator.');

        $this->client->request('POST', $this->accountUrl($customer).'/unblock', ['_token' => $token]);
        self::assertSame(0, $this->stored($customer)->getCreditBlocked());
        self::assertTrue(AdminLogQuery::create()->filterByResource(AdminResources::CUSTOMER_CREDIT)->filterByMessage('%unblocked%', \Propel\Runtime\ActiveQuery\Criteria::LIKE)->exists());
    }

    public function testAOneOffOverrunIsGrantedUntilADayAndRevokedAndAPastDayIsRefused(): void
    {
        $customer = $this->customer();
        $this->termsFor($customer, 'net-override', ['CreditLimit' => '1000']);
        $token = $this->sessionToken($customer);
        $day = (new \DateTimeImmutable('+10 days'))->format('Y-m-d');

        $this->client->request('POST', $this->accountUrl($customer).'/override', ['_token' => $token, 'override_until' => (new \DateTimeImmutable('-1 day'))->format('Y-m-d')]);
        self::assertNull($this->stored($customer)->getCreditOverrideUntil(), 'A day in the past grants nothing.');
        $this->client->request('POST', $this->accountUrl($customer).'/override', ['_token' => $token, 'override_until' => 'tomorrow']);
        self::assertNull($this->stored($customer)->getCreditOverrideUntil(), 'Something that is not a day grants nothing.');

        $this->client->request('POST', $this->accountUrl($customer).'/override', ['_token' => $token, 'override_until' => $day]);
        $until = $this->stored($customer)->getCreditOverrideUntil();
        self::assertNotNull($until);
        self::assertSame($day.' 23:59:59', $until->format('Y-m-d H:i:s'), 'The overrun lasts to the end of the day chosen.');
        $crawler = $this->client->request('GET', $this->accountUrl($customer));
        self::assertCount(1, $crawler->filter('[data-testid="account-override-badge"]'));
        self::assertCount(1, $crawler->filter('[data-testid="account-override-until"]'), 'The trace of the overrun is visible.');
        self::assertSame(1, AdminLogQuery::create()->filterByResource(AdminResources::CUSTOMER_CREDIT)->filterByMessage('%overrun%allowed until '.$day.'%', \Propel\Runtime\ActiveQuery\Criteria::LIKE)->count());

        $this->client->request('POST', $this->accountUrl($customer).'/override/revoke', ['_token' => $token]);
        self::assertNull($this->stored($customer)->getCreditOverrideUntil());
        self::assertTrue(AdminLogQuery::create()->filterByResource(AdminResources::CUSTOMER_CREDIT)->filterByMessage('%revoked%', \Propel\Runtime\ActiveQuery\Criteria::LIKE)->exists());
    }

    public function testAnAdministratorWithoutTheRightIsRefusedAndOneWhoCanOnlyViewWritesNothing(): void
    {
        $customer = $this->customer();
        $this->termsFor($customer, 'net-rights', ['CreditLimit' => '1000']);
        $token = $this->sessionToken($customer);

        $nobody = $this->factory->restrictedAdmin([AdminResources::CUSTOMER => [AccessManager::VIEW, AccessManager::UPDATE], AdminResources::ORDER => [AccessManager::VIEW, AccessManager::UPDATE]]);
        $nobody->eraseCredentials();
        $this->injector->setAdmin($nobody);
        foreach ($this->screensAndWrites($customer, $token) as [$method, $url, $payload]) {
            $this->client->request($method, $url, $payload);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $method.' '.$url);
        }
        $crawler = $this->client->request('GET', '/admin/customer/update?customer_id='.$customer->getId());
        self::assertCount(0, $crawler->filter('[data-testid="customer-account-link"]'), 'The sheet of the customer does not offer the account without the right.');

        $viewer = $this->factory->restrictedAdmin([AdminResources::CUSTOMER_CREDIT => [AccessManager::VIEW], AdminResources::CUSTOMER => [AccessManager::VIEW]]);
        $viewer->eraseCredentials();
        $this->injector->setAdmin($viewer);
        foreach ($this->screensAndWrites($customer, $token) as [$method, $url, $payload]) {
            $this->client->request($method, $url, $payload);
            self::assertSame('GET' === $method ? 200 : 403, $this->client->getResponse()->getStatusCode(), 'The right to view reads and writes nothing: '.$method.' '.$url);
        }
        $crawler = $this->client->request('GET', $this->accountUrl($customer));
        self::assertCount(0, $crawler->filter('[data-testid="account-block"]'), 'The gestures the administrator may not make are not offered.');
        self::assertCount(0, $crawler->filter('[data-testid="account-override-form"]'));
        $crawler = $this->client->request('GET', '/admin/customer/update?customer_id='.$customer->getId());
        self::assertCount(1, $crawler->filter('[data-testid="customer-account-link"]'), 'The sheet links to the account with the right to view it.');

        $stored = $this->stored($customer);
        self::assertSame(0, $stored->getCreditBlocked());
        self::assertNull($stored->getCreditOverrideUntil());
    }

    public function testEveryWriteIsRefusedWithoutTheToken(): void
    {
        $customer = $this->customer();
        $this->termsFor($customer, 'net-token', ['CreditLimit' => '1000']);
        $token = $this->sessionToken($customer);
        $base = $this->accountUrl($customer);
        $writes = [$base.'/block' => [], $base.'/override' => ['override_until' => (new \DateTimeImmutable('+5 days'))->format('Y-m-d')]];

        foreach ($writes as $url => $payload) {
            $this->client->request('POST', $url, $payload + ['_token' => 'not-the-token']);
            $this->client->request('POST', $url.'?_token='.$token, $payload);
            $this->client->request('POST', $url, $payload);
        }

        $stored = $this->stored($customer);
        self::assertSame(0, $stored->getCreditBlocked(), 'The customer was not blocked.');
        self::assertNull($stored->getCreditOverrideUntil(), 'No overrun was granted.');
    }

    public function testAWriteAnsweredToAGetIsNotAServerError(): void
    {
        $customer = $this->customer();
        foreach ($this->screensAndWrites($customer, 'x') as [$method, $url]) {
            if ('POST' === $method) {
                $this->client->request('GET', $url);
                self::assertLessThan(500, $this->client->getResponse()->getStatusCode(), 'GET '.$url);
            }
        }
    }

    /**
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function screensAndWrites(Customer $customer, string $token): array
    {
        $base = $this->accountUrl($customer);

        return [
            ['GET', $base, []],
            ['POST', $base.'/block', ['_token' => $token]],
            ['POST', $base.'/unblock', ['_token' => $token]],
            ['POST', $base.'/override', ['_token' => $token, 'override_until' => (new \DateTimeImmutable('+5 days'))->format('Y-m-d')]],
            ['POST', $base.'/override/revoke', ['_token' => $token]],
        ];
    }

    private function accountUrl(Customer $customer): string
    {
        return '/admin/customer/'.$customer->getId().'/account';
    }

    private function sessionToken(Customer $customer): string
    {
        $html = (string) $this->client->request('GET', $this->accountUrl($customer))->html();
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches), 'The page renders the back-office token.');

        return $matches[1];
    }

    /** The digits of an amount shown, the separators and the symbol left out: 1,200.00 reads 120000. */
    private function digits(string $shown): string
    {
        return preg_replace('/\D/u', '', $shown) ?? '';
    }

    private function stored(Customer $customer): Customer
    {
        CustomerTableMap::clearInstancePool();

        return CustomerQuery::create()->findPk($customer->getId()) ?? throw new \LogicException('customer');
    }

    private function customer(): Customer
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $customer->setEnable(1)->save($this->getPropelConnection());

        return $customer;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function termsFor(Customer $customer, string $code, array $values = []): TradeTerms
    {
        $terms = new TradeTerms();
        $terms->setCode($code);
        foreach ($values as $column => $value) {
            $terms->{'set'.$column}($value);
        }
        $terms->setLocale('en_US')->setTitle($code);
        $terms->save($this->getPropelConnection());
        (new TradeTermsAssignment())->setTradeTermsId($terms->getId())->setCustomerId($customer->getId())->save($this->getPropelConnection());

        return $terms;
    }

    private function order(Customer $customer, string $price): Order
    {
        $order = $this->factory->order($customer);
        $this->factory->orderProduct($order, ['price' => $price, 'promoPrice' => $price]);
        $order->setOutstanding(1)->save($this->getPropelConnection());

        return $order;
    }

    private function settle(Order $order, string $amount, bool $cancelled = false, ?string $note = null): OrderSettlement
    {
        $settlement = (new OrderSettlement())
            ->setOrderId($order->getId())
            ->setAmount($amount)
            ->setCurrencyId($order->getCurrencyId())
            ->setPaidAt(new \DateTimeImmutable('2026-06-01'))
            ->setMethod('transfer')
            ->setNote($note)
            ->setAdminId($this->admin->getId())
            ->setAdminLogin($this->admin->getLogin());
        if ($cancelled) {
            $settlement->setCancelledAt(new \DateTimeImmutable())->setCancelledByAdminId($this->admin->getId())->setCancelReason('entered twice');
        }
        $settlement->save($this->getPropelConnection());

        return $settlement;
    }
}
