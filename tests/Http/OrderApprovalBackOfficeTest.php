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
use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Company\DTO\CompanyData;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalView;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\Company;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestEvent;
use Thelia\Model\OrderApprovalRequestEventQuery;
use Thelia\Model\OrderApprovalRequestItem;
use Thelia\Model\ProductPriceQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The order approval screens of the back office: the list and its filters, the sheet of a request
 * with its frozen lines, its gaps and its history, and what the merchant does on it, with the
 * rights, the token and the trace it leaves.
 */
final class OrderApprovalBackOfficeTest extends WebIntegrationTestCase
{
    private const LIST_URL = '/admin/order-approvals';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private CompanyFacade $companies;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $admin = $this->factory->admin(['firstname' => 'Ada', 'lastname' => 'Lovelace']);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $this->companies = $this->getService(CompanyFacade::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheListExplainsWhatAnApprovalIsWhenThereIsNone(): void
    {
        if (0 !== \Thelia\Model\OrderApprovalRequestQuery::create()->count()) {
            self::markTestSkipped('The test database already holds approval requests.');
        }

        $crawler = $this->client->request('GET', self::LIST_URL);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="order-approvals-empty"]'), 'An empty shop explains the screen instead of showing an empty table.');
    }

    public function testTheListIsFilteredByStateCompanyAndBuyer(): void
    {
        $acme = $this->company('Acme Approvals');
        $globex = $this->company('Globex Approvals');
        $alice = $this->buyer($acme, 'Alice', 'Alpha');
        $bob = $this->buyer($globex, 'Bob', 'Beta');
        $pending = $this->request($acme, $alice);
        $rejected = $this->request($globex, $bob, ['status' => OrderApprovalStatus::Rejected->value]);

        $crawler = $this->client->request('GET', self::LIST_URL);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $table = $crawler->filter('table')->text();
        self::assertStringContainsString('Acme Approvals', $table);
        self::assertStringContainsString('Globex Approvals', $table);

        $table = $this->client->request('GET', self::LIST_URL.'?status=pending&company_id='.$acme->getId())->filter('table')->text();
        self::assertStringContainsString('Acme Approvals', $table);
        self::assertStringNotContainsString('Globex Approvals', $table, 'The company and the state filters leave the other requests out.');

        $table = $this->client->request('GET', self::LIST_URL.'?company_id='.$globex->getId())->filter('table')->text();
        self::assertStringContainsString('Globex Approvals', $table);
        self::assertStringNotContainsString('Acme Approvals', $table, 'The company filter alone leaves the other companies out.');

        $table = $this->client->request('GET', self::LIST_URL.'?status=rejected')->filter('table')->text();
        self::assertStringContainsString('Globex Approvals', $table);
        self::assertStringNotContainsString('Acme Approvals', $table, 'The state filter keeps the rejected requests only.');

        $table = $this->client->request('GET', self::LIST_URL.'?requester_id='.$alice->getId())->filter('table')->text();
        self::assertStringContainsString('Alice Alpha', $table);
        self::assertStringNotContainsString('Bob Beta', $table, 'The buyer filter leaves the other buyers out.');

        $crawler = $this->client->request('GET', self::LIST_URL.'?status=pending&company_id='.$acme->getId());
        self::assertCount(1, $crawler->filter('a[href$="'.self::LIST_URL.'/'.$pending->getId().'"]'));
        self::assertCount(0, $crawler->filter('a[href$="'.self::LIST_URL.'/'.$rejected->getId().'"]'));
    }

    public function testTheListIsPagedByTwentyRequests(): void
    {
        $company = $this->company('Paged Approvals');
        $buyer = $this->buyer($company, 'Paula', 'Pager');
        for ($i = 0; $i < 21; ++$i) {
            $this->request($company, $buyer);
        }

        $crawler = $this->client->request('GET', self::LIST_URL.'?company_id='.$company->getId());
        self::assertCount(20, $crawler->filter('table tbody tr[data-row-id]'));
        self::assertCount(1, $crawler->filter('[data-testid="order-approvals-pagination"]'));

        $crawler = $this->client->request('GET', self::LIST_URL.'?company_id='.$company->getId().'&page=2');
        self::assertCount(1, $crawler->filter('table tbody tr[data-row-id]'), 'The second page holds the last request.');
    }

    public function testTheMenuCountsTheRequestsWaitingForADecision(): void
    {
        $company = $this->company('Counted Approvals');
        $buyer = $this->buyer($company, 'Carl', 'Counter');
        $before = (int) $this->client->request('GET', self::LIST_URL)->filter('[data-testid="bo-nav-order-approvals-count"]')->text();

        $this->request($company, $buyer);
        $this->request($company, $buyer);
        $this->request($company, $buyer, ['status' => OrderApprovalStatus::Accepted->value]);
        $this->request($company, $buyer, ['expiresAt' => new \DateTimeImmutable('-1 day')]);

        $crawler = $this->client->request('GET', self::LIST_URL);
        self::assertSame($before + 2, (int) $crawler->filter('[data-testid="bo-nav-order-approvals-count"]')->text(), 'Only the requests still waiting are counted.');
    }

    public function testTheSheetShowsTheFrozenLinesTheirGapsTheAddressesAndTheHistory(): void
    {
        $company = $this->company('Sheet Approvals');
        $buyer = $this->buyer($company, 'Sheila', 'Sheet');
        $request = $this->request($company, $buyer, ['comment' => 'Please hurry']);
        $available = $this->line($request, '100.000000', '120.000000');
        $gone = $this->line($request, '50.000000', null);
        $this->event($request, 'created', 'customer', 'Sheila Sheet');
        $this->event($request, 'commented', 'customer', 'Sheila Sheet', 'Please hurry');

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$request->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Over the limit of the buyer', $crawler->filter('[data-testid="order-approval-reasons"]')->text(), 'The trigger is shown.');
        self::assertStringContainsString('Please hurry', $crawler->filter('[data-testid="order-approval-buyer-comment"]')->text());
        self::assertStringContainsString('Sheet street', $crawler->filter('[data-testid="order-approval-delivery-address"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="order-approval-invoice-address"]'));
        self::assertStringContainsString('20', $crawler->filter('[data-testid="order-approval-line-gap-'.$available->getId().'"]')->text(), 'The gap between the frozen price and the price of today is shown.');
        self::assertStringContainsString('Available', $crawler->filter('[data-testid="order-approval-line-availability-'.$available->getId().'"]')->text());
        self::assertStringContainsString('Product deleted', $crawler->filter('[data-testid="order-approval-line-availability-'.$gone->getId().'"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="order-approval-unavailable"]'), 'The lines that block the acceptance are named before the decision.');
        self::assertCount(2, $crawler->filter('[data-testid="order-approval-history"] tbody tr'));
    }

    public function testTheSheetShowsTheDiscountAndTheDeliveryTheBuyerPays(): void
    {
        if (!property_exists(OrderApprovalView::class, 'deliveryAmount')) {
            self::markTestSkipped('This core does not say what the buyer pays of the delivery.');
        }

        $company = $this->company('Amount Approvals');
        $request = $this->request($company, $this->buyer($company, 'Amy', 'Amount'));
        $this->line($request, '100.000000', '100.000000');
        $request->setDiscount('5.000000')->setPostage('12.000000')->save($this->getPropelConnection());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$request->getId());

        self::assertStringContainsString('5.00', $crawler->filter('[data-testid="order-approval-discount"]')->text());
        self::assertStringContainsString('12.00', $crawler->filter('[data-testid="order-approval-delivery-amount"]')->text());
    }

    public function testTheDecisionOfTheMerchantIsWrittenAsTheirsInTheHistoryAndTheJournal(): void
    {
        [$request] = $this->decidableRequest('Accepted');
        $token = $this->sheetToken($request);

        $this->client->request('POST', self::LIST_URL.'/'.$request->getId().'/accept', ['_token' => $token, 'comment' => 'Agreed by phone']);

        self::assertTrue($this->client->getResponse()->isRedirect(self::LIST_URL.'/'.$request->getId()));
        $request->reload();
        self::assertSame(OrderApprovalStatus::Accepted->value, $request->getStatus());
        self::assertNotNull($request->getDecidedByAdminId(), 'The decision is the administrator\'s.');
        self::assertNull($request->getDecidedByCustomerId(), 'It never passes for the decision of an approver of the company.');

        $event = OrderApprovalRequestEventQuery::create()->filterByOrderApprovalRequestId($request->getId())->filterByAction('accepted')->findOne();
        self::assertSame('admin', $event?->getActorType());
        self::assertSame('Ada Lovelace', $event?->getActorName());

        $log = AdminLogQuery::create()->filterByResource(AdminResources::ORDER)->filterByResourceId($request->getId())->findOne();
        self::assertNotNull($log, 'The decision is in the journal of the administration.');
        self::assertSame(AccessManager::UPDATE, $log->getAction());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$request->getId());
        self::assertSame('admin', $crawler->filter('[data-testid="order-approval-event-accepted"]')->attr('data-actor-type'), 'The history tells the shop from an approver.');
        self::assertCount(0, $crawler->filter('[data-testid="order-approval-accept-form"]'), 'A decided request offers no decision.');
    }

    public function testARefusalNeedsAReasonAndStoresItWithoutMarkup(): void
    {
        [$request] = $this->decidableRequest('Refused');
        $url = self::LIST_URL.'/'.$request->getId().'/reject';
        $token = $this->sheetToken($request);

        $this->client->request('POST', $url, ['_token' => $token, 'reason' => '  ']);
        self::assertSame(OrderApprovalStatus::Pending->value, $this->fresh($request)->getStatus(), 'A refusal without a reason is refused.');

        $this->client->request('POST', $url, ['_token' => $token, 'reason' => '<b>Too</b> expensive<script>alert(1)</script>']);
        $request->reload();
        self::assertSame(OrderApprovalStatus::Rejected->value, $request->getStatus());
        self::assertStringNotContainsString('<', (string) $request->getDecisionReason(), 'The reason shown back to the buyer holds no markup.');
        self::assertStringContainsString('Too expensive', (string) $request->getDecisionReason());
    }

    public function testARequestWithALineThatCannotBeOrderedAnymoreIsNotAccepted(): void
    {
        $company = $this->company('Unavailable Approvals');
        $request = $this->request($company, $this->buyer($company, 'Una', 'Vailable'));
        $this->line($request, '50.000000', null);
        $token = $this->sheetToken($request);

        $this->client->request('POST', self::LIST_URL.'/'.$request->getId().'/accept', ['_token' => $token]);

        self::assertSame(OrderApprovalStatus::Pending->value, $this->fresh($request)->getStatus());
        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$request->getId());
        self::assertStringContainsString('can no longer be ordered', $crawler->text(), 'The refusal of the core is shown to the merchant.');
    }

    public function testTheDelayIsExtendedAndARequestIsClosedWithItsReason(): void
    {
        $company = $this->company('Extended Approvals');
        $buyer = $this->buyer($company, 'Ed', 'Extended');
        $extended = $this->request($company, $buyer);
        $closed = $this->request($company, $buyer);
        $token = $this->sheetToken($extended);

        $this->client->request('POST', self::LIST_URL.'/'.$extended->getId().'/extend', ['_token' => $token, 'days' => '10']);
        self::assertGreaterThan(new \DateTimeImmutable('+16 days'), $this->fresh($extended)->getExpiresAt(), 'The delay runs from the current expiry.');
        self::assertCount(1, OrderApprovalRequestEventQuery::create()->filterByOrderApprovalRequestId($extended->getId())->filterByAction('extended')->find());
        $history = $this->client->request('GET', self::LIST_URL.'/'.$extended->getId())->filter('[data-testid="order-approval-event-extended"]')->text();
        self::assertStringNotContainsString($this->fresh($extended)->getExpiresAt()->format(\DATE_ATOM), $history, 'The new expiry is shown as a date, not as the stored ISO string.');

        $this->client->request('POST', self::LIST_URL.'/'.$closed->getId().'/close', ['_token' => $token, 'reason' => '']);
        self::assertSame(OrderApprovalStatus::Pending->value, $this->fresh($closed)->getStatus(), 'Closing a request needs a reason.');

        $this->client->request('POST', self::LIST_URL.'/'.$closed->getId().'/close', ['_token' => $token, 'reason' => 'Ordered by phone instead']);
        self::assertSame(OrderApprovalStatus::Cancelled->value, $this->fresh($closed)->getStatus());
        self::assertSame('Ordered by phone instead', $closed->getDecisionReason());
        self::assertNotNull($closed->getDecidedByAdminId());
        self::assertNotNull(AdminLogQuery::create()->filterByResource(AdminResources::ORDER)->filterByResourceId($closed->getId())->findOne());
    }

    public function testOnlyARequestStillPendingOffersToExtendItsDelay(): void
    {
        $company = $this->company('Expiry Approvals');
        $buyer = $this->buyer($company, 'Exa', 'Expiry');
        $late = $this->request($company, $buyer, ['expiresAt' => new \DateTimeImmutable('-1 day')]);
        $expired = $this->request($company, $buyer, ['status' => OrderApprovalStatus::Expired->value, 'expiresAt' => new \DateTimeImmutable('-1 day')]);

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$late->getId());
        self::assertCount(1, $crawler->filter('[data-testid="order-approval-extend-form"]'), 'A request past its deadline but not yet marked expired can still be extended.');

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$expired->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="order-approval-extend-form"]'), 'The core refuses to extend an expired request: the screen does not offer it.');
    }

    public function testNoActionIsTakenWithoutTheToken(): void
    {
        [$request] = $this->decidableRequest('Tokenless');

        foreach (['accept' => [], 'reject' => ['reason' => 'No'], 'extend' => ['days' => '5'], 'close' => ['reason' => 'No']] as $action => $fields) {
            $expiresAt = $this->fresh($request)->getExpiresAt('U');
            $this->client->request('POST', self::LIST_URL.'/'.$request->getId().'/'.$action, $fields + ['_token' => 'forged']);

            self::assertSame(OrderApprovalStatus::Pending->value, $this->fresh($request)->getStatus(), $action);
            self::assertSame($expiresAt, $request->getExpiresAt('U'), $action);
        }
    }

    public function testAnAdministratorWhoOnlyReadsTheOrdersCannotDecide(): void
    {
        [$request] = $this->decidableRequest('Readonly');
        $token = $this->sheetToken($request);

        $reader = $this->factory->restrictedAdmin([AdminResources::ORDER => [AccessManager::VIEW]]);
        $reader->eraseCredentials();
        $this->injector->setAdmin($reader);

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$request->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'Reading the orders is enough to read a request.');
        self::assertCount(0, $crawler->filter('[data-testid="order-approval-actions"]'), 'No decision is offered.');

        foreach (['accept' => [], 'reject' => ['reason' => 'No'], 'extend' => ['days' => '5'], 'close' => ['reason' => 'No']] as $action => $fields) {
            $this->client->request('POST', self::LIST_URL.'/'.$request->getId().'/'.$action, $fields + ['_token' => $token]);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $action);
        }

        $request->reload();
        self::assertSame(OrderApprovalStatus::Pending->value, $request->getStatus());
        self::assertNull($request->getDecidedByAdminId());
    }

    public function testAnAdministratorWithoutTheOrdersDoesNotSeeTheRequests(): void
    {
        [$request] = $this->decidableRequest('Forbidden');

        $nobody = $this->factory->restrictedAdmin([AdminResources::CUSTOMER => [AccessManager::VIEW]]);
        $nobody->eraseCredentials();
        $this->injector->setAdmin($nobody);

        $this->client->request('GET', self::LIST_URL);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', self::LIST_URL.'/'.$request->getId());
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testTheActionsAnsweredByAGetLandBackOnTheSheet(): void
    {
        [$request] = $this->decidableRequest('Getting');

        foreach (['accept', 'reject', 'extend', 'close'] as $action) {
            $this->client->request('GET', self::LIST_URL.'/'.$request->getId().'/'.$action);
            self::assertTrue($this->client->getResponse()->isRedirect(self::LIST_URL.'/'.$request->getId()), $action);
        }

        self::assertSame(OrderApprovalStatus::Pending->value, $this->fresh($request)->getStatus(), 'A GET never changes a request.');
    }

    /**
     * @return array{0: OrderApprovalRequest, 1: Customer}
     */
    private function decidableRequest(string $name): array
    {
        $company = $this->company($name.' Approvals');
        $buyer = $this->buyer($company, $name, 'Buyer');
        $request = $this->request($company, $buyer);
        $this->line($request, '100.000000', '100.000000');

        return [$request, $buyer];
    }

    private function fresh(OrderApprovalRequest $request): OrderApprovalRequest
    {
        $request->reload();

        return $request;
    }

    private function sheetToken(OrderApprovalRequest $request): string
    {
        $html = (string) $this->client->request('GET', self::LIST_URL.'/'.$request->getId())->html();
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches), 'The page renders the back-office token.');

        return $matches[1];
    }

    private function company(string $name): Company
    {
        return $this->companies->create(new CompanyData(name: $name));
    }

    private function buyer(Company $company, string $firstname, string $lastname): Customer
    {
        $customer = $this->factory->customer($this->factory->customerTitle(), ['firstname' => $firstname, 'lastname' => $lastname]);
        $customer->setEnable(1)->save($this->getPropelConnection());
        $this->companies->attach($company, $customer, 'buyer', null, null, null);

        return $customer;
    }

    /**
     * @param array{status?: string, comment?: string, expiresAt?: \DateTimeImmutable} $details
     */
    private function request(Company $company, Customer $buyer, array $details = []): OrderApprovalRequest
    {
        $address = json_encode([
            'firstname' => 'Sheila', 'lastname' => 'Sheet', 'address1' => '1 Sheet street', 'zipcode' => '75001', 'city' => 'Paris',
            'country_id' => $this->factory->country()->getId(),
        ], \JSON_THROW_ON_ERROR);

        $request = (new OrderApprovalRequest())
            ->setCompanyId($company->getId())
            ->setCustomerId($buyer->getId())
            ->setStatus($details['status'] ?? OrderApprovalStatus::Pending->value)
            ->setTriggerReasons(json_encode([['code' => 'company-order-limit-exceeded', 'message' => 'Over the limit of the buyer', 'details' => []]], \JSON_THROW_ON_ERROR))
            ->setBuyerComment($details['comment'] ?? null)
            ->setCurrencyId(Currency::getDefaultCurrency()->getId())
            ->setTotalAmount('300.000000')
            ->setTotalAmountDefaultCurrency('300.000000')
            ->setDeliveryAddress($address)
            ->setInvoiceAddress($address)
            ->setExpiresAt($details['expiresAt'] ?? new \DateTimeImmutable('+7 days'));
        $request->save($this->getPropelConnection());

        return $request;
    }

    /**
     * A frozen line. With a current price it names a real sale element of the catalog, priced
     * so; without one it names none, as a product deleted since.
     */
    private function line(OrderApprovalRequest $request, string $frozenPrice, ?string $currentPrice): OrderApprovalRequestItem
    {
        $item = (new OrderApprovalRequestItem())
            ->setOrderApprovalRequestId($request->getId())
            ->setTitle(null === $currentPrice ? 'Gone product' : 'Live product')
            ->setQuantity(1)
            ->setPrice($frozenPrice)
            ->setTaxedPrice($frozenPrice);

        if (null !== $currentPrice) {
            $currency = Currency::getDefaultCurrency();
            $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency);
            $pse = $product->getDefaultSaleElements();
            $pse->setQuantity(50)->save($this->getPropelConnection());
            $price = ProductPriceQuery::create()->filterByProductSaleElementsId($pse->getId())->filterByCurrencyId($currency->getId())->findOne();
            $price->setPrice($currentPrice)->setPromoPrice($currentPrice)->setFromDefaultCurrency(false)->save($this->getPropelConnection());
            $item->setProductId($product->getId())->setProductSaleElementsId($pse->getId());
        }

        $item->save($this->getPropelConnection());

        return $item;
    }

    private function event(OrderApprovalRequest $request, string $action, string $actorType, string $actorName, ?string $comment = null): void
    {
        (new OrderApprovalRequestEvent())
            ->setOrderApprovalRequestId($request->getId())
            ->setAction($action)
            ->setActorType($actorType)
            ->setActorName($actorName)
            ->setComment($comment)
            ->setCreatedAt(new \DateTimeImmutable())
            ->save($this->getPropelConnection());
    }
}
