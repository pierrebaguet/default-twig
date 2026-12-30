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
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\Trait\RecordsSqlQueries;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The bounds of the range sliders of the order and customer lists walk every order of the shop:
 * the lists never read them, their filter panel asks for them when it opens.
 */
final class ListFilterBoundsTest extends WebIntegrationTestCase
{
    use RecordsSqlQueries;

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
        // Kept for an hour, whatever test read them first.
        $this->getService('cache.app')->clear();
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
            $this->getService('cache.app')->clear();
        }

        parent::tearDown();
    }

    /**
     * @param list<string> $sliders
     */
    #[DataProvider('lists')]
    public function testTheListLeavesTheBoundsToItsFilterPanel(string $list, string $bounds, array $sliders): void
    {
        $crawler = null;
        $statements = $this->recordSqlQueries(function () use ($list, &$crawler): void {
            $crawler = $this->client->request('GET', $list);
        });
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($statements);
        self::assertSame([], self::boundsStatements($statements), 'The list reads no bounds.');

        $form = $crawler->filter('form[data-controller="bo-lazy-bounds"]');
        self::assertSame($bounds, $form->attr('data-bo-lazy-bounds-url-value'));
        self::assertSame($sliders, $form->filter('[data-bo-lazy-bounds-target="slider"][data-bo-range-slider-pending-value="true"]')->extract(['data-bounds']));
        self::assertCount(4, $form->filter('input[type="range"][disabled]'), 'The thumbs wait for the bounds.');
        self::assertCount(0, $form->filter('.bo-range-slider input[name][disabled]'), 'The fields next to them do not.');

        $statements = $this->recordSqlQueries(function () use ($bounds): void {
            $this->client->request('GET', $bounds);
        });
        self::assertResponseIsSuccessful();
        self::assertCount(2, self::boundsStatements($statements));
        self::assertSame($sliders, array_keys($this->json()));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function lists(): iterable
    {
        yield 'orders' => ['/admin/orders', '/admin/orders/filter-bounds', ['amount', 'items']];
        yield 'customers' => ['/admin/customers', '/admin/customers/filter-bounds', ['total', 'orders']];
    }

    public function testTheBoundsHoldTheLargestFiguresOfTheShop(): void
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID, 'postage' => '8000400']);
        $second = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID, 'postage' => '1000000']);
        for ($line = 0; $line < 302; ++$line) {
            $this->factory->orderProduct($second, ['price' => '0', 'quantity' => 1]);
        }

        $this->client->request('GET', '/admin/orders/filter-bounds');
        $orders = $this->json();
        self::assertEquals(['min' => 0, 'max' => 8001000, 'step' => 100], $orders['amount'], 'The largest order, rounded up to the thousand.');
        self::assertEquals(['min' => 0, 'max' => 305, 'step' => 1], $orders['items'], 'The longest order, rounded up to five.');

        $this->client->request('GET', '/admin/customers/filter-bounds');
        self::assertEquals(['min' => 0, 'max' => 9001000, 'step' => 100], $this->json()['total'], 'Both orders of the customer add up.');
    }

    public function testTheBoundsAskForTheRightOfTheirList(): void
    {
        $addresses = [AdminResources::ORDER => '/admin/orders/filter-bounds', AdminResources::CUSTOMER => '/admin/customers/filter-bounds'];

        foreach (array_keys($addresses) as $granted) {
            $admin = $this->factory->restrictedAdmin([$granted => [AccessManager::VIEW]]);
            $admin->eraseCredentials();
            $this->injector->setAdmin($admin);

            foreach ($addresses as $resource => $address) {
                $this->client->request('GET', $address);
                self::assertResponseStatusCodeSame($resource === $granted ? 200 : 403, $address.' with '.$granted);
            }
        }
    }

    /**
     * @param list<string> $statements
     *
     * @return list<string>
     */
    private static function boundsStatements(array $statements): array
    {
        return array_values(array_filter($statements, static fn (string $statement): bool => str_contains($statement, 'AS max_val')));
    }

    /**
     * @return array<string, array{min: int|float, max: int|float, step: int}>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
