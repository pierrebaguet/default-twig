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

namespace BackOfficeDefaultTwigBundle\Tests\Query;

use BackOfficeDefaultTwigBundle\Repository\CustomerRepository;
use BackOfficeDefaultTwigBundle\Repository\OrderRepository;
use BackOfficeDefaultTwigBundle\Service\Customer\CustomerFilterCatalog;
use BackOfficeDefaultTwigBundle\Service\Order\OrderAccess;
use BackOfficeDefaultTwigBundle\Service\Order\OrderFilterCatalog;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The bounds of the range sliders of the order and customer lists only size a slider, and
 * reading them walks every order of the shop: they are kept for an hour. An order placed
 * meanwhile does not move them, and an administrator restricted to some sale units never
 * reads the figure of another.
 */
final class BoundsCacheTest extends IntegrationTestCase
{
    private FixtureFactory $factory;

    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = $this->createFixtureFactory();
        $this->cache = new ArrayAdapter();
    }

    public function testTheAmountBoundsAreKeptOnceRead(): void
    {
        $orders = $this->orders($this->cache);
        $before = $orders->getAmountBounds()['max'];

        $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID, 'postage' => '9000000']);

        self::assertSame($before, $orders->getAmountBounds()['max'], 'The second read comes from the cache.');
        self::assertGreaterThan($before, $this->orders(null)->getAmountBounds()['max'], 'Without the cache the new order stretches the bounds.');
    }

    public function testTheItemsBoundsAreKeptOnceRead(): void
    {
        $orders = $this->orders($this->cache);
        $before = $orders->getItemsBounds()['max'];

        $order = $this->factory->order();
        for ($i = 0; $i < $before + 20; ++$i) {
            $this->factory->orderProduct($order);
        }

        self::assertSame($before, $orders->getItemsBounds()['max']);
        self::assertGreaterThan($before, $this->orders(null)->getItemsBounds()['max']);
    }

    public function testTheTotalSpentBoundsAreKeptOnceRead(): void
    {
        $customers = $this->customers($this->cache);
        $before = $customers->getTotalSpentBounds()['max'];

        $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID, 'postage' => '9000000']);

        self::assertSame($before, $customers->getTotalSpentBounds()['max']);
        self::assertGreaterThan($before, $this->customers(null)->getTotalSpentBounds()['max']);
    }

    public function testTheOrderCountBoundsAreKeptOnceRead(): void
    {
        $customers = $this->customers($this->cache);
        $before = $customers->getOrderCountBounds()['max'];

        $customer = $this->factory->customer($this->factory->customerTitle());
        for ($i = 0; $i < $before + 20; ++$i) {
            $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        }

        self::assertSame($before, $customers->getOrderCountBounds()['max']);
        self::assertGreaterThan($before, $this->customers(null)->getOrderCountBounds()['max']);
    }

    public function testAnAdministratorRestrictedToASaleUnitDoesNotReadTheFigureOfAnother(): void
    {
        $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID, 'postage' => '9000000']);

        $everything = $this->orders($this->cache)->getAmountBounds()['max'];
        $restricted = new OrderRepository(new OrderAccess($this->scopeLimitedTo([0])), $this->cache);

        self::assertGreaterThan(1000000.0, $everything);
        self::assertLessThan($everything, $restricted->getAmountBounds()['max'], 'A unit that holds no order has no large amount, whatever another administrator caches.');
        self::assertSame($everything, $this->orders($this->cache)->getAmountBounds()['max']);
    }

    public function testAnAdministratorRestrictedToASaleUnitDoesNotReadTheSpendingBoundsOfAnother(): void
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        for ($i = 0; $i < 30; ++$i) {
            $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID, 'postage' => '9000000']);
        }

        $everything = $this->customers($this->cache);
        $orderAccess = new OrderAccess($this->scopeLimitedTo([0]));
        $restricted = new CustomerRepository(new OrderRepository($orderAccess, $this->cache), $orderAccess, new PortfolioAccess(new PortfolioResolver()));

        self::assertLessThan($everything->getTotalSpentBounds()['max'], $restricted->getTotalSpentBounds()['max']);
        self::assertLessThan($everything->getOrderCountBounds()['max'], $restricted->getOrderCountBounds()['max']);
    }

    public function testTheMemoisedBoundsAreForgottenWithTheRequest(): void
    {
        $memoised = [
            CustomerFilterCatalog::class => ['totalSpentBounds', 'orderCountBounds'],
            OrderFilterCatalog::class => ['amountBounds', 'itemsBounds'],
        ];

        foreach ($memoised as $class => $properties) {
            $catalog = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            self::assertInstanceOf(ResetInterface::class, $catalog);
            foreach ($properties as $property) {
                (new \ReflectionProperty($class, $property))->setValue($catalog, ['min' => 0, 'max' => 1, 'step' => 1]);
            }

            $catalog->reset();

            foreach ($properties as $property) {
                self::assertNull((new \ReflectionProperty($class, $property))->getValue($catalog));
            }
        }
    }

    private function orders(?ArrayAdapter $cache): OrderRepository
    {
        return new OrderRepository(new OrderAccess(new AdminSaleUnitScope()), $cache);
    }

    private function customers(?ArrayAdapter $cache): CustomerRepository
    {
        return new CustomerRepository($this->orders($cache), new OrderAccess(new AdminSaleUnitScope()), new PortfolioAccess(new PortfolioResolver()));
    }

    /**
     * @param list<int> $saleUnitIds
     */
    private function scopeLimitedTo(array $saleUnitIds): AdminSaleUnitScope
    {
        return new class($saleUnitIds) extends AdminSaleUnitScope {
            /**
             * @param list<int> $saleUnitIds
             */
            public function __construct(private readonly array $saleUnitIds)
            {
                parent::__construct();
            }

            public function allowedSaleUnitIds(?\Thelia\Model\Admin $admin = null): array
            {
                return $this->saleUnitIds;
            }
        };
    }
}
