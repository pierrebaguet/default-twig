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
use Thelia\Model\Admin;
use Thelia\Model\AdminQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The password of an administrator has the length the shop asks for (minimum_admin_password_length)
 * on the administrators screen too, as when the administrator sets it from the link of a mail.
 */
final class AdministratorPasswordLengthTest extends WebIntegrationTestCase
{
    private const URL = '/admin/configuration/administrators';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private string $lengthBefore;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop.');
        }

        $this->lengthBefore = (string) ConfigQuery::getMinimuAdminPasswordLength();
        ConfigQuery::write('minimum_admin_password_length', '10');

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
            ConfigQuery::write('minimum_admin_password_length', $this->lengthBefore);
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
        ConfigQuery::resetCache();
    }

    public function testAnAdministratorIsNotCreatedWithAPasswordBelowTheLengthOfTheShop(): void
    {
        $this->submit('/add', 'thelia_administrator_create', ['login' => 'short-one', 'password' => 'nine-char']);

        self::assertStringContainsString('Password must be at least 10 characters long.', (string) $this->client->getResponse()->getContent());
        self::assertNull(AdminQuery::create()->findOneByLogin('short-one'));

        $this->submit('/add', 'thelia_administrator_create', ['login' => 'long-one', 'password' => 'ten-chars!']);

        self::assertTrue($this->client->getResponse()->isRedirect(self::URL));
        self::assertNotNull(AdminQuery::create()->findOneByLogin('long-one'));
    }

    public function testAPasswordIsNotChangedForOneBelowTheLengthOfTheShop(): void
    {
        $target = $this->factory->admin();
        $hash = $this->hashOf($target);

        $this->update($target, 'nine-char');

        self::assertStringContainsString('Password must be at least 10 characters long.', (string) $this->client->getResponse()->getContent());
        self::assertSame($hash, $this->hashOf($target));

        $this->update($target, 'ten-chars!');

        self::assertTrue($this->client->getResponse()->isRedirect(self::URL));
        self::assertTrue(password_verify('ten-chars!', $this->hashOf($target)));
    }

    public function testAnAdministratorIsSavedWithoutTouchingThePassword(): void
    {
        $target = $this->factory->admin();
        $hash = $this->hashOf($target);

        $this->update($target, '', 'Renamed');

        self::assertTrue($this->client->getResponse()->isRedirect(self::URL));
        self::assertSame($hash, $this->hashOf($target));
        self::assertSame('Renamed', AdminQuery::create()->findPk($target->getId())?->getFirstname());
    }

    private function update(Admin $target, string $password, string $firstname = 'Same'): void
    {
        $this->submit('/save', 'thelia_administrator_update_'.$target->getId(), [
            'id' => (string) $target->getId(),
            'login' => (string) $target->getLogin(),
            'password' => $password,
            'firstname' => $firstname,
        ]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function submit(string $action, string $form, array $fields): void
    {
        $token = $this->client->request('GET', self::URL)->filter('input[name="'.$form.'[_token]"]')->attr('value');

        $this->client->request('POST', self::URL.$action, [$form => $fields + [
            'firstname' => 'Test',
            'lastname' => 'Administrator',
            'email' => uniqid('admin-', true).'@example.com',
            'profile' => '',
            'locale' => 'en_US',
            '_token' => (string) $token,
        ]]);
    }

    private function hashOf(Admin $admin): string
    {
        $stored = AdminQuery::create()->findPk($admin->getId());
        self::assertNotNull($stored);
        $stored->reload();

        return (string) $stored->getPassword();
    }
}
