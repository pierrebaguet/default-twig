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
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * An action on one module needs the access of the profile on that module, on top of the
 * right on the modules in general.
 */
final class ModuleAccessTest extends WebIntegrationTestCase
{
    private const ALL_ACCESSES = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private AdminSessionInjector $injector;

    /** @var list<array{string, callable}> */
    private array $listeners = [];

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
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        foreach ($this->listeners as [$eventName, $listener]) {
            $dispatcher->removeListener($eventName, $listener);
        }

        if (isset($this->injector)) {
            $dispatcher->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function moduleActions(): iterable
    {
        yield 'switch' => ['/admin/module/toggle-activation/%d', TheliaEvents::MODULE_TOGGLE_ACTIVATION, []];
        yield 'deletion' => ['/admin/module/delete', TheliaEvents::MODULE_DELETE, []];
        yield 'position' => ['/admin/module/update-position', TheliaEvents::MODULE_UPDATE_POSITION, ['position' => '1']];
        yield 'information' => ['/admin/module/save', TheliaEvents::MODULE_UPDATE, ['title' => 'Changed', 'locale' => 'en_US']];
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('moduleActions')]
    public function testAModuleOutOfTheProfileIsRefused(string $path, string $eventName, array $fields): void
    {
        self::assertSame([403, 0], $this->play($this->moduleAdmin('CustomDelivery'), $path, $eventName, $fields));
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('moduleActions')]
    public function testAModuleOfTheProfileIsAccepted(string $path, string $eventName, array $fields): void
    {
        self::assertSame([302, 1], $this->play($this->moduleAdmin('Cheque'), $path, $eventName, $fields));
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('moduleActions')]
    public function testASuperAdministratorIsAccepted(string $path, string $eventName, array $fields): void
    {
        self::assertSame([302, 1], $this->play($this->factory()->admin(), $path, $eventName, $fields));
    }

    public function testTheListOffersTheDeletionOfTheModulesOfTheProfileOnly(): void
    {
        $this->signIn($this->moduleAdmin('Cheque'));

        $crawler = $this->client->request('GET', '/admin/modules');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="module-row-Cheque"] [data-testid="datatable-action-delete"]'));
        self::assertCount(0, $crawler->filter('[data-testid="module-row-CustomDelivery"] [data-testid="datatable-action-delete"]'));
    }

    public function testTheSheetOffersTheSaveOfTheModulesOfTheProfileOnly(): void
    {
        $this->signIn($this->moduleAdmin('Cheque'));

        foreach (['Cheque' => [2, 1], 'CustomDelivery' => [0, 0]] as $code => [$buttons, $uploads]) {
            $module = ModuleQuery::create()->findOneByCode($code, $this->getPropelConnection());
            $crawler = $this->client->request('GET', '/admin/module/update/'.$module?->getId());

            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertCount($buttons, $crawler->filter('[data-testid="module-edit-form"] button[type="submit"]'), $code);
            self::assertCount($uploads, $crawler->filter('[data-testid="bo-file-upload-form-image"]'), $code);
            self::assertCount(1, $crawler->filter('[data-testid="module-edit-form"] a[href$="/admin/modules"]'), $code);
        }
    }

    public function testTheListOffersTheSwitchTheSelectionAndTheEditionOfTheModulesOfTheProfileOnly(): void
    {
        $this->signIn($this->moduleAdmin('Cheque'));

        $crawler = $this->client->request('GET', '/admin/modules');

        foreach (['module-toggle-%s', 'module-select-%s'] as $control) {
            self::assertCount(1, $crawler->filter(\sprintf('[data-testid="'.$control.'"]', 'Cheque')));
            self::assertCount(0, $crawler->filter(\sprintf('[data-testid="'.$control.'"]', 'CustomDelivery')));
        }
        self::assertCount(1, $crawler->filter('[data-testid="module-row-Cheque"] [data-testid="datatable-action-edit"]'));
        self::assertCount(0, $crawler->filter('[data-testid="module-row-CustomDelivery"] [data-testid="datatable-action-edit"]'));
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array{int, int} the status of the answer, and how many times the action was dispatched
     */
    private function play(Admin $admin, string $path, string $eventName, array $fields): array
    {
        $module = ModuleQuery::create()->findOneByCode('Cheque', $this->getPropelConnection());
        self::assertNotNull($module, 'The test shop has the Cheque module.');
        $this->signIn($admin);

        $crawler = $this->client->request('GET', '/admin/modules');
        $token = (string) $crawler->filter('meta[name="bo-token"]')->attr('content');

        $dispatched = 0;
        $listener = static function (Event $event) use (&$dispatched): void {
            ++$dispatched;
            // The module stays as it is: only who may ask for the action matters here.
            $event->stopPropagation();
        };
        $this->listeners[] = [$eventName, $listener];
        $this->getService(EventDispatcherInterface::class)->addListener($eventName, $listener, 1000);

        $this->client->request('POST', \sprintf($path, $module->getId()), $fields + ['module_id' => (string) $module->getId(), '_token' => $token]);

        return [$this->client->getResponse()->getStatusCode(), $dispatched];
    }

    private function moduleAdmin(string $moduleCode): Admin
    {
        $admin = $this->factory()->restrictedAdmin([AdminResources::MODULE => self::ALL_ACCESSES]);
        $module = ModuleQuery::create()->findOneByCode($moduleCode, $this->getPropelConnection());
        self::assertNotNull($module);

        $access = new AccessManager(0);
        $access->build(self::ALL_ACCESSES);
        (new ProfileModule())
            ->setProfileId($admin->getProfileId())
            ->setModuleId($module->getId())
            ->setAccess($access->getAccessValue())
            ->save($this->getPropelConnection());

        return $admin;
    }

    private function signIn(Admin $admin): void
    {
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    private function factory(): FixtureFactory
    {
        return new FixtureFactory($this->getPropelConnection());
    }
}
