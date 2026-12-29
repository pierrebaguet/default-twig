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

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Company\DTO\CompanyData;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ExportQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\Customer;
use Thelia\Model\Order;
use Thelia\Model\OrderSettlement;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The due payments screen: the orders still to be settled by age, filtered by customer, company and
 * lateness, counted and added up by the database a page at a time.
 */
final class DuePaymentsBackOfficeTest extends WebIntegrationTestCase
{
    private const URL = '/admin/credit/due-payments';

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

    public function testTheOrdersStillDueAreListedOldestFirstAndTheOthersAreLeftOut(): void
    {
        $customer = $this->customer();
        $recent = $this->order($customer, '100', '-5 days');
        $old = $this->order($customer, '200', '-100 days');
        $notInvoiced = $this->order($customer, '300', null);
        $settled = $this->order($customer, '50', '-10 days');
        $this->settle($settled, '50');
        $cancelled = $this->order($customer, '70', '-10 days');
        $cancelled->setStatusId(OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_CANCELED)->getId())->save($this->getPropelConnection());
        $unflagged = $this->order($customer, '80', '-10 days');
        $unflagged->setOutstanding(0)->save($this->getPropelConnection());

        $crawler = $this->client->request('GET', self::URL.'?customer_id='.$customer->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $ids = $crawler->filter('tr[data-testid^="due-payment-"]')->each(static fn ($row): string => (string) $row->attr('data-testid'));
        self::assertSame([
            'due-payment-'.$old->getId(),
            'due-payment-'.$recent->getId(),
            'due-payment-'.$notInvoiced->getId(),
        ], $ids, 'The oldest due date comes first, an order not invoiced last; settled, cancelled and unflagged orders are not due.');
        self::assertSame('100', $crawler->filter('[data-testid="due-payment-'.$old->getId().'"] [data-testid="due-payment-late"]')->text() ?: '', 'The days late are counted from the due date.');
        self::assertSame('60000', $this->digits($crawler->filter('[data-testid="due-payments-remaining"]')->text()), 'The sum of what is due, to the cent.');
        self::assertStringContainsString('3 order(s)', $crawler->filter('[data-testid="due-payments-summary"]')->text());
    }

    public function testAnAdministratorRestrictedToSaleUnitsSeesTheOrdersOfTheirUnitsOnly(): void
    {
        $mine = $this->factory->saleUnit();
        $customer = $this->customer();
        $reached = $this->order($customer, '100', '-5 days');
        $reached->setSaleUnitId($mine->getId())->save($this->getPropelConnection());
        $this->order($customer, '200', '-5 days')->setSaleUnitId($this->factory->saleUnit()->getId())->save($this->getPropelConnection());
        $this->order($customer, '300', '-5 days');
        $admin = $this->factory->restrictedAdmin([AdminResources::CUSTOMER_CREDIT => [AccessManager::VIEW]]);
        $this->factory->adminSaleUnit($admin, $mine);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $crawler = $this->client->request('GET', self::URL);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(['due-payment-'.$reached->getId()], $crawler->filter('tr[data-testid^="due-payment-"]')->each(static fn ($row): string => (string) $row->attr('data-testid')));
        self::assertSame('10000', $this->digits($crawler->filter('[data-testid="due-payments-remaining"]')->text()));
    }

    public function testTheFiltersNarrowTheCustomerTheCompanyAndTheLateness(): void
    {
        $first = $this->customer('Alba', 'Quillfeather');
        $second = $this->customer('Boris', 'Quillfeather');
        $company = $this->getService(CompanyFacade::class)->create(new CompanyData(name: 'Quillfeather Trading'));
        $a = $this->order($first, '10', '-100 days');
        $b = $this->order($second, '20', '-40 days');
        $b->setCompanyId($company->getId())->save($this->getPropelConnection());
        $c = $this->order($second, '30', '-3 days');
        $visible = static fn ($crawler): array => $crawler->filter('tr[data-testid^="due-payment-"]')->each(static fn ($row): string => (string) $row->attr('data-testid'));

        $crawler = $this->client->request('GET', self::URL.'?customer_id='.$second->getId());
        self::assertEqualsCanonicalizing(['due-payment-'.$b->getId(), 'due-payment-'.$c->getId()], $visible($crawler), 'The customer filter.');

        $crawler = $this->client->request('GET', self::URL.'?company_id='.$company->getId());
        self::assertSame(['due-payment-'.$b->getId()], $visible($crawler), 'The company filter keeps the orders placed for the company.');
        self::assertSame('2000', $this->digits($crawler->filter('[data-testid="due-payments-remaining"]')->text()));

        $crawler = $this->client->request('GET', self::URL.'?customer_id='.$second->getId().'&bracket=31_60');
        self::assertSame(['due-payment-'.$b->getId()], $visible($crawler), 'The lateness filter keeps the bracket of the days late.');

        $crawler = $this->client->request('GET', self::URL.'?bracket=over_90&customer_id='.$first->getId());
        self::assertSame(['due-payment-'.$a->getId()], $visible($crawler));

        $crawler = $this->client->request('GET', self::URL.'?bracket=not_due&customer_id='.$first->getId());
        self::assertSame([], $visible($crawler));
        self::assertCount(1, $crawler->filter('[data-testid="due-payments-empty"]'));

        $crawler = $this->client->request('GET', self::URL.'?customer_search=Quillfeather');
        self::assertCount(1, $crawler->filter('[data-testid="due-payments-customer-pick-'.$first->getId().'"]'), 'A customer is found by a bounded search and picked as the filter.');
        self::assertCount(1, $crawler->filter('[data-testid="due-payments-customer-pick-'.$second->getId().'"]'));
        $crawler = $this->client->request('GET', self::URL.'?company_search=Quillfeather');
        self::assertCount(1, $crawler->filter('[data-testid="due-payments-company-pick-'.$company->getId().'"]'));
        $crawler = $this->client->request('GET', self::URL.'?customer_search=Qu');
        self::assertCount(0, $crawler->filter('[data-testid="due-payments-customer-results"]'), 'A term that is too short finds nothing.');
    }

    public function testTheExportOfTheScreenListsTheOrdersTheScreenLists(): void
    {
        $first = $this->customer('Alba', 'Quillfeather');
        $second = $this->customer('Boris', 'Quillfeather');
        $company = $this->getService(CompanyFacade::class)->create(new CompanyData(name: 'Quillfeather Trading'));
        $a = $this->order($first, '10.10', '-100 days');
        $b = $this->order($second, '20.20', '-40 days');
        $b->setCompanyId($company->getId())->save($this->getPropelConnection());
        $c = $this->order($second, '30.30', '-3 days');
        $this->settle($c, '0.30');
        $figures = [$a->getId() => ['10.10', '10.10'], $b->getId() => ['20.20', '20.20'], $c->getId() => ['30.30', '30.00']];

        foreach ([
            'customer' => ['?customer_id='.$second->getId(), [$b, $c]],
            'company' => ['?company_id='.$company->getId(), [$b]],
            'customer and bracket' => ['?customer_id='.$second->getId().'&bracket=31_60', [$b]],
            'bracket' => ['?bracket=over_90', [$a]],
            'a bracket that matches nothing' => ['?customer_id='.$first->getId().'&bracket=not_due', []],
        ] as $case => [$query, $expected]) {
            $screen = $this->client->request('GET', self::URL.$query);
            $onScreen = $screen->filter('tr[data-testid^="due-payment-"]')->each(static fn ($row): string => (string) $row->attr('data-testid'));
            self::assertEqualsCanonicalizing(array_map(static fn (Order $order): string => 'due-payment-'.$order->getId(), $expected), $onScreen, $case.': the screen.');

            $exported = $this->exportedFrom($screen->filter('[data-testid="due-payments-export"]')->link()->getUri());

            self::assertEqualsCanonicalizing(array_map(static fn (Order $order): string => $order->getRef(), $expected), array_column($exported, 'order_ref'), $case.': the export lists the orders of the screen.');
            foreach ($exported as $line) {
                $order = array_values(array_filter($expected, static fn (Order $candidate): bool => $candidate->getRef() === $line['order_ref']))[0];
                self::assertSame($order->getDueDate('Y-m-d'), $line['due_date'], $case.': the due date.');
                self::assertSame($figures[$order->getId()], [$line['total'], $line['balance']], $case.': the total and the balance.');
            }
        }

        $unfiltered = $this->exportedFrom($this->client->request('GET', self::URL)->filter('[data-testid="due-payments-export"]')->link()->getUri());
        self::assertGreaterThanOrEqual(3, \count($unfiltered), 'Opened without a filter, the export keeps listing every order still due.');
        self::assertEqualsCanonicalizing([$a->getRef(), $b->getRef(), $c->getRef()], array_values(array_intersect(array_column($unfiltered, 'order_ref'), [$a->getRef(), $b->getRef(), $c->getRef()])));
    }

    public function testAnExportOtherThanTheDuePaymentsCarriesNoFilter(): void
    {
        $orders = ExportQuery::create()->findOneByRef('thelia.export.orders') ?? self::fail('The orders export is missing.');

        $crawler = $this->client->request('GET', '/admin/export/'.$orders->getId().'?filters[customer_id]=1');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="export-filters"]'));
        self::assertCount(0, $crawler->filter('input[name^="filters"]'));
    }

    /**
     * Opens the export from the link of the screen, launches it as the form posts it, and reads the file served.
     *
     * @return list<array<string, string>>
     */
    private function exportedFrom(string $link): array
    {
        $form = $this->client->request('GET', $link);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', (string) $form->html(), $matches));
        $fields = ['_token' => $matches[1], 'serializer' => 'thelia.csv', 'language' => (string) LangQuery::create()->findOneByByDefault(1)->getId()];
        foreach ($form->filter('input[name^="filters["]') as $input) {
            parse_str($input->getAttribute('name').'='.$input->getAttribute('value'), $filter);
            $fields = array_merge_recursive($fields, $filter);
        }

        $this->client->request('POST', $form->filter('form[data-testid="export-form"]')->attr('action'), $fields);
        $response = $this->client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response, 'The file is served: '.$response->getStatusCode());

        $handle = fopen($response->getFile()->getPathname(), 'r');
        $headers = fgetcsv($handle, null, ',', '"', '');
        $lines = [];
        while (false !== ($row = fgetcsv($handle, null, ',', '"', ''))) {
            $lines[] = array_combine($headers, $row);
        }
        fclose($handle);

        return $lines;
    }

    public function testTheListIsPaginatedAndTheSumCoversEveryPage(): void
    {
        $customer = $this->customer();
        foreach (range(1, 26) as $price) {
            $this->order($customer, (string) $price, '-'.$price.' days');
        }
        $url = self::URL.'?customer_id='.$customer->getId();

        $first = $this->client->request('GET', $url);
        self::assertCount(25, $first->filter('tr[data-testid^="due-payment-"]'));
        self::assertStringContainsString('26 order(s)', $first->filter('[data-testid="due-payments-summary"]')->text(), 'The count is the one of the whole selection.');
        self::assertSame('35100', $this->digits($first->filter('[data-testid="due-payments-remaining"]')->text()), 'The sum is the one of the whole selection: 1 to 26.');
        self::assertCount(1, $first->filter('[data-testid="due-payments-pagination"]'));

        $second = $this->client->request('GET', $url.'&page=2');
        self::assertCount(1, $second->filter('tr[data-testid^="due-payment-"]'));
        self::assertSame('35100', $this->digits($second->filter('[data-testid="due-payments-remaining"]')->text()));
    }

    public function testTheScreenIsOnlyOpenToTheCreditRightAndTheMenuFollowsIt(): void
    {
        $nobody = $this->factory->restrictedAdmin([AdminResources::CUSTOMER => [AccessManager::VIEW], AdminResources::COMPANY => [AccessManager::VIEW], AdminResources::ORDER => [AccessManager::VIEW]]);
        $nobody->eraseCredentials();
        $this->injector->setAdmin($nobody);
        $this->client->request('GET', self::URL);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $crawler = $this->client->request('GET', '/admin/customers');
        self::assertCount(0, $crawler->filter('[data-testid="bo-nav-customer-due-payments"]'), 'The menu does not offer what the administrator may not open.');

        $viewer = $this->factory->restrictedAdmin([AdminResources::CUSTOMER_CREDIT => [AccessManager::VIEW], AdminResources::CUSTOMER => [AccessManager::VIEW]]);
        $viewer->eraseCredentials();
        $this->injector->setAdmin($viewer);
        $crawler = $this->client->request('GET', self::URL);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="bo-nav-customer-due-payments"]'));

        $creditOnly = $this->factory->restrictedAdmin([AdminResources::CUSTOMER_CREDIT => [AccessManager::VIEW]]);
        $creditOnly->eraseCredentials();
        $this->injector->setAdmin($creditOnly);
        $crawler = $this->client->request('GET', self::URL.'?customer_search=Quill');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="due-payments-customer-search"]'), 'The customers are searched only for an administrator who may view them.');
    }

    private function digits(string $shown): string
    {
        return preg_replace('/\D/u', '', $shown) ?? '';
    }

    private function customer(string $firstname = 'John', string $lastname = 'Doe'): Customer
    {
        $customer = $this->factory->customer($this->factory->customerTitle(), ['firstname' => $firstname, 'lastname' => $lastname]);
        $customer->setEnable(1)->save($this->getPropelConnection());

        return $customer;
    }

    private function order(Customer $customer, string $price, ?string $due): Order
    {
        $order = $this->factory->order($customer);
        $this->factory->orderProduct($order, ['price' => $price, 'promoPrice' => $price]);
        $order->setOutstanding(1)->setDueDate(null === $due ? null : new \DateTimeImmutable($due))->save($this->getPropelConnection());

        return $order;
    }

    private function settle(Order $order, string $amount): void
    {
        (new OrderSettlement())
            ->setOrderId($order->getId())->setAmount($amount)->setCurrencyId($order->getCurrencyId())
            ->setPaidAt(new \DateTimeImmutable('2026-06-01'))->setMethod('transfer')->setAdminId(1)->setAdminLogin('admin')
            ->save($this->getPropelConnection());
    }
}
