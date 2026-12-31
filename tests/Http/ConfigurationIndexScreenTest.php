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
use Thelia\Core\Event\Hook\HookRenderBlockEvent;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * Configuration page: settings grouped by trade, one described card per setting,
 * a card hidden from an administrator who may not view its screen, and a group
 * for the settings of modules that is not drawn while no module adds one.
 */
final class ConfigurationIndexScreenTest extends WebIntegrationTestCase
{
    private const string PAGE_URL = '/admin/configuration';

    private const string MODULE_HOOK = 'main.top-menu-configuration';

    private const array GROUPS = ['store', 'catalog', 'taxes', 'shipping', 'checkout', 'customers', 'search', 'emails', 'team', 'services', 'technical'];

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
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheSettingsAreGroupedByTradeUnderOneTitle(): void
    {
        $this->actAsSuperAdministrator();

        $crawler = $this->client->request('GET', self::PAGE_URL);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('h1'));
        foreach (self::GROUPS as $group) {
            self::assertCount(1, $crawler->filter('[data-testid="configuration-group-'.$group.'"] h2'), 'The group "'.$group.'" has its own level 2 heading.');
            self::assertCount(1, $crawler->filter('nav[data-testid="configuration-summary"] a[href="#bo-settings-group-'.$group.'"]'), 'The summary links to the group "'.$group.'".');
        }
        self::assertSame(1, $crawler->filter('[data-testid="configuration-group-shipping"] [data-testid="configuration-link-admin.configuration.shipping-configuration.default"]')->count());
        self::assertSame(1, $crawler->filter('[data-testid="configuration-group-shipping"] [data-testid="configuration-link-admin.configuration.shipping-zones.default"]')->count());
    }

    /**
     * The return settings are where the returns are switched on: their card stays while the
     * returns are off, when the card of the return reasons is hidden.
     */
    public function testTheReturnSettingsCardIsThereWhileTheReturnsAreOff(): void
    {
        $this->actAsSuperAdministrator();
        $previous = ConfigQuery::read('order_return_enabled', '0');
        ConfigQuery::write('order_return_enabled', '0', false);

        try {
            $crawler = $this->client->request('GET', self::PAGE_URL);
        } finally {
            ConfigQuery::write('order_return_enabled', (string) $previous, false);
        }

        self::assertSame(1, $crawler->filter('[data-testid="configuration-group-checkout"] a[data-testid="configuration-link-admin.order-return-settings.default"]')->count());
    }

    public function testEveryCardIsALinkNamedByItsTitleAndDescribedByItsDescription(): void
    {
        $this->actAsSuperAdministrator();

        $crawler = $this->client->request('GET', self::PAGE_URL);

        $cards = $crawler->filter('a[data-testid^="configuration-link-"]');
        self::assertGreaterThan(30, $cards->count());
        $cards->each(static function (Crawler $card) use ($crawler): void {
            $route = (string) $card->attr('data-testid');
            $title = $crawler->filter('#'.$card->attr('aria-labelledby'));
            $description = $crawler->filter('#'.$card->attr('aria-describedby'));

            self::assertNotSame('', trim($title->text('')), $route.' has a title.');
            self::assertGreaterThan(20, mb_strlen(trim($description->text(''))), $route.' has a sentence of description.');
            self::assertSame($card->filter('i.bi')->count(), $card->filter('[aria-hidden="true"] i.bi')->count(), $route.' hides its icon from assistive technology.');
        });
    }

    public function testTheCustomerTitlesHaveTheirCardAndTheModuleAttachmentsLeaveThePage(): void
    {
        $this->actAsSuperAdministrator();

        $crawler = $this->client->request('GET', self::PAGE_URL);

        $titles = $crawler->filter('[data-testid="configuration-group-customers"] [data-testid="configuration-link-admin.configuration.customer-titles.default"]');
        self::assertSame(1, $titles->count());
        self::assertSame('/admin/configuration/customer-titles', parse_url((string) $titles->attr('href'), \PHP_URL_PATH));
        self::assertSame(0, $crawler->filter('[data-testid="configuration-link-admin.module-hook"]')->count());
    }

    public function testACardIsHiddenFromAnAdministratorWhoMayNotViewItsScreen(): void
    {
        $this->actAs([
            AdminResources::CONFIG => [AccessManager::VIEW],
            AdminResources::CURRENCY => [AccessManager::VIEW],
        ]);

        $crawler = $this->client->request('GET', self::PAGE_URL);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(1, $crawler->filter('[data-testid="configuration-link-admin.configuration.currencies.default"]')->count());
        self::assertSame(0, $crawler->filter('[data-testid="configuration-link-admin.configuration.languages.default"]')->count());
        self::assertSame(0, $crawler->filter('[data-testid="configuration-link-admin.configuration.profiles.list"]')->count());
        self::assertSame(
            ['configuration-link-admin.configuration.back-office-menu.edit'],
            $crawler->filter('[data-testid="configuration-group-team"] a[data-testid^="configuration-link-"]')->extract(['data-testid']),
            'The side menu is set with the right on the configuration itself.',
        );
    }

    public function testTheModuleSettingsGroupIsNotDrawnWhileNoModuleAddsASetting(): void
    {
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        if ($dispatcher->hasListeners('hook.'.TemplateDefinition::BACK_OFFICE.'.'.self::MODULE_HOOK)) {
            self::markTestSkipped('A module of the test shop already adds a setting to the Configuration page.');
        }
        $this->actAsSuperAdministrator();

        $crawler = $this->client->request('GET', self::PAGE_URL);

        self::assertSame(0, $crawler->filter('[data-testid="configuration-group-modules"]')->count());
        self::assertSame(0, $crawler->filter('a[href="#bo-settings-group-modules"]')->count());
    }

    public function testTheSettingsAddedByModulesFormTheirOwnGroup(): void
    {
        $this->getService(EventDispatcherInterface::class)->addListener(
            'hook.'.TemplateDefinition::BACK_OFFICE.'.'.self::MODULE_HOOK,
            static function (HookRenderBlockEvent $event): void {
                $event->add(['id' => 'module-setting-test', 'class' => '', 'url' => '/admin/module/Test', 'title' => 'Test module settings']);
            },
        );
        $this->actAsSuperAdministrator();

        $crawler = $this->client->request('GET', self::PAGE_URL);

        $group = $crawler->filter('[data-testid="configuration-group-modules"]');
        self::assertSame(1, $group->count());
        self::assertSame(1, $group->filter('h2')->count());
        $card = $group->filter('a#module-setting-test');
        self::assertSame(1, $card->count());
        self::assertSame('/admin/module/Test', $card->attr('href'));
        self::assertSame('Test module settings', trim($crawler->filter('#'.$card->attr('aria-labelledby'))->text()));
        self::assertSame(1, $crawler->filter('a[href="#bo-settings-group-modules"]')->count());
    }

    public function testTheDeliveryScreensCarryTheSameNameInTheTabAndInTheHeading(): void
    {
        $this->actAsSuperAdministrator();

        foreach ([
            '/admin/configuration/shipping_configuration' => 'Shipping zones',
            '/admin/configuration/shipping_zones' => 'Delivery modes per zone',
        ] as $url => $name) {
            $crawler = $this->client->request('GET', $url.'?lang=en');

            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $url);
            self::assertSame($name.' - Thelia', trim($crawler->filter('title')->text()), $url);
            self::assertSame($name, trim($crawler->filter('h1')->text()), $url);
        }
    }

    private function actAsSuperAdministrator(): void
    {
        $admin = $this->factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    /**
     * @param array<string, list<string>> $grants
     */
    private function actAs(array $grants): void
    {
        $admin = $this->factory->restrictedAdmin($grants);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }
}
