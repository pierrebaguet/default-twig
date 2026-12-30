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
use Thelia\Model\ConfigQuery;
use Thelia\Model\CustomerTitleQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The search box of the customer picker asks the server, which looks through every customer.
 */
final class CustomerPickerSearchTest extends WebIntegrationTestCase
{
    private ?AdminSessionInjector $injector = null;

    private ?FixtureFactory $factory = null;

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
        if (null !== $this->injector) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheSearchAnswersTheMatchingCustomers(): void
    {
        $title = CustomerTitleQuery::create()->findOne($this->getPropelConnection());
        self::assertNotNull($title);
        $customer = $this->factory->customer($title, ['lastname' => 'Pickersearch', 'email' => 'picker-'.uniqid().'@example.com']);

        $this->client->request('GET', '/admin/customers/picker?q=pickersear');

        self::assertResponseIsSuccessful();
        $found = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([(int) $customer->getId()], array_column($found, 'id'));
        self::assertStringContainsString('Pickersearch', $found[0]['label']);
    }

    public function testThePickerOfAPriceRuleSearchesThroughThatAddress(): void
    {
        $rule = $this->factory->catalogPriceRule();

        $crawler = $this->client->request('GET', '/admin/catalog-price-rule/update/'.$rule->getId());
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('[data-bo-multiselect-search-url-value="/admin/customers/picker"]'));
    }

    public function testThePickerOfACouponConditionSearchesThroughThatAddress(): void
    {
        $crawler = $this->client->request('GET', '/admin/coupon/draw/read/conditionInputs/thelia.condition.for_some_customers');
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('[data-bo-multiselect-search-url-value="/admin/customers/picker"]'));
    }
}
