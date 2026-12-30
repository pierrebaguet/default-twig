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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The description of a module is typed on its page: where it is shown, its formatting stays
 * and nothing in it runs.
 */
final class ModuleDescriptionMarkupTest extends WebIntegrationTestCase
{
    private const DESCRIPTION = '<h3>Carrier</h3><strong>Next day</strong> delivery<img src="x" onerror="window.typed=1"><script>window.typed=2</script>';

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

    /**
     * @return iterable<string, array{string}>
     */
    public static function screens(): iterable
    {
        yield 'information of the module' => ['information'];
        yield 'delivery of the order' => ['order'];
    }

    #[DataProvider('screens')]
    public function testTheDescriptionKeepsItsFormattingAndLosesWhatWouldRun(string $screen): void
    {
        $order = $this->factory->order();
        $module = ModuleQuery::create()->findPk($order->getDeliveryModuleId());
        self::assertNotNull($module);
        $module->setLocale('en_US')->setDescription(self::DESCRIPTION)->save($this->getPropelConnection());

        $this->client->request('GET', 'order' === $screen
            ? '/admin/order/update/'.$order->getId().'?lang=en'
            : '/admin/module/information/'.$module->getId().'?lang=en');

        self::assertResponseStatusCodeSame(200);
        $html = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('Carrier<strong>Next day</strong> delivery', $html);
        self::assertStringNotContainsString('window.typed', $html);
    }
}
