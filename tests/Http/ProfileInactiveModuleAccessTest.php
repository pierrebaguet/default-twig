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
use Thelia\Core\Security\AccessManager;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModule;
use Thelia\Model\ProfileModuleQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The profile screen lists the switched off modules too: their access is given there, and
 * saving the profile, which rewrites every access, does not lose it.
 */
final class ProfileInactiveModuleAccessTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== BackOfficeDefaultTwigBundle::ACTIVE_TEMPLATE_NAME) {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheAccessOnASwitchedOffModuleIsShownAndSurvivesASave(): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $admin = $factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
        $profile = $factory->profile();

        $module = ModuleQuery::create()->findOneByCode('CustomDelivery', $this->getPropelConnection());
        self::assertNotNull($module);
        $module->setActivate(0)->save($this->getPropelConnection());

        $access = new AccessManager(0);
        $access->build([AccessManager::VIEW, AccessManager::UPDATE]);
        (new ProfileModule())
            ->setProfileId($profile->getId())
            ->setModuleId($module->getId())
            ->setAccess($access->getAccessValue())
            ->save($this->getPropelConnection());

        $crawler = $this->client->request('GET', '/admin/configuration/profiles/update/'.$profile->getId());
        $checked = $crawler->filter('input[name="module[CustomDelivery][]"][checked]')->extract(['value']);
        self::assertSame([AccessManager::VIEW, AccessManager::UPDATE], $checked);

        $this->client->submit($crawler->filter('[data-testid="profile-module-access-form"]')->form());

        self::assertTrue($this->client->getResponse()->isRedirect());
        $stored = ProfileModuleQuery::create()->filterByProfileId($profile->getId())->filterByModuleId($module->getId())->findOne($this->getPropelConnection());
        self::assertSame($access->getAccessValue(), $stored?->getAccess());
    }
}
