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

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Customer\Service\CustomerAnonymizer;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\SalesRepPortfolioQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The "view the shop as this customer" button of the customer sheet: shown with the right and the
 * portfolio both, a shortcut to the signed entry link of the core, refused otherwise. And a customer
 * a sales representative creates joins their portfolio, so that the sheet they land on exists.
 */
final class CustomerImpersonationBackOfficeTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private SalesRepPortfolioService $portfolios;

    private Customer $mine;

    private Customer $outside;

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
        $title = $this->factory->customerTitle();
        $this->mine = $this->factory->customer($title);
        $this->outside = $this->factory->customer($title);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheButtonLeadsToTheSignedEntryLinkOfTheCore(): void
    {
        $this->actAs($this->salesRep(withTheRight: true));

        $crawler = $this->client->request('GET', '/admin/customer/update?customer_id='.(int) $this->mine->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="customer-impersonate-button"]'));
        self::assertCount(1, $crawler->filter('form[action$="/admin/customer/impersonate"]'), 'The confirmation posts to the back office.');

        $this->client->request('POST', '/admin/customer/impersonate', ['customer_id' => (int) $this->mine->getId(), '_token' => $this->token($crawler->html())]);

        $response = $this->client->getResponse();
        self::assertTrue($response->isRedirection());
        $location = (string) $response->headers->get('Location');
        self::assertStringContainsString('/impersonation/start?', $location);
        self::assertStringContainsString('_hash=', $location, 'The link is signed.');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $parameters);
        self::assertEqualsCanonicalizing(['_expiration', '_hash', 'token'], array_keys($parameters), 'The link names no customer.');
        self::assertNotSame((string) $this->mine->getId(), $parameters['token'], 'The token is not the id of the customer.');
    }

    public function testNoButtonAndARefusalWithoutTheRight(): void
    {
        $this->actAs($this->salesRep(withTheRight: false));

        $crawler = $this->client->request('GET', '/admin/customer/update?customer_id='.(int) $this->mine->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="customer-impersonate-button"]'));

        $this->client->request('POST', '/admin/customer/impersonate', ['customer_id' => (int) $this->mine->getId(), '_token' => $this->token($crawler->html())]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testNoButtonAndARefusalForAnAnonymizedCustomer(): void
    {
        $this->mine->setEmail(\sprintf('anonymous-%d@%s', $this->mine->getId(), CustomerAnonymizer::ANONYMIZED_EMAIL_DOMAIN))->save($this->getPropelConnection());
        $this->actAs($this->salesRep(withTheRight: true));

        $crawler = $this->client->request('GET', '/admin/customer/update?customer_id='.(int) $this->mine->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="customer-impersonate-button"]'));

        $this->client->request('POST', '/admin/customer/impersonate', ['customer_id' => (int) $this->mine->getId(), '_token' => $this->token($crawler->html())]);

        self::assertStringNotContainsString('/impersonation/start', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertCount(1, $this->client->followRedirect()->filter('[data-testid="bo-flash-error"]'));
    }

    public function testACustomerOutOfThePortfolioIsNotFound(): void
    {
        $this->actAs($this->salesRep(withTheRight: true));
        $crawler = $this->client->request('GET', '/admin/customer/update?customer_id='.(int) $this->mine->getId());

        $this->client->request('POST', '/admin/customer/impersonate', ['customer_id' => (int) $this->outside->getId(), '_token' => $this->token($crawler->html())]);

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testNothingStartsWithoutTheToken(): void
    {
        $this->actAs($this->salesRep(withTheRight: true));

        $this->client->request('POST', '/admin/customer/impersonate', ['customer_id' => (int) $this->mine->getId(), '_token' => 'forged']);

        self::assertStringNotContainsString('/impersonation/start', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testACustomerCreatedByARepresentativeJoinsTheirPortfolio(): void
    {
        $this->factory->country();
        $rep = $this->salesRep(withTheRight: true);
        $this->actAs($rep);

        $crawler = $this->client->request('GET', '/admin/customers');
        $values = $crawler->filter('form[action*="/admin/customer/create"]')->form()->getPhpValues();
        $email = 'rep-created-'.uniqid().'@test.com';
        $values['thelia_customer_create'] = [...$values['thelia_customer_create'], ...['firstname' => 'Nina', 'lastname' => 'Created', 'email' => $email, 'email_confirm' => $email, 'address1' => '1 Main Street', 'zipcode' => '75001', 'city' => 'Paris']];
        $this->client->request('POST', '/admin/customer/create', $values);

        $customer = CustomerQuery::create()->findOneByEmail($email);
        self::assertNotNull($customer);
        self::assertSame(1, SalesRepPortfolioQuery::create()->filterByAdminId((int) $rep->getId())->filterByCustomerId((int) $customer->getId())->count());

        $this->getService(PortfolioResolver::class)->reset();
        $this->client->request('GET', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The sheet the representative lands on exists for them.');
    }

    private function salesRep(bool $withTheRight): Admin
    {
        $rights = [
            AdminResources::CUSTOMER => [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE],
            AdminResources::HOME => [AccessManager::VIEW],
        ];

        if ($withTheRight) {
            $rights[AdminResources::CUSTOMER_IMPERSONATION] = [AccessManager::VIEW];
        }

        $admin = $this->factory->restrictedAdmin($rights);
        $admin->eraseCredentials();
        $this->portfolios->markSalesRep((int) $admin->getId(), true);
        $admin->setIsSalesRep(1);
        $this->portfolios->assignCustomers((int) $admin->getId(), [(int) $this->mine->getId()]);
        $this->getService(PortfolioResolver::class)->reset();

        return $admin;
    }

    private function actAs(Admin $admin): void
    {
        $this->injector->setAdmin($admin);
    }

    private function token(string $html): string
    {
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches), 'The page renders the back-office token.');

        return $matches[1];
    }
}
