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
use Thelia\Core\Event\Hook\HookRenderEvent;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The block under the delivery card of the order sheet reaches the modules that listen to it.
 */
final class OrderDeliveryModuleHookTest extends WebIntegrationTestCase
{
    private const HOOK_EVENT = 'hook.'.TemplateDefinition::BACK_OFFICE.'.order-edit.delivery-module-bottom';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private ?\Closure $listener = null;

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
        if (null !== $this->listener) {
            $this->getService(EventDispatcherInterface::class)->removeListener(self::HOOK_EVENT, $this->listener);
        }
        if (isset($this->injector)) {
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testADeliveryModuleWritesUnderTheDeliveryCard(): void
    {
        $order = $this->factory->order($this->factory->customer($this->factory->customerTitle()), ['statusCode' => OrderStatus::CODE_PAID]);

        $seen = [];
        $this->listener = static function (HookRenderEvent $event) use (&$seen): void {
            $seen[] = (int) $event->getArgument('module_id');
            $event->add('<p data-testid="module-delivery-block">Parcel export</p>');
        };
        $this->getService(EventDispatcherInterface::class)->addListener(self::HOOK_EVENT, $this->listener);

        $crawler = $this->client->request('GET', '/admin/order/update/'.$order->getId());
        self::assertResponseIsSuccessful();

        self::assertSame([$order->getDeliveryModuleId()], $seen, 'The listener is told which delivery module the order uses.');
        self::assertCount(1, $crawler->filter('[data-testid="order-delivery"] [data-testid="module-delivery-block"]'));
    }
}
