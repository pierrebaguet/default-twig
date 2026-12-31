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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Admin;
use Thelia\Model\Config;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Message;
use Thelia\Model\MessageQuery;
use Thelia\Model\Order;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * Configuration > Mailing templates, the preview and the test message: they show the data
 * the administrator may read on its own screens, and no other.
 */
final class MessagePreviewRightsTest extends WebIntegrationTestCase
{
    private const REFUSAL = 'This message shows data you are not allowed to read.';

    private ?AdminSessionInjector $injector = null;

    private FixtureFactory $factory;

    private Customer $customer;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->customer = $this->factory->customer($this->factory->customerTitle(), ['lastname' => 'Zq'.bin2hex(random_bytes(4))]);
        $this->order = $this->factory->order($this->customer);
    }

    protected function tearDown(): void
    {
        $this->injector?->clear();
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function previews(): iterable
    {
        yield 'html' => ['/admin/message/preview/'];
        yield 'text' => ['/admin/message/preview/text/'];
    }

    #[DataProvider('previews')]
    public function testAnOrderIsNotReadThroughThePreviewWithoutTheRightOnTheOrders(string $url): void
    {
        $this->loginAs($this->reader());

        $this->client->request('GET', $url.$this->orderConfirmation()->getId().'?order_id='.$this->order->getId());

        $this->assertRefused();
    }

    /**
     * An order mail names its customer: the right on the orders alone does not open it.
     */
    #[DataProvider('previews')]
    public function testTheCustomerOfAnOrderIsNotReadWithTheRightOnTheOrdersAlone(string $url): void
    {
        $this->loginAs($this->reader([AdminResources::ORDER]));

        $this->client->request('GET', $url.$this->customerMessage()->getId().'?whatever_the_module_calls_it='.$this->customer->getId());

        $this->assertRefused();
    }

    /**
     * A module names its variables as it likes: the name opens nothing.
     */
    #[DataProvider('previews')]
    public function testAVariableOnlyAModuleKnowsReadsNoCustomer(string $url): void
    {
        $this->loginAs($this->reader());

        $this->client->request('GET', $url.$this->customerMessage()->getId().'?whatever_the_module_calls_it='.$this->customer->getId());

        $this->assertRefused();
    }

    /**
     * A text that asks for every customer needs no variable to list them.
     */
    #[DataProvider('previews')]
    public function testAMessageThatListsTheCustomersShowsNoneWithoutAnyVariable(string $url): void
    {
        $this->loginAs($this->reader());
        $message = $this->message("{% for row in loop('all', 'customer', {current: false}) %}{{ row.LASTNAME }} {% endfor %}");

        $this->client->request('GET', $url.$message->getId());

        $this->assertRefused();
    }

    /**
     * A table no screen right is known for is left to the superadministrator.
     */
    public function testDataNoRightIsKnownForIsLeftToTheSuperadministrator(): void
    {
        $message = $this->message("Coupons: {{ loopCount('coupon', {}) }}");

        $this->loginAs($this->reader([AdminResources::ORDER, AdminResources::CUSTOMER, AdminResources::PRODUCT]));
        $this->client->request('GET', '/admin/message/preview/text/'.$message->getId());
        $this->assertRefused();

        $this->loginAs($this->factory->admin());
        $this->client->request('GET', '/admin/message/preview/text/'.$message->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Coupons: ', $this->answer());
    }

    #[DataProvider('previews')]
    public function testAnAdministratorWhoReadsTheOrdersAndTheCustomersPreviewsAnOrder(string $url): void
    {
        $this->loginAs($this->reader([AdminResources::ORDER, AdminResources::CUSTOMER]));

        $this->client->request('GET', $url.$this->orderConfirmation()->getId().'?order_id='.$this->order->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $this->answer());
        self::assertStringContainsString((string) $this->order->getRef(), $this->answer());

        $this->client->request('GET', $url.$this->customerMessage()->getId().'?whatever_the_module_calls_it='.$this->customer->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $this->answer());
        self::assertStringContainsString((string) $this->customer->getLastname(), $this->answer());
    }

    #[DataProvider('previews')]
    public function testAMessageAboutNobodyIsPreviewedByWhoeverReadsTheMessages(string $url): void
    {
        $this->loginAs($this->reader());

        $this->client->request('GET', $url.$this->message("Hello from {{ config('store_name') }}, {{ greeting|default('welcome') }}")->getId().'?greeting=bonjour');

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $this->answer());
        self::assertStringContainsString('bonjour', $this->answer());

        // A message of the shop, with its layout.
        $newsletter = MessageQuery::create()->findOneByName('newsletter_subscription_confirmation');
        self::assertNotNull($newsletter);
        $this->client->request('GET', $url.$newsletter->getId().'?email=someone@example.com');

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $this->answer());
    }

    /**
     * An administrator restricted to a sale unit is told nothing of the orders by the
     * preview, which cannot tell theirs from the others.
     */
    public function testAnAdministratorRestrictedToASaleUnitReadsNoOrderThroughThePreview(): void
    {
        $administrator = $this->reader([AdminResources::ORDER, AdminResources::CUSTOMER]);
        $this->factory->adminSaleUnit($administrator, $this->factory->saleUnit());
        $this->loginAs($administrator);

        $this->client->request('GET', '/admin/message/preview/'.$this->orderConfirmation()->getId().'?order_id='.$this->order->getId());

        $this->assertRefused();
    }

    /**
     * A sales representative reads no order out of their portfolio, whatever their rights,
     * nor any other: the preview cannot tell the ones it shows apart.
     */
    #[DataProvider('previews')]
    public function testASalesRepresentativeReadsNoOrderThroughThePreview(string $url): void
    {
        $grants = array_fill_keys([AdminResources::MESSAGE, AdminResources::ORDER, AdminResources::CUSTOMER], [AccessManager::VIEW]);
        $representative = $this->factory->restrictedAdmin($grants);
        $portfolios = $this->getService(SalesRepPortfolioService::class);
        $portfolios->markSalesRep((int) $representative->getId(), true);
        $representative->setIsSalesRep(1);
        $own = $this->factory->order($this->factory->customer($this->factory->customerTitle()));
        $portfolios->assignCustomers((int) $representative->getId(), [(int) $own->getCustomerId()]);
        $this->loginAs($representative);

        foreach ([$this->order, $own] as $order) {
            $this->client->request('GET', $url.$this->orderConfirmation()->getId().'?order_id='.$order->getId());
            $this->assertRefused();
        }

        $this->client->request('GET', $url.$this->message('Hello')->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $this->answer());
    }

    public function testATestMessageCarriesNoOrderItsSenderMayNotRead(): void
    {
        $this->loginAs($this->factory->restrictedAdmin([AdminResources::MESSAGE => [AccessManager::VIEW, AccessManager::UPDATE]]));

        $this->sendOrderConfirmation();

        $this->assertRefused();
    }

    public function testAnAdministratorWhoReadsTheOrdersSendsATestMessageAboutOne(): void
    {
        $this->loginAs($this->factory->restrictedAdmin([
            AdminResources::MESSAGE => [AccessManager::VIEW, AccessManager::UPDATE],
            AdminResources::ORDER => [AccessManager::VIEW],
            AdminResources::CUSTOMER => [AccessManager::VIEW],
        ]));

        $this->sendOrderConfirmation();

        // The test shop drops its mails: the message got as far as that.
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), $this->answer());
        self::assertStringContainsString('MAILER_DSN', $this->answer());
    }

    private function sendOrderConfirmation(): void
    {
        $html = (string) $this->client->request('GET', '/admin/configuration/messages/update/'.$this->orderConfirmation()->getId())->html();
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches));

        // Written after the first request: a config write before it loses the session.
        $config = ConfigQuery::create()->findOneByName('store_email') ?? (new Config())->setName('store_email');
        $config->setValue('shop@example.com')->save($this->getPropelConnection());
        ConfigQuery::resetCache();

        $this->client->request('POST', '/admin/message/send/'.$this->orderConfirmation()->getId(), [
            'recipient_email' => 'someone@example.com',
            'order_id' => $this->order->getId(),
            '_token' => $matches[1],
        ]);
    }

    private function assertRefused(): void
    {
        self::assertSame(403, $this->client->getResponse()->getStatusCode(), $this->answer());
        self::assertSame(self::REFUSAL, $this->answer());
        self::assertStringStartsWith('text/plain', (string) $this->client->getResponse()->headers->get('Content-Type'));
    }

    private function answer(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * @param list<string> $resources
     */
    private function reader(array $resources = []): Admin
    {
        return $this->factory->restrictedAdmin(array_fill_keys([AdminResources::MESSAGE, ...$resources], [AccessManager::VIEW]));
    }

    private function orderConfirmation(): Message
    {
        $message = MessageQuery::create()->findOneByName('order_confirmation');
        self::assertNotNull($message);

        return $message;
    }

    private function customerMessage(): Message
    {
        return $this->message("{% for row in loop('one', 'customer', {id: whatever_the_module_calls_it, current: false}) %}{{ row.LASTNAME }}{% endfor %}");
    }

    private function message(string $body): Message
    {
        $message = (new Message())
            ->setName('rights_under_test_'.bin2hex(random_bytes(4)))
            ->setLocale('en_US')
            ->setTitle('Rights under test')
            ->setSubject('Rights under test')
            ->setHtmlMessage($body)
            ->setTextMessage($body);
        $message->save($this->getPropelConnection());

        return $message;
    }

    private function loginAs(Admin $admin): void
    {
        $admin->eraseCredentials();
        $this->injector?->setAdmin($admin);

        // The count of test mails survives the test transaction.
        $limiter = $this->getService('limiter.admin_test_mail');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);
        $limiter->create((string) $admin->getId())->reset();
    }
}
