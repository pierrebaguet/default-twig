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

use BackOfficeDefaultTwigBundle\BackOfficeDefaultTwigBundle;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Model\ConfigQuery;
use Thelia\Model\HookQuery;
use Thelia\Model\Map\ModuleHookTableMap;
use Thelia\Model\ModuleHook;
use Thelia\Model\ModuleHookQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/** The filters of the page read the rows, and hide a hook without any: a row they cannot read empties the page. */
final class ModuleHookListTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private int $moduleHookId;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== BackOfficeDefaultTwigBundle::ACTIVE_TEMPLATE_NAME) {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $hook = HookQuery::create()->filterByType(TemplateDefinition::BACK_OFFICE)->filterByActivate(true)->filterByByModule(false)->findOne();
        $module = ModuleQuery::create()->filterByActivate(1)->findOne();
        self::assertNotNull($hook);
        self::assertNotNull($module);
        $moduleHook = (new ModuleHook())
            ->setHookId($hook->getId())
            ->setModuleId($module->getId())
            ->setClassname('test.hook')
            ->setMethod('onTest')
            ->setActive(true)
            ->setHookActive(true)
            ->setModuleActive(true)
            ->setPosition(1)
            ->setTemplates('');
        $moduleHook->save($this->getPropelConnection());
        $this->moduleHookId = (int) $moduleHook->getId();
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testARowSaysToTheFiltersWhatItIs(): void
    {
        $row = $this->client->request('GET', '/admin/module-hooks')->filter('.module-hook-group tr.module-hook-row[data-row-id="'.$this->moduleHookId.'"]');

        self::assertCount(1, $row);
        self::assertSame('1', $row->attr('data-active'));
        self::assertNotSame('', (string) $row->attr('data-module-id'));
    }

    public function testTheSwitchOfARowChangesTheActivation(): void
    {
        $form = $this->client->request('GET', '/admin/module-hooks')->filter('form[data-testid="module-hook-toggle-form-'.$this->moduleHookId.'"]')->form();

        $this->client->submit($form);

        ModuleHookTableMap::clearInstancePool();
        self::assertFalse((bool) ModuleHookQuery::create()->findPk($this->moduleHookId)?->getActive());
    }
}
