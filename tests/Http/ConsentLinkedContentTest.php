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
use Thelia\Model\Consent;
use Thelia\Model\ConsentQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\Map\ConsentTableMap;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * Saving a consent keeps the page it links to, the terms of sale, whatever the language edited
 * and whether the page is online.
 */
final class ConsentLinkedContentTest extends WebIntegrationTestCase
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

    public function testSavingALanguageWhereThePageHasNoTitleKeepsTheLink(): void
    {
        $this->assertTheLinkStays(visible: 1, locale: 'fr_FR');
    }

    public function testSavingAConsentWhosePageIsOfflineKeepsTheLink(): void
    {
        $this->assertTheLinkStays(visible: 0, locale: 'en_US');
    }

    private function assertTheLinkStays(int $visible, string $locale): void
    {
        $content = $this->factory->content($this->factory->folder(), ['visible' => $visible, 'title' => 'Terms of sale']);
        $consent = (new Consent())->setCode('terms-'.bin2hex(random_bytes(3)))->setContentId($content->getId())->setActive(1)->setMandatory(1);
        $consent->setLocale('en_US')->setTitle('I accept the terms')->save($this->getPropelConnection());
        $language = LangQuery::create()->findOneByLocale($locale);

        $page = $this->client->request('GET', '/admin/configuration/consent/update/'.$consent->getId().'?edit_language_id='.$language->getId());
        $form = $page->filter('[data-testid="consent-edit-form"]')->form();
        $form['thelia_consent_modification[title]'] = 'J’accepte les conditions';
        $this->client->submit($form);
        self::assertSame(302, $this->client->getResponse()->getStatusCode(), 'The consent is saved.');

        ConsentTableMap::clearInstancePool();
        self::assertSame((int) $content->getId(), (int) ConsentQuery::create()->findPk($consent->getId())?->getContentId());
    }
}
