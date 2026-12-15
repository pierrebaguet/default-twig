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

use BackOfficeDefaultTwigBundle\Service\Configuration\FeatureFlagSupport;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * On a core that predates the feature flags the back office is left as it was: no entry
 * in the configuration, and no route that answers.
 */
final class FeatureFlagWithoutCoreTest extends WebIntegrationTestCase
{
    private ?AdminSessionInjector $injector = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (FeatureFlagSupport::coreHasFeatureFlags()) {
            self::markTestSkipped('The core carries the feature flags: FeatureFlagScreenTest covers them.');
        }

        $injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($injector);
        $this->injector = $injector;

        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        // Null when the case was skipped before the session was set up.
        $this->injector?->clear();

        parent::tearDown();
    }

    public function testTheConfigurationDoesNotOfferTheScreen(): void
    {
        $crawler = $this->client->request('GET', '/admin/configuration');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href*="/admin/configuration/feature-flags"]'));
    }

    public function testTheScreenAnswersNotFound(): void
    {
        $this->client->request('GET', '/admin/configuration/feature-flags');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', '/admin/configuration/feature-flags/switch', ['key' => 'any', 'enabled' => '1']);
        self::assertResponseStatusCodeSame(404);
    }
}
