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

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Company\DTO\CompanyData;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\TradeTermsTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\TradeTerms;
use Thelia\Model\TradeTermsAssignmentQuery;
use Thelia\Model\TradeTermsModuleQuery;
use Thelia\Model\TradeTermsQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The trade terms screens of the back office: the list, the creation, the settings of a set with the
 * modules it allows or denies, its assignments to groups, customers and companies, and its deletion.
 */
final class TradeTermsBackOfficeTest extends WebIntegrationTestCase
{
    private const LIST_URL = '/admin/configuration/trade-terms';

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
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheListShowsTheSettingsOfEachSetAndFiltersThem(): void
    {
        $thirty = $this->terms('net30-list', ['PaymentDelayDays' => 30, 'PaymentDelayStart' => 'end_of_month', 'CreditLimit' => '2000', 'Priority' => 10]);
        $this->terms('cash-list', ['Active' => 0, 'Priority' => 50]);

        $crawler = $this->client->request('GET', self::LIST_URL);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $row = $crawler->filter('table tbody tr')->reduce(static fn ($row): bool => str_contains($row->text(), 'net30-list'))->first();
        self::assertCount(1, $row);
        $text = preg_replace('/\s+/', ' ', $row->text());
        self::assertStringContainsString('30 days', $text);
        self::assertStringContainsString('End of month', $text);
        self::assertMatchesRegularExpression('/2[\s,.\x{202f}\x{a0}]?000/u', $text, 'The credit limit is shown.');

        $crawler = $this->client->request('GET', self::LIST_URL.'?q=cash-list');
        self::assertStringContainsString('cash-list', $crawler->filter('table')->text());
        self::assertStringNotContainsString('net30-list', $crawler->filter('table')->text());

        $crawler = $this->client->request('GET', self::LIST_URL.'?active=0');
        self::assertStringContainsString('cash-list', $crawler->filter('table')->text());
        self::assertStringNotContainsString('net30-list', $crawler->filter('table')->text(), 'The state filter keeps the inactive sets only.');
        self::assertNotNull($thirty->getId());
    }

    public function testASetIsCreatedThenItsEverySettingIsSaved(): void
    {
        $token = $this->sessionToken();
        [$payment, $otherPayment, $delivery] = $this->modules();

        $this->client->request('POST', self::LIST_URL.'/create', ['_token' => $token, 'code' => 'net30-end', 'title' => 'Thirty days']);
        $set = TradeTermsQuery::create()->findOneByCode('net30-end');
        self::assertNotNull($set, 'The set is in the database.');
        self::assertTrue($this->client->getResponse()->isRedirect(self::LIST_URL.'/'.$set->getId()), 'The sheet of the new set opens.');
        self::assertSame(100, $set->getPriority());

        $this->client->request('POST', self::LIST_URL.'/'.$set->getId().'/save', [
            '_token' => $token,
            'code' => 'net30-end',
            'title' => 'Thirty days end of month',
            'payment_delay_days' => '30',
            'payment_delay_start' => 'end_of_month',
            'early_payment_discount' => '2,5',
            'free_shipping_from' => '150.5',
            'credit_limit' => '2000',
            'priority' => '7',
            'active' => '1',
            'module_access' => [(string) $payment => 'allow', (string) $otherPayment => 'deny', (string) $delivery => 'deny'],
        ]);

        TradeTermsTableMap::clearInstancePool();
        $saved = TradeTermsQuery::create()->findPk($set->getId());
        self::assertSame(30, $saved->getPaymentDelayDays());
        self::assertSame('end_of_month', $saved->getPaymentDelayStart());
        self::assertSame('2.500000', $saved->getEarlyPaymentDiscount());
        self::assertSame('150.500000', $saved->getFreeShippingFrom());
        self::assertSame('2000.000000', $saved->getCreditLimit());
        self::assertSame(7, $saved->getPriority());
        self::assertSame(1, $saved->getActive());
        self::assertSame('Thirty days end of month', $saved->setLocale('en_US')->getTitle());
        $access = [];
        foreach (TradeTermsModuleQuery::create()->filterByTradeTermsId($set->getId())->find() as $row) {
            $access[(int) $row->getModuleId()] = $row->getAccess();
        }
        ksort($access);
        $expected = [$payment => 'allow', $otherPayment => 'deny', $delivery => 'deny'];
        ksort($expected);
        self::assertSame($expected, $access);

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$set->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('2000', $crawler->filter('#trade-terms-credit')->attr('value'), 'The limit is shown as it was typed, without the zeros of the column.');
        self::assertSame('end_of_month', $crawler->filter('#trade-terms-start option[selected]')->attr('value'), 'The stored start of the delay is selected: saving the sheet again keeps it.');
        $this->terms('hundred', ['CreditLimit' => '100']);
        self::assertSame('100', $this->client->request('GET', self::LIST_URL.'/'.TradeTermsQuery::create()->findOneByCode('hundred')->getId())->filter('#trade-terms-credit')->attr('value'), 'A round limit keeps its zeros.');

        // Dropping a rule removes the row.
        $this->client->request('POST', self::LIST_URL.'/'.$set->getId().'/save', ['_token' => $token, 'code' => 'net30-end', 'payment_delay_days' => '30', 'payment_delay_start' => 'end_of_month', 'priority' => '7', 'active' => '1', 'module_access' => [(string) $payment => 'allow']]);
        self::assertSame(1, TradeTermsModuleQuery::create()->filterByTradeTermsId($set->getId())->count());
        self::assertNull(TradeTermsQuery::create()->findPk($set->getId())->getCreditLimit(), 'A blank limit is no right to pay on account.');

        self::assertTrue(AdminLogQuery::create()->filterByResource(AdminResources::CUSTOMER_CREDIT)->filterByAction(AccessManager::UPDATE)->exists(), 'The write is in the admin log.');
    }

    public function testWhatTheColumnsDoNotHoldIsRefusedAndNothingIsSaved(): void
    {
        $token = $this->sessionToken();
        $set = $this->terms('refuse-me', ['PaymentDelayDays' => 10]);
        $other = $this->terms('already-used');
        $base = ['_token' => $token, 'code' => 'refuse-me', 'payment_delay_days' => '45', 'payment_delay_start' => 'invoice_date', 'priority' => '1'];

        foreach ([
            ['code' => 'bad code!'],
            ['code' => 'already-used'],
            ['payment_delay_days' => '-3'],
            ['payment_delay_start' => 'someday'],
            ['credit_limit' => '-5'],
            ['credit_limit' => 'abc'],
            ['early_payment_discount' => '101'],
            ['priority' => 'x'],
        ] as $wrong) {
            $this->client->request('POST', self::LIST_URL.'/'.$set->getId().'/save', $wrong + $base);
        }

        TradeTermsTableMap::clearInstancePool();
        self::assertSame(10, TradeTermsQuery::create()->findPk($set->getId())->getPaymentDelayDays());
        self::assertSame('refuse-me', TradeTermsQuery::create()->findPk($set->getId())->getCode());
        self::assertNotNull($other->getId());
    }

    public function testTheAssignmentsAreMadeToGroupsCustomersAndCompaniesWithThePriorityOfTheSet(): void
    {
        $token = $this->sessionToken();
        $set = $this->terms('assigned', ['Priority' => 12]);
        $id = $set->getId();
        $group = $this->factory->customerGroup();
        $customer = $this->factory->customer($this->factory->customerTitle(), ['firstname' => 'Zebulon', 'lastname' => 'Pickerel']);
        $company = $this->getService(CompanyFacade::class)->create(new CompanyData(name: 'Pickerel Industries'));
        $base = self::LIST_URL.'/'.$id.'/assignments';

        $this->client->request('POST', $base.'/groups', ['_token' => $token, 'group_ids' => [(string) $group->getId(), '999999']]);
        $this->client->request('POST', $base.'/customers/add', ['_token' => $token, 'customer_id' => (string) $customer->getId()]);
        $this->client->request('POST', $base.'/companies/add', ['_token' => $token, 'company_id' => (string) $company->getId()]);

        $assignments = TradeTermsAssignmentQuery::create()->filterByTradeTermsId($id)->find();
        self::assertCount(3, $assignments, 'A group that does not exist is dropped.');
        foreach ($assignments as $assignment) {
            $targets = array_filter([$assignment->getCustomerGroupId(), $assignment->getCustomerId(), $assignment->getCompanyId()], static fn ($value): bool => null !== $value);
            self::assertCount(1, $targets, 'An assignment has exactly one target.');
        }

        // Twice is refused.
        $this->client->request('POST', $base.'/customers/add', ['_token' => $token, 'customer_id' => (string) $customer->getId()]);
        $this->client->request('POST', $base.'/companies/add', ['_token' => $token, 'company_id' => (string) $company->getId()]);
        self::assertSame(3, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($id)->count());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$id.'?tab=assignments');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        foreach (['group-'.$group->getId(), 'customer-'.$customer->getId(), 'company-'.$company->getId()] as $key) {
            $row = $crawler->filter('[data-testid="trade-terms-assignment-'.$key.'"]');
            self::assertCount(1, $row, $key);
            self::assertSame('12', trim($row->filter('[data-testid="trade-terms-assignment-priority"]')->text()), 'The priority shown is the one of the set.');
        }
        self::assertStringContainsString('Pickerel Industries', $crawler->filter('[data-testid="trade-terms-assignments-table"]')->text());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$id.'?tab=assignments&customer_search=Pickerel&company_search=Pickerel');
        self::assertCount(0, $crawler->filter('[data-testid="trade-terms-customer-result-'.$customer->getId().'"]'), 'A customer already assigned is not offered again.');
        $other = $this->factory->customer($this->factory->customerTitle(), ['firstname' => 'Zebulon', 'lastname' => 'Pickerel']);
        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$id.'?tab=assignments&customer_search=Pickerel');
        self::assertCount(1, $crawler->filter('[data-testid="trade-terms-customer-result-'.$other->getId().'"]'));

        $customerAssignment = TradeTermsAssignmentQuery::create()->filterByTradeTermsId($id)->filterByCustomerId($customer->getId())->findOne();
        $this->client->request('POST', $base.'/'.$customerAssignment->getId().'/delete', ['_token' => $token]);
        self::assertSame(2, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($id)->count());

        $this->client->request('POST', $base.'/groups', ['_token' => $token]);
        self::assertSame(0, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($id)->filterByCustomerGroupId(null, Criteria::ISNOTNULL)->count(), 'The groups were emptied.');
        self::assertSame(1, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($id)->filterByCompanyId($company->getId())->count(), 'The company was kept.');
    }

    public function testASetThatIsAssignedIsDeletedOnlyOnceConfirmed(): void
    {
        $token = $this->sessionToken();
        $assigned = $this->terms('assigned-delete');
        $free = $this->terms('free-delete');
        $customer = $this->factory->customer($this->factory->customerTitle());
        $this->client->request('POST', self::LIST_URL.'/'.$assigned->getId().'/assignments/customers/add', ['_token' => $token, 'customer_id' => (string) $customer->getId()]);

        $this->client->request('POST', self::LIST_URL.'/delete', ['_token' => $token, 'trade_terms_id' => (string) $free->getId()]);
        self::assertNull(TradeTermsQuery::create()->findPk($free->getId()), 'A set with nobody assigned is deleted.');

        $this->client->request('POST', self::LIST_URL.'/delete', ['_token' => $token, 'trade_terms_id' => (string) $assigned->getId()]);
        self::assertNotNull(TradeTermsQuery::create()->findPk($assigned->getId()), 'An assigned set is kept without the confirmation.');
        self::assertTrue($this->client->getResponse()->isRedirect(self::LIST_URL.'/'.$assigned->getId().'?tab=assignments&confirm_delete=1'));

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$assigned->getId().'?tab=assignments&confirm_delete=1');
        self::assertCount(1, $crawler->filter('[data-testid="trade-terms-delete-confirm-submit"]'), 'The sheet asks for the confirmation.');

        $this->client->request('POST', self::LIST_URL.'/delete', ['_token' => $token, 'trade_terms_id' => (string) $assigned->getId(), 'confirm_assigned' => '1']);
        self::assertNull(TradeTermsQuery::create()->findPk($assigned->getId()));
        self::assertSame(0, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($assigned->getId())->count(), 'The assignments went with it.');
    }

    public function testAnAdministratorWithoutTheRightIsRefusedAndOneWhoCanOnlyViewWritesNothing(): void
    {
        $set = $this->terms('rights');
        $token = $this->sessionToken();
        $id = $set->getId();

        $nobody = $this->factory->restrictedAdmin([AdminResources::CUSTOMER => [AccessManager::VIEW, AccessManager::UPDATE]]);
        $nobody->eraseCredentials();
        $this->injector->setAdmin($nobody);
        foreach ($this->screensAndWrites($id, $token) as [$method, $url, $payload]) {
            $this->client->request($method, $url, $payload);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $method.' '.$url);
        }

        $viewer = $this->factory->restrictedAdmin([AdminResources::CUSTOMER_CREDIT => [AccessManager::VIEW]]);
        $viewer->eraseCredentials();
        $this->injector->setAdmin($viewer);
        foreach ($this->screensAndWrites($id, $token) as [$method, $url, $payload]) {
            $this->client->request($method, $url, $payload);
            self::assertSame('GET' === $method ? 200 : 403, $this->client->getResponse()->getStatusCode(), 'The right to view reads and writes nothing: '.$method.' '.$url);
        }

        TradeTermsTableMap::clearInstancePool();
        self::assertNotNull(TradeTermsQuery::create()->findPk($id));
        self::assertSame(100, TradeTermsQuery::create()->findPk($id)->getPriority());
        self::assertFalse(TradeTermsQuery::create()->filterByCode('denied')->exists());
    }

    public function testEveryWriteIsRefusedWithoutTheToken(): void
    {
        $set = $this->terms('token-set');
        $customer = $this->factory->customer($this->factory->customerTitle());
        $id = $set->getId();
        $writes = [
            self::LIST_URL.'/create' => ['code' => 'forged'],
            self::LIST_URL.'/'.$id.'/save' => ['code' => 'forged', 'payment_delay_days' => '1', 'payment_delay_start' => 'invoice_date', 'priority' => '1'],
            self::LIST_URL.'/delete' => ['trade_terms_id' => (string) $id],
            self::LIST_URL.'/'.$id.'/assignments/groups' => ['group_ids' => [(string) $this->factory->customerGroup()->getId()]],
            self::LIST_URL.'/'.$id.'/assignments/customers/add' => ['customer_id' => (string) $customer->getId()],
        ];

        foreach ($writes as $url => $payload) {
            $this->client->request('POST', $url, $payload + ['_token' => 'not-the-token']);
        }
        $token = $this->sessionToken();
        foreach ($writes as $url => $payload) {
            $this->client->request('POST', $url.'?_token='.$token, $payload);
        }
        foreach ($writes as $url => $payload) {
            $this->client->request('POST', $url, $payload);
        }

        TradeTermsTableMap::clearInstancePool();
        self::assertFalse(TradeTermsQuery::create()->filterByCode('forged')->exists());
        self::assertSame('token-set', TradeTermsQuery::create()->findPk($id)->getCode());
        self::assertSame(0, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($id)->count());
    }

    public function testAWriteAnsweredToAGetIsNotAServerError(): void
    {
        $set = $this->terms('get-set');
        foreach ($this->screensAndWrites($set->getId(), 'x') as [$method, $url]) {
            if ('POST' === $method) {
                $this->client->request('GET', $url);
                self::assertLessThan(500, $this->client->getResponse()->getStatusCode(), 'GET '.$url);
            }
        }
    }

    /**
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function screensAndWrites(int $id, string $token): array
    {
        $base = self::LIST_URL.'/'.$id;

        return [
            ['GET', self::LIST_URL, []],
            ['GET', $base, []],
            ['GET', $base.'?tab=assignments', []],
            ['POST', self::LIST_URL.'/create', ['_token' => $token, 'code' => 'denied']],
            ['POST', $base.'/save', ['_token' => $token, 'code' => 'denied', 'payment_delay_days' => '1', 'payment_delay_start' => 'invoice_date', 'priority' => '1']],
            ['POST', self::LIST_URL.'/delete', ['_token' => $token, 'trade_terms_id' => (string) $id]],
            ['POST', $base.'/assignments/groups', ['_token' => $token]],
            ['POST', $base.'/assignments/customers/add', ['_token' => $token, 'customer_id' => '1']],
            ['POST', $base.'/assignments/companies/add', ['_token' => $token, 'company_id' => '1']],
            ['POST', $base.'/assignments/1/delete', ['_token' => $token]],
        ];
    }

    public function testASalesRepresentativeTouchesOnlyTheAssignmentsOfTheirPortfolio(): void
    {
        $set = $this->terms('portfolio');
        $stranger = $this->factory->customer($this->factory->customerTitle());
        $company = $this->getService(CompanyFacade::class)->create(new CompanyData(name: 'Out Of Reach'));
        $assignment = (new \Thelia\Model\TradeTermsAssignment())->setTradeTermsId($set->getId())->setCustomerId($stranger->getId());
        $assignment->save($this->getPropelConnection());

        $rep = $this->factory->restrictedAdmin([
            AdminResources::CUSTOMER_CREDIT => [AccessManager::VIEW, AccessManager::UPDATE],
            AdminResources::CUSTOMER => [AccessManager::VIEW],
            AdminResources::COMPANY => [AccessManager::VIEW],
        ]);
        $rep->eraseCredentials();
        $this->getService(SalesRepPortfolioService::class)->markSalesRep((int) $rep->getId(), true);
        $rep->setIsSalesRep(1);
        $this->getService(PortfolioResolver::class)->reset();
        $this->injector->setAdmin($rep);

        $token = $this->sessionToken();
        $base = self::LIST_URL.'/'.$set->getId().'/assignments';
        $this->client->request('POST', $base.'/'.$assignment->getId().'/delete', ['_token' => $token]);
        $this->client->request('POST', $base.'/companies/add', ['_token' => $token, 'company_id' => (string) $company->getId()]);

        self::assertSame(1, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($set->getId())->count(), 'Nothing was removed nor added.');
    }

    private function sessionToken(): string
    {
        $html = (string) $this->client->request('GET', self::LIST_URL)->html();
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches), 'The page renders the back-office token.');

        return $matches[1];
    }

    /**
     * @return array{int, int, int} two payment modules and a delivery module
     */
    private function modules(): array
    {
        $payments = ModuleQuery::create()->filterByType(BaseModule::PAYMENT_MODULE_TYPE)->filterByActivate(1)->orderById()->limit(2)->find();
        $delivery = ModuleQuery::create()->filterByType(BaseModule::DELIVERY_MODULE_TYPE)->filterByActivate(1)->orderById()->findOne();
        self::assertCount(2, $payments, 'The test shop has two payment modules.');
        self::assertNotNull($delivery, 'The test shop has a delivery module.');

        return [(int) $payments[0]->getId(), (int) $payments[1]->getId(), (int) $delivery->getId()];
    }

    public function testTurningThePageOfTheAssignmentsKeepsTheSearchesTyped(): void
    {
        $set = $this->terms('many-assigned');
        foreach (range(1, 26) as $i) {
            $customer = $this->factory->customer($this->factory->customerTitle());
            (new \Thelia\Model\TradeTermsAssignment())->setTradeTermsId($set->getId())->setCustomerId($customer->getId())->save($this->getPropelConnection());
        }

        $page = $this->client->request('GET', self::LIST_URL.'/'.$set->getId().'?tab=assignments&customer_search=Typed&company_search=Acme');
        $next = (string) $page->filter('[data-testid$="pagination"] a')->last()->attr('href');

        self::assertStringContainsString('customer_search=Typed', $next);
        self::assertStringContainsString('company_search=Acme', $next);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function terms(string $code, array $values = []): TradeTerms
    {
        $terms = new TradeTerms();
        $terms->setCode($code);
        foreach ($values as $column => $value) {
            $terms->{'set'.$column}($value);
        }
        $terms->setLocale('en_US')->setTitle($code);
        $terms->save($this->getPropelConnection());

        return $terms;
    }
}
