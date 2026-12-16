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
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\FeatureFlag\FeatureFlags;
use Thelia\Model\Admin;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;
use Thelia\Tests\Support\FeatureFlag\TestFeatureFlags;

/**
 * Configuration > Feature flags: every declared flag with what it switches, its state,
 * where that comes from and its removal version; a switch for the flags the merchant may
 * switch, refused for a technical flag, for a flag an environment variable decides, and
 * to an administrator who may only view the configuration.
 *
 * The flags are the two of the test environment (tests/Support of the core).
 */
final class FeatureFlagScreenTest extends WebIntegrationTestCase
{
    private const string URL = '/admin/configuration/feature-flags';
    private const string SWITCH_URL = '/admin/configuration/feature-flags/switch';
    private const string MERCHANT_VARIABLE = 'FEATURE_FLAG_TEST_MERCHANT_FLAG';

    private ?AdminSessionInjector $injector = null;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        // The theme runs on the published core as well, which may predate the feature
        // flags, and whose test environment declares no flag to switch.
        if (!FeatureFlagSupport::coreHasFeatureFlags() || !class_exists(TestFeatureFlags::class)) {
            self::markTestSkipped('The core does not carry the feature flags: FeatureFlagWithoutCoreTest covers the back office.');
        }

        $injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($injector);
        $this->injector = $injector;

        // Built without createFixtureFactory(): that helper pushes a synthetic request
        // the SecurityContext would then read its session from.
        $this->factory = new FixtureFactory($this->getPropelConnection());
    }

    protected function tearDown(): void
    {
        unset($_ENV[self::MERCHANT_VARIABLE]);
        $this->injector?->clear();
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheConfigurationOffersTheScreen(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/configuration');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href$="'.self::URL.'"]'));
    }

    public function testEveryFlagIsListedWithWhatItSwitchesItsStateItsSourceAndItsRemovalVersion(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', self::URL);

        self::assertResponseIsSuccessful();

        $merchant = $crawler->filter('[data-testid="feature-flag-row-test_merchant_flag"]');
        self::assertCount(1, $merchant);
        self::assertStringContainsString('A flag of the test suites the merchant may switch.', $merchant->text());
        self::assertStringContainsString('99.0', $merchant->text());
        self::assertSame('Off', trim($merchant->filter('[data-testid="feature-flag-state-test_merchant_flag"]')->text()));
        self::assertSame('Default value', trim($merchant->filter('[data-testid="feature-flag-source-test_merchant_flag"]')->text()));
        self::assertCount(1, $merchant->filter('form[data-testid="feature-flag-switch-test_merchant_flag"]'));
        self::assertCount(0, $merchant->filter('[data-testid="feature-flag-technical-test_merchant_flag"]'));
        self::assertCount(0, $merchant->filter('[data-testid="feature-flag-overdue-test_merchant_flag"]'));

        $technical = $crawler->filter('[data-testid="feature-flag-row-test_technical_flag"]');
        self::assertCount(1, $technical);
        self::assertCount(1, $technical->filter('[data-testid="feature-flag-technical-test_technical_flag"]'));
        self::assertCount(0, $technical->filter('form'), 'A technical flag is only shown.');
    }

    public function testAFlagSwitchedOnIsOnFromTheNextPageAndTheSwitchIsLogged(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', self::URL);
        $this->client->submit($crawler->filter('form[data-testid="feature-flag-switch-test_merchant_flag"]')->form());

        self::assertResponseRedirects(self::URL);

        $crawler = $this->client->followRedirect();
        self::assertSame('On', trim($crawler->filter('[data-testid="feature-flag-state-test_merchant_flag"]')->text()));
        self::assertSame('Store setting', trim($crawler->filter('[data-testid="feature-flag-source-test_merchant_flag"]')->text()));
        self::assertTrue($this->featureFlags()->isEnabled(TestFeatureFlags::MERCHANT_FLAG));

        self::assertNotNull(
            AdminLogQuery::create()->filterByMessage('%"test_merchant_flag" switched on%', Criteria::LIKE)->findOne(),
            'Who switched a flag, and when, is in the administration logs.',
        );

        // And back off: "0" is stored, the flag does not fall back to its default.
        $this->client->submit($crawler->filter('form[data-testid="feature-flag-switch-test_merchant_flag"]')->form());
        $crawler = $this->client->followRedirect();

        self::assertSame('Off', trim($crawler->filter('[data-testid="feature-flag-state-test_merchant_flag"]')->text()));
        self::assertSame('Store setting', trim($crawler->filter('[data-testid="feature-flag-source-test_merchant_flag"]')->text()));
    }

    public function testAFlagTheEnvironmentDecidesCannotBeSwitched(): void
    {
        $this->loginAs($this->factory->admin());
        $token = $this->switchToken();
        $_ENV[self::MERCHANT_VARIABLE] = '1';

        $crawler = $this->client->request('GET', self::URL);

        self::assertStringContainsString(self::MERCHANT_VARIABLE, $crawler->filter('[data-testid="feature-flag-source-test_merchant_flag"]')->text());
        self::assertCount(0, $crawler->filter('form[data-testid="feature-flag-switch-test_merchant_flag"]'));

        $this->client->request('POST', self::SWITCH_URL, ['_token' => $token, 'key' => TestFeatureFlags::MERCHANT_FLAG, 'enabled' => '0']);
        $crawler = $this->client->followRedirect();

        self::assertCount(1, $crawler->filter('[data-testid="bo-flash-danger"]'));
        self::assertNull(ConfigQuery::create()->findOneByName('feature_flag.'.TestFeatureFlags::MERCHANT_FLAG), 'Nothing is written.');
    }

    public function testATechnicalFlagCannotBeSwitched(): void
    {
        $this->loginAs($this->factory->admin());

        $this->client->request('POST', self::SWITCH_URL, ['_token' => $this->switchToken(), 'key' => TestFeatureFlags::TECHNICAL_FLAG, 'enabled' => '1']);
        $crawler = $this->client->followRedirect();

        self::assertCount(1, $crawler->filter('[data-testid="bo-flash-danger"]'));
        self::assertNull(ConfigQuery::create()->findOneByName('feature_flag.'.TestFeatureFlags::TECHNICAL_FLAG));
        self::assertFalse($this->featureFlags()->isEnabled(TestFeatureFlags::TECHNICAL_FLAG));
    }

    public function testASwitchWithoutAValidTokenIsRefused(): void
    {
        $this->loginAs($this->factory->admin());

        $this->client->request('POST', self::SWITCH_URL, ['_token' => 'forged', 'key' => TestFeatureFlags::MERCHANT_FLAG, 'enabled' => '1']);

        self::assertNull(ConfigQuery::create()->findOneByName('feature_flag.'.TestFeatureFlags::MERCHANT_FLAG));
    }

    public function testAnAdministratorWhoMayOnlyViewTheConfigurationSeesTheFlagsWithoutASwitch(): void
    {
        $this->loginAs($this->factory->restrictedAdmin([AdminResources::CONFIG => [AccessManager::VIEW]]));

        $crawler = $this->client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-testid="feature-flag-row-test_merchant_flag"]');
        self::assertCount(1, $row);
        self::assertCount(0, $crawler->filter('form[data-testid^="feature-flag-switch-"]'));
        self::assertStringNotContainsString('Decided by the environment', $row->text(), 'No environment variable decides this flag.');

        $this->client->request('POST', self::SWITCH_URL, ['_token' => 'any', 'key' => TestFeatureFlags::MERCHANT_FLAG, 'enabled' => '1']);

        self::assertResponseStatusCodeSame(403);
        self::assertNull(ConfigQuery::create()->findOneByName('feature_flag.'.TestFeatureFlags::MERCHANT_FLAG));
    }

    public function testAnAdministratorWithoutTheConfigurationIsRefusedTheScreen(): void
    {
        $this->loginAs($this->factory->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::VIEW]]));

        $this->client->request('GET', self::URL);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * The token of the switch forms, read the way the browser gets it.
     */
    private function switchToken(): string
    {
        $crawler = $this->client->request('GET', self::URL);

        return (string) $crawler->filter('form[data-testid="feature-flag-switch-test_merchant_flag"] input[name="_token"]')->attr('value');
    }

    private function featureFlags(): FeatureFlags
    {
        ConfigQuery::resetCache();

        return $this->getService(FeatureFlags::class);
    }

    private function loginAs(Admin $admin): void
    {
        $admin->eraseCredentials();
        $this->injector?->setAdmin($admin);
    }
}
