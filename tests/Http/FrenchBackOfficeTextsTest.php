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
use Thelia\Model\ExportQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * Screens a French administrator reads: the dialogs and the columns that fell back to English or
 * to a raw code, the messages that carry a variable, and the titles that join a word and a name.
 */
final class FrenchBackOfficeTextsTest extends WebIntegrationTestCase
{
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

    public function testTheRightsColumnsOfAProfileAreTranslated(): void
    {
        $profile = $this->factory->profile();

        $crawler = $this->client->request('GET', '/admin/configuration/profiles/update/'.$profile->getId().'?lang=fr');
        $headers = array_map('trim', $crawler->filter('#tab-resources thead th')->each(static fn ($th): string => $th->text()));

        self::assertContains('Voir', $headers);
        self::assertContains('Créer', $headers);
        self::assertContains('Modifier', $headers);
        self::assertContains('Supprimer', $headers);
        self::assertNotContains('VIEW', $headers);
    }

    public function testTheAddressDialogsOfTheCustomerSheetAreTranslated(): void
    {
        $customer = $this->factory->customer($this->factory->customerTitle());

        $this->client->request('GET', '/admin/customer/update?customer_id='.$customer->getId().'&lang=fr');
        $page = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('Définir comme adresse par défaut', $page);
        self::assertStringContainsString("Définir cette adresse comme adresse par défaut de ce client\u{00A0}?", $page);
        self::assertStringContainsString('Supprimer l&#039;adresse', $page);
    }

    public function testTheTagDeletionDialogIsTranslated(): void
    {
        $this->client->request('GET', '/admin/configuration/tags?lang=fr');
        $page = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('Supprimer l&#039;étiquette client', $page);
        self::assertStringContainsString('Supprimer une étiquette la retire de tous les clients', $page);
    }

    public function testTheCustomerTitleLengthMessageNamesTheFieldInFrench(): void
    {
        $crawler = $this->client->request('GET', '/admin/configuration/translations-customers-title?lang=fr');
        $token = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');
        $id = (int) $this->factory->customerTitle()->getId();

        $this->client->request('POST', '/admin/configuration/translations-customers-title/update?lang=fr', [
            '_token' => $token,
            'short_title_'.$id => 'Much too long to be short',
        ]);
        $this->client->followRedirect();

        self::assertStringContainsString('Le titre court ne doit pas dépasser 10 caractères.', (string) $this->client->getResponse()->getContent());
    }

    public function testAnExportTitleJoinsItsWordAndItsNameTheWayTheLanguageDoes(): void
    {
        $export = ExportQuery::create()->findOneByRef('thelia.export.prices');
        self::assertNotNull($export);
        $name = (string) $export->setLocale('fr_FR')->getTitle();

        $crawler = $this->client->request('GET', '/admin/export/'.$export->getId().'?lang=fr');
        self::assertSame("Export\u{00A0}: ".$name, trim($crawler->filter('h1')->first()->text()), 'French puts a non-breaking space before the colon.');

        $crawler = $this->client->request('GET', '/admin/export/'.$export->getId().'?lang=en');
        self::assertMatchesRegularExpression('/^Export: \S/', trim($crawler->filter('h1')->first()->text()), 'English does not.');
    }

    public function testTheStatusColumnOfTheCatalogPriceRulesIsNotCalledAState(): void
    {
        $this->factory->catalogPriceRule();

        $crawler = $this->client->request('GET', '/admin/catalog-price-rule?lang=fr');
        $headers = array_map('trim', $crawler->filter('table thead th')->each(static fn ($th): string => $th->text()));

        self::assertContains('État', $headers);
        self::assertNotContains('État/région', $headers);
    }

    public function testTheRefundedOrderStatusIsFeminineWhereAStatusIsChosen(): void
    {
        $this->client->request('GET', '/admin/configuration/order-status?lang=fr');

        self::assertMatchesRegularExpression('#<option[^>]*>\s*Remboursée\s*</option>#', (string) $this->client->getResponse()->getContent());
    }

    public function testTheSupplierOrderStatusColumnOfTheProductIsNotCalledAState(): void
    {
        // The table only shows with supplier orders to come: the template is read, not rendered.
        $template = (string) file_get_contents(\dirname(__DIR__, 2).'/catalog/product/_suppliers_tab.html.twig');

        self::assertStringNotContainsString("'State'|trans", $template);
        self::assertStringContainsString("'Status'|trans", $template);
    }
}
