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

use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;
use BackOfficeDefaultTwigBundle\DTO\Report\StockReport;
use BackOfficeDefaultTwigBundle\Service\Report\StockReportProvider;
use Thelia\Core\Serializer\SerializerManager;
use Thelia\Domain\DataTransfer\Export\Type\DormantStockExport;
use Thelia\Domain\DataTransfer\ExportHandler;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Export;
use Thelia\Model\LangQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\Supplier;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The stock screen and the stock exports of the core are written apart, in two SQL queries: the
 * file of a tab must give, combination by combination, the figures of the screen.
 */
final class StockReportExportMatchesScreenTest extends WebIntegrationTestCase
{
    private const PREFIX = 'XMATCH-';

    private FixtureFactory $factory;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!class_exists(\Thelia\Domain\DataTransfer\Export\Type\StockValuationExport::class)) {
            self::markTestSkipped('The core of this checkout predates the stock exports.');
        }

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->product('COSTED', 100.0, 4, '60.5');
        $this->product('PRICED', 33.33, 3);
        $this->product('DORMANT', 12.0, 7, '2.25');
        $this->product('EMPTY', 12.0, 0);
        $this->product('SOLD', 20.0, 8);
        $this->product('SOLDOUT', 20.0, 0);
        $this->product('FRESH', 20.0, 0);
        $this->product('SIXTYDAYS', 20.0, 5);
        $again = $this->product('AGAIN', 20.0, 0);
        $this->mainSupplierPrice($this->product('SUPPLIED', 50.0, 2), '7.000000');
        $this->sell(self::PREFIX.'SOLD', 3, '2001-02-10 10:00:00');
        $this->sell(self::PREFIX.'SOLDOUT', 2, '2001-02-11 10:00:00');
        $this->sell(self::PREFIX.'AGAIN', 2, '2001-02-12 10:00:00');
        // Generated again after its sale: the same reference under another id.
        $copy = $again->copy();
        $again->delete($this->getPropelConnection());
        $copy->save($this->getPropelConnection());
        $this->sell(self::PREFIX.'COSTED', 1, '2001-07-10 10:00:00');
        $this->sell(self::PREFIX.'FRESH', 1, (new \DateTimeImmutable('-5 days'))->format('Y-m-d H:i:s'));
        $this->sell(self::PREFIX.'SIXTYDAYS', 1, (new \DateTimeImmutable('-60 days'))->format('Y-m-d H:i:s'));
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function testTheValuationFileGivesTheFiguresOfTheScreenAtBothMethods(): void
    {
        // Lists, not maps: two combinations may share a reference.
        $file = $this->csvRows('StockValuationExport', null);
        [$costRows, $costReport] = $this->screenRows(StockReportProvider::TAB_VALUATION, StockReportProvider::METHOD_COST);
        [$sellingRows, $sellingReport] = $this->screenRows(StockReportProvider::TAB_VALUATION, StockReportProvider::METHOD_SELLING);
        $amount = static fn (mixed $value): ?float => null === $value || '' === $value ? null : (float) $value;
        $byRef = array_column($file, null, 0);

        self::assertCount(6, $this->mine($byRef), 'The empty stock is not valued.');
        self::assertSame(14.0, $amount($byRef[self::PREFIX.'SUPPLIED'][5]), 'Without purchase price, the main supplier gives the cost.');
        self::assertNull($amount($byRef[self::PREFIX.'PRICED'][5]), 'Without any cost, no value at cost.');

        // Same rows in the same order, an empty value on one side being empty on the other.
        self::assertSame(
            array_map(static fn (array $row): array => [$row[0], (int) $row[2], $amount($row[5]), $amount($row[6])], $file),
            array_map(static fn (array $row): array => [(string) $row['ref'], (int) $row['quantity'], $amount($row['value']), $amount($row['selling_value'])], $costRows),
        );
        // At the selling price the screen has its own order.
        self::assertEqualsCanonicalizing(
            array_map(static fn (array $row): array => [$row[0], $amount($row[6])], $file),
            array_map(static fn (array $row): array => [(string) $row['ref'], $amount($row['value'])], $sellingRows),
        );

        $costSum = array_sum(array_map('floatval', array_column($file, 5)));
        $sellingSum = array_sum(array_map('floatval', array_column($file, 6)));
        self::assertEqualsWithDelta($costSum, $costReport->totalValue, 0.001, 'Total at cost.');
        self::assertEqualsWithDelta($sellingSum, $costReport->totalSellingValue, 0.001, 'Total at the selling price, beside the cost.');
        self::assertEqualsWithDelta($sellingSum, $sellingReport->totalValue, 0.001, 'Total at the selling price method.');
        self::assertSame(\count(array_keys(array_column($file, 5), '', true)), $costReport->withoutCostCount, 'Combinations without cost.');
    }

    public function testTheDormantFileGivesTheFiguresOfTheScreen(): void
    {
        // Dormant is "no sale for N days": N replaces the period on both sides.
        $file = $this->csv('DormantStockExport', null, [DormantStockExport::FILTER_DAYS => 30]);
        $screen = $this->screen(StockReportProvider::TAB_DORMANT, StockReportProvider::METHOD_COST, 30);
        $sellingScreen = $this->screen(StockReportProvider::TAB_DORMANT, StockReportProvider::METHOD_SELLING, 30);

        self::assertArrayHasKey(self::PREFIX.'DORMANT', $this->mine($file));
        self::assertArrayNotHasKey(self::PREFIX.'FRESH', $this->mine($file));
        self::assertArrayHasKey(self::PREFIX.'SIXTYDAYS', $this->mine($file), 'Sold 60 days ago: dormant at 30 days, not at the default 180.');
        self::assertArrayHasKey(self::PREFIX.'SIXTYDAYS', $this->mine($screen));
        self::assertSame(array_keys($this->mine($file)), array_keys($this->mine($screen)), 'Same combinations on both sides.');
        foreach ($this->mine($file) as $ref => $row) {
            self::assertEqualsWithDelta((float) $screen[$ref]['value'], (float) $row[5], 0.01, $ref.' at the cost else the selling price');
            self::assertEqualsWithDelta((float) $sellingScreen[$ref]['value'], (float) $row[6], 0.01, $ref.' at the selling price');
            self::assertSame((int) $screen[$ref]['quantity'], (int) $row[2], $ref.' quantity');
        }
    }

    public function testTheRotationFileGivesTheFiguresOfTheScreen(): void
    {
        $file = $this->csv('StockRotationExport', $this->range());
        $screen = $this->screen(StockReportProvider::TAB_ROTATION, null);

        self::assertSame(array_keys($this->mine($file)), array_keys($this->mine($screen)), 'Same combinations on both sides.');
        self::assertEqualsWithDelta(0.0, (float) $this->mine($file)[self::PREFIX.'DORMANT'][4], 0.0001);
        self::assertSame(2, (int) $screen[self::PREFIX.'AGAIN']['sold'], 'The sales of a combination generated again stay with its reference.');
        foreach ($this->mine($file) as $ref => $row) {
            self::assertSame((int) $screen[$ref]['sold'], (int) $row[3], $ref.' quantity sold');
            self::assertEqualsWithDelta(round((float) $screen[$ref]['rotation'], 2), (float) $row[4], 0.0001, $ref.' rotation');
        }
    }

    private function range(): DateRange
    {
        return new DateRange(new \DateTimeImmutable('2001-01-01 00:00:00'), new \DateTimeImmutable('2001-03-31 23:59:59'), DateRange::PRESET_CUSTOM);
    }

    /**
     * Every row of the screen, all pages, by combination reference.
     *
     * @return array<string, array<string, mixed>>
     */
    private function screen(string $tab, ?string $method, int $dormantDays = StockReportProvider::DORMANT_DAYS_DEFAULT): array
    {
        return array_column($this->screenRows($tab, $method, $dormantDays)[0], null, 'ref');
    }

    /**
     * @return array{list<array<string, mixed>>, StockReport} every row of the screen, all pages, and the report of the last one
     */
    private function screenRows(string $tab, ?string $method, int $dormantDays = StockReportProvider::DORMANT_DAYS_DEFAULT): array
    {
        $provider = static::getContainer()->get(StockReportProvider::class);
        $rows = [];
        $page = 1;
        do {
            $report = $provider->compute($tab, $this->range(), $page, 'en_US', null, $method, $dormantDays);
            $rows = [...$rows, ...$report->rows];
        } while ($page++ < $report->pagination['last']);

        return [$rows, $report];
    }

    /**
     * @param array<string, array<int|string, mixed>> $rows
     *
     * @return array<string, array<int|string, mixed>> the rows of the test, which come first in a reference order
     */
    private function mine(array $rows): array
    {
        return array_filter($rows, static fn (string $ref): bool => str_starts_with($ref, self::PREFIX), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return array<string, list<string>> the rows of the CSV file by combination reference
     */
    private function csv(string $class, ?DateRange $range, ?array $filters = null): array
    {
        return array_column($this->csvRows($class, $range, $filters), null, 0);
    }

    /**
     * @return list<list<string>> the rows of the CSV file, in its order
     */
    private function csvRows(string $class, ?DateRange $range, ?array $filters = null): array
    {
        $export = (new Export())->setRef('stock-cross-test')->setHandleClass('Thelia\\Domain\\DataTransfer\\Export\\Type\\'.$class);
        $event = $this->getService(ExportHandler::class)->export(
            $export,
            $this->getService(SerializerManager::class)->get('thelia.csv'),
            null,
            LangQuery::create()->findOneByLocale('en_US'),
            false,
            false,
            $range ? ['start' => \DateTime::createFromImmutable($range->from), 'end' => \DateTime::createFromImmutable($range->to)] : null,
            null,
            null,
            $filters,
            // The screen is read by an administrator who may see the costs: the file is too.
            true,
        );
        $this->files[] = $event->getFilePath();

        $handle = fopen($event->getFilePath(), 'r');
        fgetcsv($handle, null, ',', '"', '');
        $rows = [];
        while (false !== ($row = fgetcsv($handle, null, ',', '"', ''))) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    private function product(string $name, float $price, int $quantity, ?string $purchase = null): ProductSaleElements
    {
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            Currency::getDefaultCurrency(),
            ['ref' => self::PREFIX.$name, 'title' => 'Item '.$name, 'basePrice' => $price, 'baseQuantity' => $quantity],
        );
        self::assertInstanceOf(Product::class, $product);
        $pse = $product->getDefaultSaleElements();
        $pse->setRef(self::PREFIX.$name)->setPurchasePrice($purchase)->save($this->getPropelConnection());

        return $pse;
    }

    private function mainSupplierPrice(ProductSaleElements $saleElements, string $price): void
    {
        $supplier = (new Supplier())->setName('Supplier of '.$saleElements->getRef())->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $supplier->save($this->getPropelConnection());
        (new ProductSaleElementsSupplier())
            ->setSupplierId($supplier->getId())
            ->setProductSaleElementsId($saleElements->getId())
            ->setPrice($price)
            ->setIsMain(1)
            ->save($this->getPropelConnection());
    }

    private function sell(string $combinationRef, int $quantity, string $at): void
    {
        $order = $this->factory->order($this->factory->customer($this->factory->customerTitle()), ['statusCode' => OrderStatus::CODE_PAID, 'postage' => '0.000000']);
        $order->setCreatedAt(new \DateTime($at));
        $order->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['productSaleElementsRef' => $combinationRef, 'productSaleElementsId' => ProductSaleElementsQuery::create()->findOneByRef($combinationRef)?->getId(), 'quantity' => $quantity]);
    }
}
