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
use BackOfficeDefaultTwigBundle\Service\Report\StockReportProvider;
use BackOfficeDefaultTwigBundle\Tests\Support\DrivesStockReportScreen;
use Symfony\Component\DomCrawler\Crawler;
use Thelia\Model\OrderStatus;
use Thelia\Model\Product;
use Thelia\Test\Trait\RecordsSqlQueries;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The rotation tab of "Reports > Stock": sold over the average stock, slowest first.
 */
final class StockRotationReportTest extends WebIntegrationTestCase
{
    use RecordsSqlQueries;

    use DrivesStockReportScreen;

    private const VALUATION_URL = '/admin/reports/stock/valuation';

    // Literal on purpose: the page size is the contract (FR-016), not the constant the code under test defines.
    private const PER_PAGE = 25;

    private const ROTATION_URL = '/admin/reports/stock/rotation';

    // Highest rotation first: the references without any sale (rotation 0) cannot push the fixtures off the first page.
    private const ROTATION_URL_HIGHEST_FIRST = self::ROTATION_URL.'?dir=desc';

    public function testTwentySoldOnAnAverageStockOfTenTurnOverTwice(): void
    {
        // The average stock is the stock now plus half of the sales: 0 + 20 / 2 = 10.
        $this->sell($this->product('ROT2-AVG10', 10.0, 0), 20);

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST);

        self::assertSame('2.00', $this->rotationOf('ROT2-AVG10'));
    }

    public function testThirtySoldOnAnAverageStockOfTenTurnOverThreeTimes(): void
    {
        // AC-004 literal example: FR-008 gives an average of 10 for 30 sold only with a stock of -5
        $this->sell($this->product('ROT3-AVG10', 10.0, -5), 30);

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST);

        self::assertSame('3.00', $this->rotationOf('ROT3-AVG10'));
    }

    public function testThirtySoldWithFiveLeftTurnOverOneAndAHalfTimesAndNotSixTimes(): void
    {
        $this->sell($this->product('ROT15-STOCK5', 10.0, 5), 30);

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST);

        // 30 / (5 + 30 / 2) = 1.5, where the stock now alone would give 6.
        self::assertSame('1.50', $this->rotationOf('ROT15-STOCK5'));
    }

    public function testTheListIsSortedByRotation(): void
    {
        // Rotation = sold / (stock + sold / 2): HIGH 200 / 140 = 1.43, MID 1 / 1.5 = 0.67, LOW 1 / 10.5 = 0.095.
        // Neither the stock (40, 1, 10), the sales (200, 1, 1) nor the reference gives HIGH, MID, LOW in either direction.
        $this->sell($this->product('ORD-HIGH', 10.0, 40), 200);
        $this->sell($this->product('ORD-MID', 10.0, 1), 1);
        $this->sell($this->product('ORD-LOW', 10.0, 10), 1);

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST);

        $refs = $this->client->getCrawler()->filter('[data-testid="report-stock-row"] td:first-child code')->each(static fn ($code): string => $code->text('', true));
        $positions = array_flip($refs);
        foreach (['ORD-HIGH', 'ORD-MID', 'ORD-LOW'] as $ref) {
            self::assertArrayHasKey($ref, $positions);
        }
        self::assertLessThan($positions['ORD-MID'], $positions['ORD-HIGH']);
        self::assertLessThan($positions['ORD-LOW'], $positions['ORD-MID']);
    }

    public function testAVirtualProductIsNotListedWhateverItSold(): void
    {
        $virtual = $this->product('VIRT-ROT', 10.0, 5);
        $virtual->setVirtual(1)->save($this->getPropelConnection());
        $this->sell($virtual, 10);
        $this->sell($this->product('REAL-ROT', 10.0, 5), 10);

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST);

        self::assertStringContainsString('REAL-ROT', $this->rowsText());
        self::assertStringNotContainsString('VIRT-ROT', $this->rowsText());
    }

    public function testASaleInAStatusEquivalentToPaidIsASaleForTheRotation(): void
    {
        // partially_shipped is equivalent to paid out of the box: 20 / (10 + 20 / 2) = 1.
        $this->factory->orderStatus(['code' => 'rot_custom', 'equivalentCode' => OrderStatus::CODE_PAID]);
        $this->sell($this->product('ROT-PARTIAL', 10.0, 10), 20, 2, 'partially_shipped');
        $this->sell($this->product('ROT-CUSTOM', 10.0, 10), 20, 2, 'rot_custom');
        $this->sell($this->product('ROT-UNPAID', 10.0, 10), 20, 2, OrderStatus::CODE_NOT_PAID);

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST);

        self::assertSame('1.00', $this->rotationOf('ROT-PARTIAL'));
        self::assertSame('1.00', $this->rotationOf('ROT-CUSTOM'));
        self::assertSame('0.00', $this->rotationOf('ROT-UNPAID'));
    }

    public function testTwoCombinationsSharingAReferenceDoNotShareTheirSales(): void
    {
        $sold = $this->product('ROT-TWIN', 10.0, 10);
        $this->sell($sold, 20);
        $twin = $this->product('ROT-TWIN-OTHER', 10.0, 10);
        $this->pse($twin)->setRef('ROT-TWIN')->save($this->getPropelConnection());

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST);

        $rotations = [];
        foreach ($this->client->getCrawler()->filter('[data-testid="report-stock-row"]') as $row) {
            $cells = new Crawler($row);
            if ('ROT-TWIN' === $cells->filter('td:first-child code')->text('', true)) {
                $rotations[] = $cells->filter('td')->last()->text('', true);
            }
        }
        sort($rotations);

        self::assertSame(['0.00', '1.00'], $rotations, 'one sale, counted for the combination it names');
    }

    public function testABundleIsNotListed(): void
    {
        $bundle = $this->product('ROT-BUNDLE', 10.0, 10);
        $bundle->setIsBundle(1)->save($this->getPropelConnection());
        $this->sell($bundle, 5);
        $this->sell($this->product('ROT-PLAIN', 10.0, 10), 5);

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST);

        self::assertStringContainsString('ROT-PLAIN', $this->rowsText());
        self::assertStringNotContainsString('ROT-BUNDLE', $this->rowsText(), 'the stock of a bundle is the one of its components');
    }

    public function testAReferenceWithoutSaleTurnsOverZeroTimesAndIsDormant(): void
    {
        // AC-005: no order line at all, so the period has no sale for it. The stock puts it first of the
        // dormant stock (quantity DESC) and the ascending sort first of the rotation (0 before the others).
        $this->product('NOSALE-ROT', 10.0, 999999);

        $this->assertPageRenders(self::ROTATION_URL.'?dir=asc');
        self::assertStringContainsString('0.00', $this->rowOf('NOSALE-ROT'));

        $this->assertPageRenders('/admin/reports/stock/dormant');
        self::assertStringContainsString('NOSALE-ROT', $this->rowsText());
    }

    public function testAnAverageStockOfZeroIsNotComputableWithoutError(): void
    {
        // Stock -5 and 10 sold: the average stock is -5 + 10 / 2 = 0, the division by zero gives no rotation.
        $this->sell($this->product('ZERO-AVG', 10.0, -5), 10);

        $this->assertPageRenders(self::ROTATION_URL);

        self::assertSame('-', $this->rotationOf('ZERO-AVG'));
    }

    public function testTheScreenSaysTheAverageStockIsAnEstimate(): void
    {
        // AC-014
        $this->assertPageRenders(self::ROTATION_URL);

        self::assertStringContainsString('Estimate: the average stock is the stock now plus half', $this->client->getCrawler()->filter('[data-testid="report-stock-note"]')->text('', true));
    }

    public function testASaleOfTwoDaysAgoIsCountedByTheDefaultPeriod(): void
    {
        // FR-009: 30 days by default. 20 sold on an average stock of 10 + 10 = 20 turn over once.
        $this->sell($this->product('PER-DEFAULT', 10.0, 10), 20);

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST);

        self::assertSame('1.00', $this->rotationOf('PER-DEFAULT'));
    }

    public function testASaleOfFortyDaysAgoIsOutOfTheDefaultPeriodButInACustomOneCoveringIt(): void
    {
        $this->sell($this->product('PER-OLD', 10.0, 10), 20, 40);

        $this->assertPageRenders(self::ROTATION_URL.'?dir=asc');
        self::assertSame('0.00', $this->rotationOf('PER-OLD'));

        $this->assertPageRenders(self::ROTATION_URL.'?dir=desc&'.$this->customPeriod(45, 35));
        self::assertSame('1.00', $this->rotationOf('PER-OLD'));
    }

    public function testACustomPeriodEndingBeforeTheSaleExcludesIt(): void
    {
        $this->sell($this->product('PER-AFTER', 10.0, 10), 20);

        $this->assertPageRenders(self::ROTATION_URL.'?dir=asc&'.$this->customPeriod(45, 10));

        self::assertSame('0.00', $this->rotationOf('PER-AFTER'));
    }

    public function testTheLowerBoundOfACustomPeriodExcludesTheSalesBeforeIt(): void
    {
        $this->sell($this->product('PER-BEFORE-FROM', 10.0, 10), 20, 40);

        $this->assertPageRenders(self::ROTATION_URL.'?dir=asc&'.$this->customPeriod(30, 0));

        self::assertSame('0.00', $this->rotationOf('PER-BEFORE-FROM'));
    }

    public function testTheDefaultPeriodIsThirtyDaysExactly(): void
    {
        $this->sell($this->product('PER-D29', 10.0, 10), 20, 29);
        $this->sell($this->product('PER-D30', 10.0, 10), 20, 30);

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST);
        self::assertSame('1.00', $this->rotationOf('PER-D29'));

        $this->assertPageRenders(self::ROTATION_URL.'?dir=asc');
        self::assertSame('0.00', $this->rotationOf('PER-D30'));
    }

    public function testTheSevenDaysPresetExcludesASaleOfTenDaysAgo(): void
    {
        $this->sell($this->product('PER-P7', 10.0, 10), 20, 10);

        $this->assertPageRenders(self::ROTATION_URL.'?dir=asc&period=7days');

        self::assertSame('0.00', $this->rotationOf('PER-P7'));
    }

    public function testTheLastDayOfACustomPeriodIsIncludedUntilItsLastSecond(): void
    {
        // The sale is made at the current time of day, ten days ago: only a `to` ending at 23:59:59 reaches it.
        $this->sell($this->product('PER-TO-DAY', 10.0, 10), 20, 10);

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST.'&'.$this->customPeriod(15, 10));

        self::assertSame('1.00', $this->rotationOf('PER-TO-DAY'));
    }

    public function testTheFirstDayOfACustomPeriodIsIncluded(): void
    {
        $this->sell($this->product('PER-FROM-DAY', 10.0, 10), 20, 10);

        $this->assertPageRenders(self::ROTATION_URL_HIGHEST_FIRST.'&'.$this->customPeriod(10, 0));

        self::assertSame('1.00', $this->rotationOf('PER-FROM-DAY'));
    }

    public function testThePagesHoldTwentyFiveRowsAndTheOffsetSkipsExactlyThePreviousPages(): void
    {
        // FR-016: LIMIT 25 OFFSET (page - 1) * 25. Without any sale every reference turns over 0 times.
        $fixtures = [];
        for ($index = 0; $index < self::PER_PAGE + 2; ++$index) {
            $fixtures[] = $this->product('ROT-PG-'.$index, 10.0, 1)->getRef();
        }

        $first = $this->refsOfPage(self::ROTATION_URL_HIGHEST_FIRST, 1);
        $second = $this->refsOfPage(self::ROTATION_URL_HIGHEST_FIRST, 2);

        self::assertCount(self::PER_PAGE, $first);
        self::assertNotSame([], $second);
        self::assertLessThanOrEqual(self::PER_PAGE, \count($second));
        self::assertSame([], array_intersect($first, $second));

        // No row is skipped between two pages: every fixture is on one of the pages.
        $listed = [];
        for ($page = 1; $page <= 400; ++$page) {
            $refs = $this->refsOfPage(self::ROTATION_URL_HIGHEST_FIRST, $page);
            $listed = [...$listed, ...$refs];
            if (\count($refs) < self::PER_PAGE) {
                break;
            }
        }
        self::assertSame([], array_diff($fixtures, $listed));
        self::assertSame(array_values(array_unique($listed)), $listed);
    }

    public function testTheRotationOfTheStockIsComputedOnceAPage(): void
    {
        $this->product('ROT-ONCE', 10.0, 1);

        $computed = array_filter(
            $this->recordSqlQueries(function (): void { $this->assertPageRenders(self::ROTATION_URL); }),
            static fn (string $statement): bool => str_contains($statement, 'AS rotation'),
        );

        self::assertCount(1, $computed);
    }

    public function testAPagePastTheLastOneStillGivesTheNumberOfCombinations(): void
    {
        $this->product('ROT-PAST', 10.0, 1);
        $provider = static::getContainer()->get(StockReportProvider::class);
        $range = new DateRange(new \DateTimeImmutable('-30 days'), new \DateTimeImmutable(), DateRange::PRESET_CUSTOM);
        $total = static fn (int $page): int => $provider->compute(StockReportProvider::TAB_ROTATION, $range, $page, 'en_US')->pagination['total'];

        self::assertGreaterThan(0, $total(1));
        self::assertSame($total(1), $total(9999));
    }

    public function testEveryPagedStockListBreaksItsTiesOnTheCombination(): void
    {
        $this->product('ROT-TIE', 10.0, 1);

        foreach ([self::ROTATION_URL => 't.id', '/admin/reports/stock/dormant' => 'pse.id', self::VALUATION_URL => 'pse.id'] as $url => $key) {
            $sorted = array_filter(
                $this->recordSqlQueries(function () use ($url): void { $this->assertPageRenders($url); }),
                static fn (string $statement): bool => str_contains($statement, 'ORDER BY') && str_contains($statement, 'product_sale_elements pse') && str_contains($statement, 'LIMIT'),
            );

            self::assertNotSame([], $sorted, $url);
            foreach ($sorted as $statement) {
                self::assertStringContainsString($key.' LIMIT', $statement, 'Two combinations alike keep the same place from one page to the next.');
            }
        }
    }

    /**
     * @return list<string>
     */
    private function refsOfPage(string $url, int $page): array
    {
        $this->assertPageRenders($url.(str_contains($url, '?') ? '&' : '?').'page='.$page);

        return $this->client->getCrawler()->filter('[data-testid="report-stock-row"] td:first-child code')->each(static fn ($code): string => $code->text('', true));
    }

    private function customPeriod(int $fromDaysAgo, int $toDaysAgo): string
    {
        return \sprintf('period=custom&from=%s&to=%s', date('Y-m-d', strtotime("-{$fromDaysAgo} days")), date('Y-m-d', strtotime("-{$toDaysAgo} days")));
    }

    private function sell(Product $product, int $quantity, int $daysAgo = 2, string $statusCode = OrderStatus::CODE_PAID): void
    {
        $order = $this->factory->order($this->factory->customer($this->factory->customerTitle()), ['statusCode' => $statusCode]);
        // A whole second: MySQL rounds the microseconds Propel sends, so an order of "now" could land one second
        // after the end of the window the screen reads, which is cut to the second.
        $soldAt = new \DateTimeImmutable("-{$daysAgo} days");
        $order->setCreatedAt($soldAt->setTime((int) $soldAt->format('H'), (int) $soldAt->format('i'), (int) $soldAt->format('s')))->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['quantity' => $quantity, 'productSaleElementsRef' => $this->pse($product)->getRef(), 'productSaleElementsId' => $this->pse($product)->getId()]);
    }

    private function rotationOf(string $ref): string
    {
        foreach ($this->client->getCrawler()->filter('[data-testid="report-stock-row"]') as $row) {
            if (str_contains($row->textContent, $ref)) {
                return (new Crawler($row))->filter('td')->last()->text('', true);
            }
        }

        self::fail($ref.' is not listed.');
    }
}
