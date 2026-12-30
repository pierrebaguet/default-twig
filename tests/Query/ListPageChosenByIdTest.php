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
use BackOfficeDefaultTwigBundle\Service\Customer\CustomerFilters;
use BackOfficeDefaultTwigBundle\Service\Order\OrderAccess;
use BackOfficeDefaultTwigBundle\Service\Order\OrderFilters;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\HttpFoundation\Request;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Model\CountryQuery;
use Thelia\Model\Customer;
use Thelia\Model\Order;
use Thelia\Model\OrderAddressQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Trait\RecordsSqlQueries;

/**
 * A page of the order and customer lists is chosen on the ids alone, then read: the same rows in
 * the same order as one statement would give, every row on one page and one page only.
 */
final class ListPageChosenByIdTest extends IntegrationTestCase
{
    use RecordsSqlQueries;

    private FixtureFactory $factory;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = $this->createFixtureFactory();
        $this->customer = $this->factory->customer($this->factory->customerTitle(), ['lastname' => 'Paged'.bin2hex(random_bytes(4))]);
    }

    public function testThePagesOfOrdersFollowTheirDateThenTheirId(): void
    {
        $dates = ['2020-01-02', '2020-01-04', '2020-01-02', '2020-01-01', '2020-01-02'];
        $ids = [];
        foreach ($dates as $date) {
            $order = $this->factory->order($this->customer);
            $this->date('`order`', (int) $order->getId(), $date);
            $ids[] = (int) $order->getId();
        }
        [$a, $b, $c, $d, $e] = $ids;

        self::assertSame([[$b, $e], [$c, $a], [$d]], $this->orderPages([]));
        self::assertSame([[$d, $a], [$c, $e], [$b]], $this->orderPages(['direction' => 'asc']));
    }

    public function testAPageOfOrdersComesWithWhatItsRowsShow(): void
    {
        $this->factory->order($this->customer);

        $page = $this->orders()->findPaginated($this->orderFilters([]), 1, 25);
        $order = $page['rows']->getFirst();
        self::assertInstanceOf(Order::class, $order);

        $statements = $this->recordSqlQueries(static function () use ($order): void {
            $order->getCustomer()->getLastname();
            $order->getOrderAddressRelatedByDeliveryOrderAddressId()->getCountryId();
            $order->getModuleRelatedByPaymentModuleId()?->getCode();
            $order->getModuleRelatedByDeliveryModuleId()?->getCode();
        });
        self::assertSame([], $statements, 'The customer, the address and the modules are read with the page.');
    }

    public function testAListWithoutRowsIsEmpty(): void
    {
        $orders = $this->orders()->findPaginated($this->orderFilters([]), 3, 25);
        self::assertSame([0, 0, 1], [\count($orders['rows']), $orders['total'], $orders['lastPage']]);

        $customers = $this->customers()->findPaginated($this->customerFilters(['q' => 'nobody'.bin2hex(random_bytes(6))]), 1, 25);
        self::assertSame([0, 0, 1], [\count($customers['rows']), $customers['total'], $customers['lastPage']]);
    }

    public function testThePagesOfCustomersFollowTheirDateThenTheirId(): void
    {
        $ids = [];
        foreach (['2020-01-02', '2020-01-04', '2020-01-02', '2020-01-01', '2020-01-02'] as $date) {
            $customer = $this->factory->customer($this->factory->customerTitle(), ['lastname' => $this->customer->getLastname().'x']);
            $this->date('customer', (int) $customer->getId(), $date);
            $ids[] = (int) $customer->getId();
        }
        [$a, $b, $c, $d, $e] = $ids;

        self::assertSame([[$b, $e], [$c, $a], [$d]], $this->customerPages([]));
        self::assertSame([[$d, $a], [$c, $e], [$b]], $this->customerPages(['direction' => 'asc']));
        // Nobody bought anything: every total is the same, and the id decides.
        self::assertSame([[$e, $d], [$c, $b], [$a]], $this->customerPages(['order' => 'total_spent', 'direction' => 'desc']));
    }

    public function testACountryIsOfferedOnceAnOrderIsDeliveredThere(): void
    {
        $order = $this->factory->order($this->customer);
        $offered = $this->orders()->findReferencedDeliveryCountryIds();
        $unused = CountryQuery::create()->filterById([...$offered, ...OrderAddressQuery::create()->select(['CountryId'])->distinct()->find()->getData()], Criteria::NOT_IN)->orderById()->limit(2)->find();
        [$delivered, $invoiced] = [(int) $unused[0]->getId(), (int) $unused[1]->getId()];

        $delivery = OrderAddressQuery::create()->findPk($order->getDeliveryOrderAddressId());
        $invoice = $delivery->copy();
        $invoice->setCountryId($invoiced)->save();
        $delivery->setCountryId($delivered)->save();
        $order->setInvoiceOrderAddressId($invoice->getId())->save();

        $offered = $this->orders()->findReferencedDeliveryCountryIds();
        self::assertContains($delivered, $offered);
        self::assertNotContains($invoiced, $offered, 'An order was only invoiced there.');
    }

    /**
     * @param array<string, string> $query
     *
     * @return list<list<int>>
     */
    private function orderPages(array $query): array
    {
        return array_map(
            fn (int $page): array => $this->ids($this->orders()->findPaginated($this->orderFilters($query), $page, 2)['rows']),
            [1, 2, 3],
        );
    }

    /**
     * @param array<string, string> $query
     *
     * @return list<list<int>>
     */
    private function customerPages(array $query): array
    {
        return array_map(
            fn (int $page): array => $this->ids($this->customers()->findPaginated($this->customerFilters($query + ['q' => $this->customer->getLastname().'x']), $page, 2)['rows']),
            [1, 2, 3],
        );
    }

    /**
     * @param iterable<Order|Customer> $rows
     *
     * @return list<int>
     */
    private function ids(iterable $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row->getId();
        }

        return $ids;
    }

    private function date(string $table, int $id, string $date): void
    {
        $this->getPropelConnection()->prepare('UPDATE '.$table.' SET created_at = ? WHERE id = ?')->execute([$date.' 10:00:00', $id]);
    }

    /**
     * @param array<string, string> $query
     */
    private function orderFilters(array $query): OrderFilters
    {
        return OrderFilters::fromRequest(new Request($query + ['customer_id' => (string) $this->customer->getId()]));
    }

    /**
     * @param array<string, string> $query
     */
    private function customerFilters(array $query): CustomerFilters
    {
        return CustomerFilters::fromRequest(new Request($query));
    }

    private function orders(): OrderRepository
    {
        return new OrderRepository(new OrderAccess(new AdminSaleUnitScope()));
    }

    private function customers(): CustomerRepository
    {
        return new CustomerRepository($this->orders(), new OrderAccess(new AdminSaleUnitScope()), new PortfolioAccess(new PortfolioResolver()));
    }
}
