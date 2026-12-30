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
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ContentFolder;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The title of a folder and the description of a tax are plain text: the tables that list
 * them show the characters that were typed.
 */
final class TypedTitlesAreEscapedTest extends WebIntegrationTestCase
{
    private const TYPED = 'Press <img src="x" onerror="window.typed=1">';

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

    public function testTheAdditionalFoldersOfAContentShowTheTitleAsTyped(): void
    {
        $content = $this->factory->content($this->factory->folder());
        $folder = $this->factory->folder();
        $folder->setLocale('en_US')->setTitle(self::TYPED)->save($this->getPropelConnection());
        (new ContentFolder())
            ->setContentId($content->getId())
            ->setFolderId($folder->getId())
            ->setDefaultFolder(false)
            ->setPosition(1)
            ->save($this->getPropelConnection());

        $this->assertShownAsTyped('/admin/content/update/'.$content->getId().'?lang=en&current_tab=folders');
    }

    public function testTheTaxesShowTheirDescriptionAsTyped(): void
    {
        $tax = $this->factory->tax();
        $tax->setLocale('en_US')->setTitle('Eco')->setDescription(self::TYPED)->save($this->getPropelConnection());

        $this->assertShownAsTyped('/admin/configuration/taxes_rules?lang=en');
    }

    private function assertShownAsTyped(string $url): void
    {
        $crawler = $this->client->request('GET', $url);

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString(self::TYPED, implode(' ', $crawler->filter('table')->each(static fn (Crawler $table): string => $table->text())));
        self::assertCount(0, $crawler->filter('img[onerror]'));
    }
}
