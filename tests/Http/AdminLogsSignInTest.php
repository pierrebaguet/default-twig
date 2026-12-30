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
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\AdminLog;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * Configuration > Administration logs, with the filters as the screen offers them: the sign-ins,
 * accepted or refused, are part of what it shows.
 */
final class AdminLogsSignInTest extends WebIntegrationTestCase
{
    private ?AdminSessionInjector $injector = null;

    private string $login = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->login = (string) $admin->getLogin();

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        if (null !== $this->injector) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheDefaultFiltersShowTheAcceptedAndTheRefusedSignIns(): void
    {
        $this->signInLine($this->login, 'accepted sign-in of this test');
        $this->signInLine('<no login>', 'refused sign-in of this test');

        $entries = $this->showWithTheFiltersAsOffered();

        self::assertStringContainsString('accepted sign-in of this test', $entries);
        self::assertStringContainsString('refused sign-in of this test', $entries);
    }

    private function showWithTheFiltersAsOffered(): string
    {
        $crawler = $this->client->request('GET', '/admin/configuration/adminLogs');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('[data-testid="admin-logs-filter-form"]')->form();
        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        return (new Crawler((string) $this->client->getResponse()->getContent()))->filter('body')->text();
    }

    private function signInLine(string $login, string $message): void
    {
        (new AdminLog())
            ->setAdminLogin($login)
            ->setAdminFirstname('-')
            ->setAdminLastname('-')
            ->setResource('admin')
            ->setAction('LOGIN')
            ->setMessage($message)
            ->setRequest('-')
            ->save($this->getPropelConnection());
    }
}
