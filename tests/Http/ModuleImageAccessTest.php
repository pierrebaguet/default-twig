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
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\ModuleImageTableMap;
use Thelia\Model\Module;
use Thelia\Model\ModuleImage;
use Thelia\Model\ModuleImageQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The images of a module are written with the access of the profile on that module, the one
 * the stored image belongs to and not the one the address names.
 */
final class ModuleImageAccessTest extends WebIntegrationTestCase
{
    private const ALL_ACCESSES = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private AdminSessionInjector $injector;

    /** @var list<string> */
    private array $files = [];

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
        foreach (array_filter(array_unique($this->files), is_file(...)) as $file) {
            unlink($file);
        }

        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, int}> the action, and the status it answers when accepted
     */
    public static function imageActions(): iterable
    {
        yield 'deletion' => ['delete', 200];
        yield 'visibility' => ['toggle', 200];
        yield 'position' => ['update-position', 200];
        yield 'title' => ['update-title', 302];
        yield 'inline wording' => ['update-inline', 302];
        yield 'edit page' => ['view', 200];
        yield 'edit form' => ['update', 422];
        yield 'upload' => ['save-ajax', 200];
    }

    #[DataProvider('imageActions')]
    public function testTheImagesOfAModuleOutOfTheProfileAreRefused(string $action, int $accepted): void
    {
        $module = $this->module('Cheque');
        $image = $this->image($module);
        $before = $this->state($module);

        self::assertSame(403, $this->play($this->moduleAdmin('CustomDelivery'), $action, $image));
        self::assertSame($before, $this->state($module));
    }

    #[DataProvider('imageActions')]
    public function testTheImagesOfAModuleOfTheProfileAreAccepted(string $action, int $accepted): void
    {
        self::assertSame($accepted, $this->play($this->moduleAdmin('Cheque'), $action, $this->image($this->module('Cheque'))));
    }

    #[DataProvider('imageActions')]
    public function testASuperAdministratorIsAccepted(string $action, int $accepted): void
    {
        self::assertSame($accepted, $this->play($this->factory()->admin(), $action, $this->image($this->module('Cheque'))));
    }

    /**
     * The address of a move names a parent, the body names the image: the image decides.
     */
    public function testNamingAModuleOfTheProfileInTheAddressOpensNoOtherImage(): void
    {
        $foreign = $this->module('Cheque');
        $image = $this->image($foreign);
        $before = $this->state($foreign);

        self::assertSame(403, $this->play($this->moduleAdmin('CustomDelivery'), 'update-position', $image, $this->module('CustomDelivery')));
        self::assertSame(403, $this->play($this->moduleAdmin('CustomDelivery'), 'delete', $image, parentType: 'Module'));
        self::assertSame($before, $this->state($foreign));
    }

    public function testAKindOfFileModulesDoNotHaveIsStillAnsweredAsAnError(): void
    {
        $this->signIn($this->moduleAdmin('Cheque'));
        $token = (string) $this->client->request('GET', '/admin/modules')->filter('meta[name="bo-token"]')->attr('content');

        $this->client->request('POST', '/admin/document/type/module/1/delete', ['_token' => $token]);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
    }

    public function testTheSheetOfAModuleOutOfTheProfileIsReadWithoutTheUploadForm(): void
    {
        $this->signIn($this->moduleAdmin('CustomDelivery'));

        $own = $this->client->request('GET', '/admin/image/type/module/'.$this->module('CustomDelivery')->getId().'/form-ajax')->filter('input[type="file"]');
        $other = $this->client->request('GET', '/admin/image/type/module/'.$this->module('Cheque')->getId().'/form-ajax');
        $status = $this->client->getResponse()->getStatusCode();

        self::assertGreaterThan(0, \count($own));
        self::assertSame(200, $status);
        self::assertCount(0, $other->filter('input[type="file"]'));
    }

    private function play(Admin $admin, string $action, ModuleImage $image, ?Module $named = null, string $parentType = 'module'): int
    {
        $this->signIn($admin);
        $token = (string) $this->client->request('GET', '/admin/modules')->filter('meta[name="bo-token"]')->attr('content');
        $named ??= $this->module('Cheque');
        $fields = ['_token' => $token, 'title' => 'Changed', 'file_id' => (string) $image->getId(), 'position' => '2'];
        $prefix = '/admin/image/type/'.$parentType.'/';

        match ($action) {
            'view' => $this->client->request('GET', $prefix.$image->getId().'/update'),
            'save-ajax' => $this->client->request('POST', $prefix.$named->getId().'/save-ajax', $fields, ['file' => $this->png()]),
            'update-position' => $this->client->request('POST', $prefix.$named->getId().'/update-position', $fields),
            default => $this->client->request('POST', $prefix.$image->getId().'/'.$action, $fields),
        };

        foreach (ModuleImageQuery::create()->filterByModuleId($named->getId())->find($this->getPropelConnection()) as $stored) {
            $this->files[] = $stored->getUploadDir().\DIRECTORY_SEPARATOR.$stored->getFile();
        }

        return $this->client->getResponse()->getStatusCode();
    }

    private function image(Module $module): ModuleImage
    {
        $directory = (new ModuleImage())->getUploadDir();
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }
        $file = 'module-access-'.bin2hex(random_bytes(6)).'.png';
        copy($this->png()->getPathname(), $directory.\DIRECTORY_SEPARATOR.$file);
        $this->files[] = $directory.\DIRECTORY_SEPARATOR.$file;

        foreach ([$file, 'second-'.$file] as $name) {
            $image = (new ModuleImage())->setModuleId($module->getId())->setFile($name)->setVisible(1)->setLocale('en_US')->setTitle('Stored');
            $image->save($this->getPropelConnection());
            $first ??= $image;
        }

        return $first;
    }

    /**
     * @return list<array{int, int, int, string|null}>
     */
    private function state(Module $module): array
    {
        ModuleImageTableMap::clearInstancePool();
        $state = [];
        foreach (ModuleImageQuery::create()->filterByModuleId($module->getId())->orderById()->find($this->getPropelConnection()) as $image) {
            $state[] = [(int) $image->getId(), (int) $image->getVisible(), (int) $image->getPosition(), $image->setLocale('en_US')->getTitle()];
        }

        return $state;
    }

    private function png(): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'module_access_');
        $canvas = imagecreatetruecolor(4, 4);
        imagepng($canvas, $path);
        $this->files[] = $path;

        return new UploadedFile($path, 'module.png', 'image/png', null, true);
    }

    private function module(string $code): Module
    {
        $module = ModuleQuery::create()->findOneByCode($code, $this->getPropelConnection());
        self::assertNotNull($module);

        return $module;
    }

    private function moduleAdmin(string $moduleCode): Admin
    {
        $admin = $this->factory()->restrictedAdmin([AdminResources::MODULE => self::ALL_ACCESSES]);
        $access = new AccessManager(0);
        $access->build(self::ALL_ACCESSES);
        (new ProfileModule())
            ->setProfileId($admin->getProfileId())
            ->setModuleId($this->module($moduleCode)->getId())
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
