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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The password an administrator types on the customer sheet meets the rule the customers follow,
 * and is written only when it was typed twice the same.
 */
final class CustomerSheetPasswordTest extends WebIntegrationTestCase
{
    private const VALID_PASSWORD = 'Winter-Garden-42';

    private AdminSessionInjector $injector;

    private Customer $customer;

    private string $initialHash;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $factory = new FixtureFactory($this->getPropelConnection());
        $admin = $factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $this->customer = $factory->customer($factory->customerTitle());
        $this->initialHash = $this->storedHash();
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->injector->clear();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function refusedPasswords(): iterable
    {
        yield 'too short' => ['Garden-42', 'Garden-42', 'characters long'];
        yield 'no uppercase letter' => ['winter-garden-42', 'winter-garden-42', 'uppercase letter'];
        yield 'no lowercase letter' => ['WINTER-GARDEN-42', 'WINTER-GARDEN-42', 'lowercase letter'];
        yield 'no digit' => ['Winter-Garden-XX', 'Winter-Garden-XX', 'digit'];
        yield 'no special character' => ['WinterGarden4242', 'WinterGarden4242', 'special character'];
        yield 'typed differently' => [self::VALID_PASSWORD, self::VALID_PASSWORD.'x', 'The two passwords do not match.'];
        yield 'not confirmed' => [self::VALID_PASSWORD, '', 'The two passwords do not match.'];
    }

    #[DataProvider('refusedPasswords')]
    public function testAPasswordOutsideTheRuleOrNotConfirmedIsRefusedAndSaid(string $password, string $confirmation, string $reason): void
    {
        $page = $this->save($password, $confirmation);

        self::assertStringContainsString($reason, $page->filter('[data-testid="bo-flash-danger"], [data-testid="bo-flash-error"]')->text());
        self::assertSame($this->initialHash, $this->storedHash(), 'The password of the customer is unchanged.');
    }

    public function testAPasswordThatMeetsTheRuleIsSaved(): void
    {
        $page = $this->save(self::VALID_PASSWORD, self::VALID_PASSWORD);

        self::assertCount(0, $page->filter('[data-testid="bo-flash-danger"], [data-testid="bo-flash-error"]'));
        self::assertTrue(password_verify(self::VALID_PASSWORD, $this->storedHash()));
    }

    /** The customer has no address: the sheet saves the profile alone, by its own path. */
    public function testTheCustomerIsToldOfTheChangeWithoutThePassword(): void
    {
        self::assertNull($this->customer->getDefaultAddress());
        ConfigQuery::write('store_email', 'shop@example.com');

        try {
            $form = $this->client->request('GET', $this->sheetUrl())->filter('form[action*="/admin/customer/save"]')->form();
            $form['thelia_customer_update[password]'] = self::VALID_PASSWORD;
            $form['thelia_customer_update[password_confirm]'] = self::VALID_PASSWORD;
            $this->client->submit($form);

            $messages = self::getMailerMessages();
            self::assertCount(1, $messages);
            self::assertInstanceOf(Email::class, $messages[0]);
            $body = $messages[0]->getHtmlBody().$messages[0]->getTextBody();
            self::assertStringContainsString((string) $this->customer->getEmail(), $body, 'The mail is the one of the changed account.');
            self::assertStringNotContainsString(self::VALID_PASSWORD, $body);
            self::assertStringNotContainsString('Your new password', $body);
            self::assertTrue(password_verify(self::VALID_PASSWORD, $this->storedHash()));
        } finally {
            ConfigQuery::resetCache();
        }
    }

    public function testTheSheetIsSavedWithoutPasswordAndKeepsTheCurrentOne(): void
    {
        $page = $this->save('', '', 'Renamed');

        self::assertCount(0, $page->filter('[data-testid="bo-flash-danger"], [data-testid="bo-flash-error"]'));
        self::assertSame('Renamed', $this->reload()->getFirstname());
        self::assertSame($this->initialHash, $this->storedHash());
    }

    public function testTheSheetTellsTheRuleWithTheLengthOfTheShop(): void
    {
        ConfigQuery::write('password.length', '15');

        try {
            $page = $this->client->request('GET', $this->sheetUrl());

            self::assertStringContainsString('At least 15 characters', $page->filter('form[action*="/admin/customer/save"]')->text());
        } finally {
            ConfigQuery::resetCache();
        }
    }

    private function save(string $password, string $confirmation, ?string $firstname = null): Crawler
    {
        $form = $this->client->request('GET', $this->sheetUrl())->filter('form[action*="/admin/customer/save"]')->form();
        $form['thelia_customer_update[password]'] = $password;
        $form['thelia_customer_update[password_confirm]'] = $confirmation;
        if (null !== $firstname) {
            $form['thelia_customer_update[firstname]'] = $firstname;
        }
        $this->client->submit($form);
        self::assertResponseRedirects();

        return $this->client->followRedirect();
    }

    private function sheetUrl(): string
    {
        return '/admin/customer/update?customer_id='.$this->customer->getId();
    }

    private function storedHash(): string
    {
        return (string) $this->reload()->getPassword();
    }

    private function reload(): Customer
    {
        $customer = CustomerQuery::create()->findPk($this->customer->getId()) ?? self::fail('The customer is gone.');
        $customer->reload();

        return $customer;
    }
}
