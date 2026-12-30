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
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The sheet of a folder offers the folders it can be moved into, as the one of a category does.
 */
final class FolderParentChoiceTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped(
                'The Twig back-office is not the active admin template of the test shop: its routes are not registered.',
            );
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
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheSheetOffersEveryFolderButItselfAndWhatHangsUnderIt(): void
    {
        $parent = $this->factory->folder();
        $sibling = $this->factory->folder();
        $moved = $this->factory->folder((int) $parent->getId());
        $child = $this->factory->folder((int) $moved->getId());
        $grandchild = $this->factory->folder((int) $child->getId());

        $select = $this->sheet((int) $moved->getId())->filter('select[name="thelia_folder_modification[parent]"]');

        self::assertCount(1, $select);
        self::assertSame((string) $parent->getId(), $select->filter('option[selected]')->attr('value'));

        $offered = $select->filter('option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));
        self::assertContains('0', $offered, 'The root is offered.');
        self::assertContains((string) $sibling->getId(), $offered);
        foreach ([$moved, $child, $grandchild] as $excluded) {
            self::assertNotContains((string) $excluded->getId(), $offered);
        }
    }

    public function testChoosingAnotherParentMovesTheFolder(): void
    {
        $moved = $this->factory->folder((int) $this->factory->folder()->getId());
        $target = $this->factory->folder();

        $form = $this->sheet((int) $moved->getId())->filter('[data-testid="folder-edit-save-stay"]')->form();
        $form['thelia_folder_modification[parent]']->select((string) $target->getId());
        $this->client->submit($form);

        $moved->reload(false, $this->getPropelConnection());
        self::assertSame((int) $target->getId(), (int) $moved->getParent());
    }

    private function sheet(int $folderId): Crawler
    {
        $crawler = $this->client->request('GET', '/admin/folders/update/'.$folderId);
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
