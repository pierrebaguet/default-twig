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

use BackOfficeDefaultTwigBundle\Service\Navigation\MenuVisibility;
use BackOfficeDefaultTwigBundle\Tests\Support\Menu\MenuProbeHook;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Model\Admin;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * Configuration > Back-office menu: the shop switches off the entries of the side menu it does
 * not use, for all its administrators, without touching their rights.
 */
final class BackOfficeMenuScreenTest extends WebIntegrationTestCase
{
    private const string URL = '/admin/configuration/back-office-menu';

    /** A page of the back office every administrator of these tests may open. */
    private const string ANY_PAGE = '/admin/configuration';

    private const string TOOLS_HOOK = 'hook.'.TemplateDefinition::BACK_OFFICE.'.main.top-menu-tools';
    private const string SECTIONS_HOOK = 'hook.'.TemplateDefinition::BACK_OFFICE.'.main.in-top-menu-items';

    private const string PROBE_LINK = 'link.MenuProbe.menu-probe-reviews';
    private const string PROBE_LINK_WITHOUT_ID = 'link.MenuProbe./admin/module/MenuProbe/sync';
    private const string PROBE_SECTION = 'module.MenuProbe';

    private ?AdminSessionInjector $injector = null;

    private ?MenuProbeHook $probe = null;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $injector = new AdminSessionInjector();
        $this->dispatcher()->addSubscriber($injector);
        $this->injector = $injector;
        $this->factory = new FixtureFactory($this->getPropelConnection());
    }

    protected function tearDown(): void
    {
        $this->switchTheModuleOff();

        if (null !== $this->injector) {
            $this->dispatcher()->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheConfigurationOffersTheScreen(): void
    {
        $this->actAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/configuration');

        self::assertCount(1, $crawler->filter('[data-testid="configuration-group-team"] a[href$="'.self::URL.'"]'));
    }

    public function testEveryEntryOfTheMenuIsListedInItsOrderAndShownAtFirst(): void
    {
        $this->actAs($this->factory->admin());

        $crawler = $this->client->request('GET', self::URL);

        self::assertResponseIsSuccessful();

        $listed = $crawler->filter('[data-testid^="back-office-menu-entry-section."]')->each(
            static fn (Crawler $row): string => trim($row->filter('label')->first()->text()),
        );
        self::assertSame($this->sectionsOfTheMenu($crawler), $listed);
        self::assertContains('Orders', $listed);

        $switches = $crawler->filter('[data-testid^="back-office-menu-switch-"]');
        self::assertSame($switches->count(), $switches->filter('[checked]')->count(), 'Nothing is hidden until the shop says so.');
    }

    public function testTheEntriesSwitchedOffLeaveTheMenuOfEveryAdministratorAndComeBackInTheirPlace(): void
    {
        $this->actAs($this->factory->admin());
        $before = $this->sectionsOfTheMenu($this->client->request('GET', self::ANY_PAGE));

        $this->switch(['section.order' => false, 'section.customer' => false]);
        $this->client->followRedirect();
        self::assertSelectorExists('[data-testid="bo-flash-success"]');

        $expected = array_values(array_diff($before, ['Orders', 'Customers']));
        $menu = $this->client->request('GET', self::ANY_PAGE);
        self::assertSame($expected, $this->sectionsOfTheMenu($menu));
        self::assertCount(0, $menu->filter('#bo-side-nav-offcanvas a[href*="/admin/orders"], #bo-side-nav-offcanvas a[href*="/admin/customers"]'), 'What is under an entry goes with it.');

        $this->actAs($this->factory->admin());
        self::assertSame($expected, $this->sectionsOfTheMenu($this->client->request('GET', self::ANY_PAGE)), 'The setting is that of the shop, not of who changed it.');

        $this->switch(['section.order' => true, 'section.customer' => true]);
        self::assertSame($before, $this->sectionsOfTheMenu($this->client->request('GET', self::ANY_PAGE)));

        self::assertNotNull(AdminLogQuery::create()->filterByMessage('%entries hidden: Orders, Customers', Criteria::LIKE)->findOne());
        self::assertNotNull(AdminLogQuery::create()->filterByMessage('%entries shown: Orders, Customers', Criteria::LIKE)->findOne());
    }

    public function testTheScreensOfAHiddenEntryStillOpen(): void
    {
        $this->actAs($this->factory->admin());
        $this->switch(['section.order' => false, 'section.tools' => false]);

        $this->client->request('GET', '/admin/orders');
        self::assertResponseIsSuccessful();

        $tools = $this->client->request('GET', '/admin/tools');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $tools->filter('main a[href$="/admin/import"]')->count(), 'The landing page of the section keeps its links.');
    }

    public function testTheConfigurationCannotBeSwitchedOff(): void
    {
        $this->actAs($this->factory->admin());

        $crawler = $this->client->request('GET', self::URL);
        $switch = $crawler->filter('[data-testid="back-office-menu-switch-section.configuration"]');
        self::assertCount(1, $switch->filter('[checked][disabled]'));

        $this->client->request('POST', self::URL, [
            '_token' => $this->token($crawler),
            'listed' => ['section.configuration', 'section.unheard-of', '12', ['section.order']],
        ]);

        self::assertResponseRedirects(self::URL);
        self::assertNull(ConfigQuery::create()->findOneByName(MenuVisibility::CONFIG_KEY), 'Nothing is written.');
        self::assertContains('Configuration', $this->sectionsOfTheMenu($this->client->request('GET', self::ANY_PAGE)));
    }

    public function testALinkAModuleAddsIsSwitchedOffAloneAndStaysSoWhileTheModuleIsAway(): void
    {
        $this->actAs($this->factory->admin());
        $this->switchTheModuleOn();

        $menu = $this->client->request('GET', self::URL);
        self::assertCount(1, $menu->filter('[data-testid="back-office-menu-entry-section.tools"] [data-testid="back-office-menu-switch-'.self::PROBE_LINK.'"][checked]'), 'A link of a module just installed is shown.');
        self::assertCount(1, $menu->filter('#bo-side-nav-offcanvas #menu-probe-reviews'));

        $this->switch([self::PROBE_LINK => false]);

        $menu = $this->client->request('GET', self::ANY_PAGE);
        self::assertCount(0, $menu->filter('#bo-side-nav-offcanvas #menu-probe-reviews'));
        self::assertCount(1, $menu->filter('#bo-side-nav-offcanvas a[href$="/admin/module/MenuProbe/sync"]'), 'The other link of the module stays.');
        self::assertContains('Tools', $this->sectionsOfTheMenu($menu));

        // The module is switched off, the setting saved without it, then the module comes back.
        $this->switchTheModuleOff();
        self::assertCount(0, $this->client->request('GET', self::URL)->filter('[data-testid="back-office-menu-entry-'.self::PROBE_LINK.'"]'));
        $this->switch(['section.order' => false]);
        $this->switchTheModuleOn();

        $crawler = $this->client->request('GET', self::URL);
        self::assertCount(0, $crawler->filter('#bo-side-nav-offcanvas #menu-probe-reviews'));
        self::assertCount(0, $crawler->filter('[data-testid="back-office-menu-switch-'.self::PROBE_LINK.'"][checked]'));
        self::assertCount(1, $crawler->filter('[data-testid="back-office-menu-switch-'.self::PROBE_LINK_WITHOUT_ID.'"][checked]'));
    }

    public function testTheSectionAModuleDrawsHasOneSwitch(): void
    {
        $this->actAs($this->factory->admin());
        $this->switchTheModuleOn();

        $crawler = $this->client->request('GET', self::URL);
        self::assertCount(1, $crawler->filter('[data-testid="back-office-menu-switch-'.self::PROBE_SECTION.'"][checked]'));
        self::assertSame('Probe section', trim($crawler->filter('[data-testid="back-office-menu-entry-'.self::PROBE_SECTION.'"] label')->text()), 'Named as in the menu.');
        self::assertCount(1, $crawler->filter('#bo-side-nav-offcanvas [data-testid="menu-probe-section"]'));

        $this->switch([self::PROBE_SECTION => false]);
        $menu = $this->client->request('GET', self::ANY_PAGE);
        self::assertCount(0, $menu->filter('[data-testid="menu-probe-section"]'));
        self::assertCount(1, $menu->filter('#bo-side-nav-offcanvas #menu-probe-reviews'), 'Its links in the other sections have their own switches.');

        $this->switch([self::PROBE_SECTION => true]);
        self::assertCount(1, $this->client->request('GET', self::ANY_PAGE)->filter('[data-testid="menu-probe-section"]'));
    }

    public function testASectionItsModuleDoesNotDrawForTheReaderIsNamedAfterTheModule(): void
    {
        $this->actAs($this->factory->admin());
        $this->switchTheModuleOn(drawsItsSection: false);

        $crawler = $this->client->request('GET', self::URL);

        self::assertSame('MenuProbe', trim($crawler->filter('[data-testid="back-office-menu-entry-'.self::PROBE_SECTION.'"] label')->text()));
    }

    /**
     * The menu of the others is set by someone who may not open all of it.
     */
    public function testAnEntryShownStaysOutOfTheMenuOfWhoMayNotOpenIt(): void
    {
        $this->actAs($this->factory->restrictedAdmin([AdminResources::CONFIG => [AccessManager::VIEW, AccessManager::UPDATE]]));

        $crawler = $this->client->request('GET', self::URL);

        self::assertCount(1, $crawler->filter('[data-testid="back-office-menu-switch-section.order"][checked]'));

        // Not the whole menu: a module may add its link to any section, for everyone.
        $menu = $this->sectionsOfTheMenu($crawler);
        self::assertContains('Configuration', $menu);
        self::assertNotContains('Orders', $menu);
        self::assertNotContains('Customers', $menu);
    }

    public function testWhoMayOnlyViewTheConfigurationChangesNothing(): void
    {
        // A token of the same session: what refuses the change is the right, not the token.
        $this->actAs($this->factory->admin());
        $token = $this->token($this->client->request('GET', self::URL));

        $this->actAs($this->factory->restrictedAdmin([AdminResources::CONFIG => [AccessManager::VIEW]]));

        $crawler = $this->client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="back-office-menu-save"]'));
        self::assertCount(0, $crawler->filter('[data-testid^="back-office-menu-switch-"]:not([disabled])'));

        $this->client->request('POST', self::URL, ['_token' => $token, 'listed' => ['section.order']]);
        self::assertResponseStatusCodeSame(403);
        self::assertNull(ConfigQuery::create()->findOneByName(MenuVisibility::CONFIG_KEY));
    }

    public function testAChangeWithoutTheTokenOfTheFormIsRefused(): void
    {
        $this->actAs($this->factory->admin());

        $this->client->request('POST', self::URL, ['listed' => ['section.order']]);

        self::assertResponseStatusCodeSame(403);
        self::assertNull(ConfigQuery::create()->findOneByName(MenuVisibility::CONFIG_KEY));
    }

    /**
     * Without the right on the home page, a sign-in lands on the first screen of the menu: the
     * first one shown, and one they may open all the same when all of theirs are hidden.
     */
    public function testWhoHasNoHomePageStillLandsOnAScreenTheyMayOpen(): void
    {
        $this->actAs($this->factory->admin());
        $this->switch(['section.order' => false]);

        $this->actAs($this->factory->restrictedAdmin([
            AdminResources::ORDER => [AccessManager::VIEW],
            AdminResources::CUSTOMER => [AccessManager::VIEW],
        ]));
        $this->client->request('GET', '/admin/home');
        self::assertStringEndsWith('/admin/customers', (string) $this->client->getResponse()->headers->get('Location'));

        $this->actAs($this->factory->admin());
        $this->switch(['section.customer' => false, 'section.reports' => false]);

        $this->actAs($this->factory->restrictedAdmin([AdminResources::ORDER => [AccessManager::VIEW]]));
        $this->client->request('GET', '/admin/home');
        self::assertStringEndsWith('/admin/orders', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testAnUnreadableSettingHidesNothing(): void
    {
        $this->actAs($this->factory->admin());
        $before = $this->sectionsOfTheMenu($this->client->request('GET', self::ANY_PAGE));

        ConfigQuery::write(MenuVisibility::CONFIG_KEY, '["section.order"', false, true);

        self::assertSame($before, $this->sectionsOfTheMenu($this->client->request('GET', self::ANY_PAGE)));
    }

    /**
     * Sets the switches given and saves, the way the page does it.
     *
     * @param array<string, bool> $switches
     */
    private function switch(array $switches): void
    {
        $crawler = $this->client->request('GET', self::URL);
        $form = $crawler->filter('[data-testid="back-office-menu-form"]')->form();

        foreach ($switches as $key => $shown) {
            $fields = array_filter($form->all(), static fn (FormField $field): bool => $field instanceof ChoiceFormField && [$key] === $field->availableOptionValues());
            self::assertCount(1, $fields, $key.' has one switch.');

            $field = reset($fields);
            $shown ? $field->tick() : $field->untick();
        }

        $this->client->submit($form);
        self::assertResponseRedirects(self::URL);
    }

    private function token(Crawler $crawler): string
    {
        return (string) $crawler->filter('[data-testid="back-office-menu-form"] input[name="_token"]')->attr('value');
    }

    /**
     * @return list<string>
     */
    private function sectionsOfTheMenu(Crawler $crawler): array
    {
        return $crawler->filter('#bo-side-nav-offcanvas .bo-side-nav__list > .nav-item > .nav-link > .bo-side-nav__label')->each(
            static fn (Crawler $label): string => trim($label->text()),
        );
    }

    private function switchTheModuleOn(bool $drawsItsSection = true): void
    {
        $this->probe = new MenuProbeHook($drawsItsSection);
        $this->dispatcher()->addListener(self::TOOLS_HOOK, [$this->probe, 'addLinks']);
        $this->dispatcher()->addListener(self::SECTIONS_HOOK, [$this->probe, 'drawSection']);
    }

    private function switchTheModuleOff(): void
    {
        if (null === $this->probe) {
            return;
        }

        $this->dispatcher()->removeListener(self::TOOLS_HOOK, [$this->probe, 'addLinks']);
        $this->dispatcher()->removeListener(self::SECTIONS_HOOK, [$this->probe, 'drawSection']);
        $this->probe = null;
    }

    private function actAs(Admin $admin): void
    {
        $admin->eraseCredentials();
        $this->injector?->setAdmin($admin);
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return $this->getService(EventDispatcherInterface::class);
    }
}
