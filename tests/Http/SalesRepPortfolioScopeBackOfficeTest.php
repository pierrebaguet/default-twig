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

use BackOfficeDefaultTwigBundle\Tests\Support\BuildsQuotes;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Company\DTO\CompanyData;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Admin;
use Thelia\Model\Company;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\ExportQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\TradeTerms;
use Thelia\Model\TradeTermsAssignmentQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\Trait\RecordsSqlQueries;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * An administrator marked a sales representative sees the customers of their portfolio only, on
 * every back-office screen that exists: lists, counts, searches, sheets reached by their address.
 * An administrator who is not marked sees everything, as before.
 */
final class SalesRepPortfolioScopeBackOfficeTest extends WebIntegrationTestCase
{
    use BuildsQuotes;
    use RecordsSqlQueries;

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private SalesRepPortfolioService $portfolios;

    private string $word;

    /** assigned to the representative one by one */
    private Customer $direct;

    /** in a customer group assigned to the representative */
    private Customer $viaGroup;

    /** in nobody's portfolio */
    private Customer $outside;

    private Order $directOrder;

    private Order $outsideOrder;

    private Admin $rep;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->portfolios = $this->getService(SalesRepPortfolioService::class);
        $this->word = 'Zq'.strtoupper(bin2hex(random_bytes(4)));

        $title = $this->factory->customerTitle();
        $group = $this->factory->customerGroup();
        $this->direct = $this->factory->customer($title, ['firstname' => 'Direct', 'lastname' => 'In'.$this->word]);
        $this->viaGroup = $this->factory->customer($title, ['firstname' => 'Grouped', 'lastname' => 'In'.$this->word, 'customerGroup' => $group]);
        $this->outside = $this->factory->customer($title, ['firstname' => 'Outside', 'lastname' => 'Out'.$this->word]);
        $this->directOrder = $this->factory->order($this->direct);
        $this->outsideOrder = $this->factory->order($this->outside);

        $this->rep = $this->salesRep('Rep'.$this->word);
        $this->portfolios->assignCustomers((int) $this->rep->getId(), [(int) $this->direct->getId()]);
        $this->portfolios->assignCustomerGroup((int) $this->rep->getId(), (int) $group->getId());
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheCustomerListOfARepresentativeHoldsTheirPortfolioOnly(): void
    {
        $this->actAs($this->rep);
        $crawler = $this->client->request('GET', '/admin/customers?q='.$this->word);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('2', trim($crawler->filter('[data-testid="customers-count"]')->text()), 'The count is the one of the portfolio.');
        $page = $crawler->html();
        self::assertStringContainsString('In'.$this->word, $page);
        self::assertStringNotContainsString('Out'.$this->word, $page, 'A customer out of the portfolio is not in the list.');

        $this->actAs($this->administrator());
        $crawler = $this->client->request('GET', '/admin/customers?q='.$this->word);
        self::assertSame('3', trim($crawler->filter('[data-testid="customers-count"]')->text()), 'An administrator who is not marked sees every customer.');
        self::assertStringContainsString('Out'.$this->word, $crawler->html());
    }

    public function testTheSheetOfACustomerOutOfThePortfolioDoesNotExist(): void
    {
        $this->actAs($this->rep);
        $outside = (int) $this->outside->getId();

        $this->client->request('GET', '/admin/customer/update?customer_id='.(int) $this->direct->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'A customer of the portfolio opens.');

        foreach (['/admin/customer/update?customer_id='.$outside, '/admin/customer/carts?customer_id='.$outside, '/admin/customer/'.$outside.'/account'] as $url) {
            $this->client->request('GET', $url);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $url);
            self::assertStringNotContainsString('Out'.$this->word, (string) $this->client->getResponse()->getContent(), 'No name in the answer of '.$url);
        }

        $token = $this->sessionToken();
        $this->client->request('POST', '/admin/customer/password-reset-link', ['customer_id' => $outside, '_token' => $token]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->client->request('POST', '/admin/customer/delete', ['customer_id' => $outside, '_token' => $token]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->client->request('POST', '/admin/customer/save', ['customer_id' => $outside, 'id' => $outside, '_token' => $token]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->client->request('POST', '/admin/customer/personal-data?customer_id='.$outside, ['_token' => $token]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->client->request('POST', '/admin/quotes/create', ['customer_id' => $outside, '_token' => $token]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->actAs($this->administrator());
        $this->client->request('GET', '/admin/customer/update?customer_id='.$outside);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'An administrator who is not marked still opens it.');
    }

    public function testAnOrderOfACustomerOutOfThePortfolioDoesNotExist(): void
    {
        $this->actAs($this->rep);

        $this->client->request('GET', '/admin/order/update/'.$this->directOrder->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/admin/order/update/'.$this->outsideOrder->getId());
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('Out'.$this->word, (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/admin/order/pdf/invoice/'.$this->outsideOrder->getId().'/1');
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'Nor does its invoice.');

        $this->client->request('GET', '/admin/order/update/'.($this->outsideOrder->getId() + 100000));
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'An order that does not exist answers the same: the refusal does not tell a foreign order from a missing one.');

        $crawler = $this->client->request('GET', '/admin/orders');
        $refs = $crawler->filter('[data-testid="bo-order-ref-link"]')->each(static fn (Crawler $link): string => trim($link->text()));
        self::assertContains($this->directOrder->getRef(), $refs);
        self::assertNotContains($this->outsideOrder->getRef(), $refs, 'The list leaves it out.');

        $this->actAs($this->administrator());
        $crawler = $this->client->request('GET', '/admin/orders');
        $refs = $crawler->filter('[data-testid="bo-order-ref-link"]')->each(static fn (Crawler $link): string => trim($link->text()));
        self::assertContains($this->outsideOrder->getRef(), $refs);
    }

    public function testTheSearchesNameNoCustomerOutOfThePortfolio(): void
    {
        $this->actAs($this->rep);

        $crawler = $this->client->request('GET', '/admin/search?search_term='.rawurlencode($this->word));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $customers = $crawler->filter('[data-testid="search-group-customers"]')->text();
        self::assertStringContainsString('In'.$this->word, $customers);
        self::assertStringNotContainsString('Out'.$this->word, $crawler->html(), 'The global search does not find a customer out of the portfolio.');

        // The picker of the effective prices of a product, a bounded search of customers.
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency());
        $this->client->request('GET', '/admin/products/effective-prices/panel?product_id='.$product->getId().'&effective_customer_q='.rawurlencode($this->word));
        $answer = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('In'.$this->word, $answer, 'The picker offers the customers of the portfolio.');
        self::assertStringNotContainsString('Out'.$this->word, $answer, 'And none of the others.');

        $this->actAs($this->administrator());
        $crawler = $this->client->request('GET', '/admin/search?search_term='.rawurlencode($this->word));
        self::assertStringContainsString('Out'.$this->word, $crawler->html());
    }

    public function testTheCountersOfTheDashboardAndTheSidebarFollowThePortfolio(): void
    {
        $this->actAs($this->administrator());
        $crawler = $this->client->request('GET', '/admin?period=today');
        $allOrders = (int) trim($crawler->filter('[data-testid="kpi-orders"] .h4')->text());
        $allNewCustomers = (int) trim($crawler->filter('[data-testid="kpi-new-customers"] .h4')->text());
        $allSidebar = $this->orderCountOfTheSidebar();

        $this->actAs($this->rep);
        $this->resetRequestCaches();
        $crawler = $this->client->request('GET', '/admin?period=today');

        self::assertSame(1, (int) trim($crawler->filter('[data-testid="kpi-orders"] .h4')->text()), 'Only the order of their customer is counted.');
        self::assertSame(2, (int) trim($crawler->filter('[data-testid="kpi-new-customers"] .h4')->text()), 'Only the customers of the portfolio are new customers.');
        self::assertSame(1, $this->orderCountOfTheSidebar(), 'The sidebar counts their orders only.');
        self::assertGreaterThan(1, $allOrders);
        self::assertGreaterThan(2, $allNewCustomers);
        self::assertGreaterThan(1, $allSidebar);
    }

    public function testTheQuotesOfACustomerOutOfThePortfolioDoNotExist(): void
    {
        $mine = $this->aQuote($this->direct);
        $theirs = $this->aQuote($this->outside);
        $this->actAs($this->rep);

        $crawler = $this->client->request('GET', '/admin/quotes');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $page = $crawler->html();
        self::assertStringContainsString((string) $mine->getRef(), $page);
        self::assertStringNotContainsString((string) $theirs->getRef(), $page, 'The list leaves it out.');

        $this->client->request('GET', '/admin/quotes/'.$mine->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        foreach (['/admin/quotes/'.$theirs->getId(), '/admin/quotes/'.$theirs->getId().'/edit'] as $url) {
            $this->client->request('GET', $url);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $url);
        }

        $this->client->request('POST', '/admin/quotes/'.$theirs->getId().'/extend', ['_token' => $this->sessionToken()]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'A write on it answers as a missing quote.');
    }

    public function testTheSalesRepColumnAndFilterOfTheCustomerList(): void
    {
        $second = $this->salesRep('Other'.$this->word);
        $this->portfolios->assignCustomers((int) $second->getId(), [(int) $this->outside->getId(), (int) $this->direct->getId()]);
        $this->actAs($this->administrator());

        // A first request writes what the shop remembers across requests; the second one is measured.
        $this->client->request('GET', '/admin/customers?q='.$this->word);
        $statements = $this->recordSqlQueries(function (): void {
            $this->client->request('GET', '/admin/customers?q='.$this->word);
        });
        $crawler = $this->client->getCrawler();
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, array_filter($statements, static fn (string $statement): bool => str_contains($statement, 'UNION SELECT p.admin_id, c.id')), 'The representatives of the whole page are read by one query.');

        $reps = [];
        $crawler->filter('tbody tr')->each(static function (Crawler $row) use (&$reps): void {
            $ref = trim($row->filter('[data-testid="bo-customer-ref-link"]')->text(''));
            $cell = $row->filter('[data-testid="bo-customer-sales-reps"]');
            $reps[$ref] = $cell->count() > 0 ? trim($cell->text()) : '';
        });
        $rep = $this->rep->getFirstname().' '.$this->rep->getLastname();
        $otherName = $second->getFirstname().' '.$second->getLastname();
        self::assertCount(3, $reps);
        self::assertSame($otherName.', '.$rep, $reps[(string) $this->direct->getRef()] ?? null, 'Assigned directly to both.');
        self::assertSame($rep, $reps[(string) $this->viaGroup->getRef()] ?? null, 'Reached through the customer group.');
        self::assertSame($otherName, $reps[(string) $this->outside->getRef()] ?? null);

        $crawler = $this->client->request('GET', '/admin/customers?q='.$this->word.'&sales_rep_ids[]='.$this->rep->getId());
        self::assertSame('2', trim($crawler->filter('[data-testid="customers-count"]')->text()), 'The filter keeps the portfolio of the chosen representative.');
        self::assertStringNotContainsString('Out'.$this->word, $crawler->html());
        self::assertCount(1, $crawler->filter('[data-testid="customer-active-chip-sales_rep_ids"]'));
        self::assertCount(1, $crawler->filter('[data-testid="customer-filter-sales-rep-'.$this->rep->getId().'"][checked]'));

        $crawler = $this->client->request('GET', '/admin/customers?q='.$this->word.'&sales_rep_ids[]='.$second->getId());
        self::assertSame('2', trim($crawler->filter('[data-testid="customers-count"]')->text()));
        self::assertStringContainsString('Out'.$this->word, $crawler->html());

        $crawler = $this->client->request('GET', '/admin/customers?q='.$this->word.'&sales_rep_ids[]='.$this->administrator()->getId());
        self::assertSame('0', trim($crawler->filter('[data-testid="customers-count"]')->text()), 'An administrator who is not a representative has no portfolio.');
    }

    public function testTheRepresentativeFilterNeverWidensTheirOwnPortfolio(): void
    {
        $other = $this->salesRep('Other'.$this->word);
        $this->portfolios->assignCustomers((int) $other->getId(), [(int) $this->outside->getId()]);
        $this->actAs($this->rep);

        $crawler = $this->client->request('GET', '/admin/customers?q='.$this->word.'&sales_rep_ids[]='.$other->getId());

        self::assertSame('0', trim($crawler->filter('[data-testid="customers-count"]')->text()));
        self::assertStringNotContainsString('Out'.$this->word, $crawler->html());
    }

    public function testTheApprovalRequestsOfACustomerOutOfThePortfolioDoNotExist(): void
    {
        $companies = $this->getService(CompanyFacade::class);
        $company = $companies->create(new CompanyData(name: 'Co'.$this->word));
        $mine = $this->approvalOf($this->direct, $company);
        $theirs = $this->approvalOf($this->outside, $company);
        $this->actAs($this->rep);

        $crawler = $this->client->request('GET', '/admin/order-approvals');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('1', trim($crawler->filter('[data-testid="customers-count"], [data-testid="approvals-count"]')->first()->text('1')));
        self::assertStringContainsString('In'.$this->word, $crawler->html());
        self::assertStringNotContainsString('Out'.$this->word, $crawler->html());

        $this->client->request('GET', '/admin/order-approvals/'.$mine->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/admin/order-approvals/'.$theirs->getId());
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', '/admin/order-approvals/'.$theirs->getId().'/accept', ['_token' => $this->sessionToken()]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testTheCustomerSalesReportLeavesOutTheCustomersOutOfThePortfolio(): void
    {
        $this->actAs($this->rep);
        $this->client->request('GET', '/admin/reports/sales/customer?period=30days&scope=all');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('In'.$this->word, $page);
        self::assertStringNotContainsString('Out'.$this->word, $page);

        $this->actAs($this->administrator());
        $this->client->request('GET', '/admin/reports/sales/customer?period=30days&scope=all');
        self::assertStringContainsString('Out'.$this->word, (string) $this->client->getResponse()->getContent(), 'The cache of the report is kept per portfolio.');
    }

    public function testTheScheduledReportsAreNotOfferedToARepresentative(): void
    {
        $this->actAs($this->rep);
        $this->client->request('GET', '/admin/scheduled-reports');

        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'A scheduled report runs with no administrator: no portfolio would bound it.');

        $crawler = $this->client->request('GET', '/admin/customers');
        self::assertCount(0, $crawler->filter('[data-testid="bo-nav-scheduled-reports"]'), 'Nor in the menu.');
    }

    /**
     * The funnel counts the carts of the whole shop, most of them anonymous: no portfolio narrows it.
     */
    public function testTheConversionFunnelIsHiddenFromARepresentative(): void
    {
        $funnel = ExportQuery::create()->findOneByRef('thelia.export.conversion_funnel') ?? self::fail('The core has no conversion funnel export.');

        $this->actAs($this->rep);
        $this->client->request('GET', '/admin/reports/conversion');
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'The screen does not exist.');
        $crawler = $this->client->request('GET', '/admin/export');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="bo-nav-reports"] a[href$="/admin/reports/conversion"]'), 'Not in the menu.');
        self::assertCount(0, $crawler->filter('a[href$="/admin/export/'.$funnel->getId().'"]'), 'Not among the exports.');
        $this->client->request('GET', '/admin/export/'.$funnel->getId());
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'Its export does not exist.');

        $this->actAs($this->administrator());
        $this->client->request('GET', '/admin/reports/conversion');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'An administrator who is not marked keeps it.');
        $crawler = $this->client->request('GET', '/admin/export');
        self::assertCount(1, $crawler->filter('[data-testid="bo-nav-reports"] a[href$="/admin/reports/conversion"]'));
        self::assertGreaterThan(0, $crawler->filter('a[href$="/admin/export/'.$funnel->getId().'"]')->count());
    }

    public function testARepresentativeAssignsTradeTermsInTheirPortfolioOnlyAndKeepsTheBuyerTheyCreate(): void
    {
        $terms = new TradeTerms();
        $terms->setCode('rep-'.strtolower($this->word));
        $terms->setLocale('en_US')->setTitle($this->word);
        $terms->save($this->getPropelConnection());
        $company = $this->getService(CompanyFacade::class)->create(new CompanyData(name: 'Buyers '.$this->word));

        $rep = $this->factory->restrictedAdmin([
            AdminResources::CUSTOMER => [AccessManager::VIEW, AccessManager::UPDATE, AccessManager::CREATE],
            AdminResources::COMPANY => [AccessManager::VIEW, AccessManager::UPDATE],
            AdminResources::CUSTOMER_CREDIT => [AccessManager::VIEW, AccessManager::UPDATE],
            AdminResources::ORDER => [AccessManager::VIEW],
        ]);
        $rep->eraseCredentials();
        $this->portfolios->markSalesRep((int) $rep->getId(), true);
        $rep->setIsSalesRep(1);
        $this->actAs($rep);
        $token = $this->sessionToken();

        $this->client->request('POST', '/admin/configuration/trade-terms/'.$terms->getId().'/assignments/customers/add', ['_token' => $token, 'customer_id' => $this->outside->getId()]);
        self::assertSame(0, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($terms->getId())->count(), 'A customer out of the portfolio takes no terms from the representative.');

        $email = strtolower($this->word).'@buyers.test';
        $this->client->request('POST', '/admin/companies/'.$company->getId().'/buyers/create', ['_token' => $token, 'firstname' => 'Nina', 'lastname' => 'New', 'email' => $email, 'role_code' => 'approver']);
        $created = CustomerQuery::create()->findOneByEmail($email);
        self::assertNotNull($created);
        $this->getService(PortfolioResolver::class)->reset();
        $this->client->request('GET', '/admin/customer/update?customer_id='.$created->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The representative reaches the buyer they created.');
    }

    private function approvalOf(Customer $buyer, Company $company): OrderApprovalRequest
    {
        $address = json_encode(['firstname' => 'Sheila', 'lastname' => 'Sheet', 'address1' => '1 Sheet street', 'zipcode' => '75001', 'city' => 'Paris', 'country_id' => $this->factory->country()->getId()], \JSON_THROW_ON_ERROR);
        $request = (new OrderApprovalRequest())
            ->setCompanyId($company->getId())
            ->setCustomerId($buyer->getId())
            ->setStatus(OrderApprovalStatus::Pending->value)
            ->setTriggerReasons(json_encode([['code' => 'company-order-limit-exceeded', 'message' => 'Over the limit', 'details' => []]], \JSON_THROW_ON_ERROR))
            ->setCurrencyId(Currency::getDefaultCurrency()->getId())
            ->setTotalAmount('300.000000')
            ->setTotalAmountDefaultCurrency('300.000000')
            ->setDeliveryAddress($address)
            ->setInvoiceAddress($address)
            ->setExpiresAt(new \DateTimeImmutable('+7 days'));
        $request->save($this->getPropelConnection());

        return $request;
    }

    private function salesRep(string $lastname): Admin
    {
        $admin = $this->factory->restrictedAdmin([
            AdminResources::CUSTOMER => [AccessManager::VIEW, AccessManager::UPDATE, AccessManager::DELETE],
            AdminResources::ORDER => [AccessManager::VIEW, AccessManager::UPDATE],
            AdminResources::QUOTE => [AccessManager::VIEW, AccessManager::UPDATE, AccessManager::CREATE],
            AdminResources::PRICING => [AccessManager::VIEW],
            AdminResources::PRODUCT => [AccessManager::VIEW],
            'admin.search' => [AccessManager::VIEW],
            AdminResources::HOME => [AccessManager::VIEW],
            AdminResources::EXPORT => [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE],
            AdminResources::CUSTOMER_CREDIT => [AccessManager::VIEW],
        ], ['firstname' => $lastname, 'lastname' => $lastname]);
        $admin->eraseCredentials();
        $this->portfolios->markSalesRep((int) $admin->getId(), true);
        // The object of the session is the one the test holds: it carries the marker too.
        $admin->setIsSalesRep(1);

        return $admin;
    }

    /**
     * An administrator with the same rights, who is not a sales representative.
     */
    private function administrator(): Admin
    {
        $admin = $this->factory->restrictedAdmin([
            AdminResources::CUSTOMER => [AccessManager::VIEW, AccessManager::UPDATE],
            AdminResources::ORDER => [AccessManager::VIEW, AccessManager::UPDATE],
            AdminResources::QUOTE => [AccessManager::VIEW],
            AdminResources::PRICING => [AccessManager::VIEW],
            AdminResources::PRODUCT => [AccessManager::VIEW],
            'admin.search' => [AccessManager::VIEW],
            AdminResources::HOME => [AccessManager::VIEW],
            AdminResources::EXPORT => [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE],
            AdminResources::CUSTOMER_CREDIT => [AccessManager::VIEW],
        ]);
        $admin->eraseCredentials();

        return $admin;
    }

    private function actAs(Admin $admin): void
    {
        $this->injector->setAdmin($admin);
    }

    /**
     * The test kernel serves every request of the test: what a service remembers for one
     * administrator is forgotten before the next one.
     */
    private function resetRequestCaches(): void
    {
        $this->getService('twig')->getExtension(\BackOfficeDefaultTwigBundle\Twig\SidebarCountersExtension::class)->reset();
        $this->getService(PortfolioResolver::class)->reset();
    }

    private function orderCountOfTheSidebar(): int
    {
        return (int) $this->client->getCrawler()->filter('[data-testid="bo-nav-order-count-total"]')->text('0');
    }

    private function sessionToken(): string
    {
        $html = (string) $this->client->request('GET', '/admin/orders')->html();
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches), 'The page renders the back-office token.');

        return $matches[1];
    }
}
