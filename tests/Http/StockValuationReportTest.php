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

use BackOfficeDefaultTwigBundle\Tests\Support\DrivesStockReportScreen;
use Symfony\Component\DomCrawler\Crawler;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\Currency;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\Supplier;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The valuation tab of "Reports > Stock": which combinations are listed, at which price, by which method.
 */
final class StockValuationReportTest extends WebIntegrationTestCase
{
    use DrivesStockReportScreen;

    private const VALUATION_URL = '/admin/reports/stock/valuation';

    private const PER_PAGE = 25;

    public function testOnlyTheCombinationsInStockAreListedWhateverTheEmptyOnesHold(): void
    {
        $this->product('VAL-IN', 70.0, 3);
        $this->product('VAL-ZERO', 70.0, 0);
        $this->product('VAL-NEGATIVE', 70.0, -2);
        $this->product('VAL-VIRTUAL', 70.0, 5)->setVirtual(1)->save($this->getPropelConnection());

        // Every page: the query leaves the empty and negative stocks out, so no page may show them.
        $refs = implode(' | ', array_column($this->listing(self::VALUATION_URL), 'text'));
        self::assertStringContainsString('VAL-IN', $refs);
        self::assertStringNotContainsString('VAL-ZERO', $refs);
        self::assertStringNotContainsString('VAL-NEGATIVE', $refs);
        self::assertStringNotContainsString('VAL-VIRTUAL', $refs);
    }

    public function testABundleIsNotListedNorCountedInTheTotal(): void
    {
        $before = $this->valuationTotal();
        $bundle = $this->product('VAL-BUNDLE', 10.0, 5);
        $bundle->setIsBundle(1)->save($this->getPropelConnection());
        // With a cost, so that the total at cost would move if the bundle were counted.
        if (method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            $this->pse($bundle)->setPurchasePrice('3')->save($this->getPropelConnection());
        }

        self::assertEqualsWithDelta($before, $this->valuationTotal(), 0.001, 'the stock of a bundle is the one of its components');
        self::assertStringNotContainsString('VAL-BUNDLE', implode(' | ', array_column($this->listing(self::VALUATION_URL), 'text')));
    }

    public function testAnEmptyOrNegativeStockAndAVirtualProductAddNothingToTheTotal(): void
    {
        $before = $this->valuationTotal();
        $virtual = $this->product('TOT-VIRTUAL', 70.0, 5);
        $virtual->setVirtual(1)->save($this->getPropelConnection());
        $products = [$this->product('TOT-IN', 70.0, 3), $this->product('TOT-NEGATIVE', 70.0, -2), $this->product('TOT-ZERO', 70.0, 0), $virtual];
        // A cost equal to the selling price: the total is the same with or without purchase prices in the core.
        if (method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            foreach ($products as $product) {
                $this->pse($product)->setPurchasePrice('70')->save($this->getPropelConnection());
            }
        }

        // Only 3 * 70: a negative stock does not take anything off the total.
        self::assertEqualsWithDelta($before + 210, $this->valuationTotal(), 0.01);
    }

    public function testWithoutTheRightOnThePurchasePricesTheStockIsValuedAtTheSellingPriceOnly(): void
    {
        $this->pse($this->product('PRICE-HIDDEN', 90.0, 4))->setPurchasePrice('60')->save($this->getPropelConnection());
        $this->signInWithoutTheRightOnThePurchasePrices();

        $row = $this->rowOfListing('PRICE-HIDDEN', self::VALUATION_URL);

        self::assertEqualsWithDelta(90.0, $row['unit'], 0.01, 'the purchase price is not used');
        self::assertEqualsWithDelta(360.0, $row['value'], 0.01);
        self::assertStringNotContainsString('Cost', $row['text']);
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="report-method-options"]'), 'no method to choose');
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="report-stock-mixed-note"]'));

        $this->client->request('GET', self::VALUATION_URL.'?method=cost');
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="report-method-options"]'), 'the URL does not open the cost either');
    }

    public function testWithoutTheRightOnThePurchasePricesNothingComesFromTheCostsAndTheRowsAreSortedOnTheSellingValue(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no cost to hide.');
        }

        $this->signInWithoutTheRightOnThePurchasePrices();
        $before = $this->valuationTotal();
        // At cost the order would be SMALL, BIG, then UNCOSTED: the reverse of the selling values.
        $this->pse($this->product('HIDDEN-BIG', 900.0, 5))->setPurchasePrice('1')->save($this->getPropelConnection());
        $this->product('HIDDEN-UNCOSTED', 850.0, 5);
        $this->pse($this->product('HIDDEN-SMALL', 800.0, 5))->setPurchasePrice('700')->save($this->getPropelConnection());

        // 4500 + 4250 + 4000: the total is at the selling price, the only one on the screen.
        self::assertEqualsWithDelta($before + 12750, $this->valuationTotal(), 0.01);

        foreach ([self::VALUATION_URL, self::VALUATION_URL.'?without_cost=1'] as $url) {
            $rows = $this->listing($url);
            $values = array_column($rows, 'value', 'ref');
            self::assertEqualsWithDelta(4500.0, $values['HIDDEN-BIG'], 0.01);
            self::assertEqualsWithDelta(4250.0, $values['HIDDEN-UNCOSTED'], 0.01);
            self::assertEqualsWithDelta(4000.0, $values['HIDDEN-SMALL'], 0.01);
            self::assertSame(
                ['HIDDEN-BIG', 'HIDDEN-UNCOSTED', 'HIDDEN-SMALL'],
                array_values(array_filter(array_column($rows, 'ref'), static fn (string $ref): bool => str_starts_with($ref, 'HIDDEN-'))),
            );
            self::assertStringNotContainsString('Cost', implode(' | ', array_column($rows, 'text')));

            $this->assertPageRenders($url);
            foreach (['report-method-options', 'report-stock-selling-value', 'report-stock-selling-total', 'report-stock-selling-total-footer', 'report-stock-without-cost', 'report-stock-without-cost-reset', 'report-stock-mixed-note'] as $testId) {
                self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="'.$testId.'"]'), $testId);
            }
        }
    }

    public function testTheTotalIsAlsoAtTheFootOfTheTable(): void
    {
        $this->product('TOTAL-FOOT', 10.0, 3);

        $this->client->request('GET', self::VALUATION_URL);
        $crawler = $this->client->getCrawler();

        $footer = $crawler->filter('[data-testid="report-stock-table"] tfoot [data-testid="report-stock-total-footer"]');
        self::assertCount(1, $footer);
        self::assertSame($crawler->filter('[data-testid="report-stock-total"]')->text(), $footer->text());
    }

    /** A total stays under its column on a phone: its line hides the columns the header hides. */
    public function testTheLinesOfTotalsHideTheColumnsOfTheHeader(): void
    {
        $this->product('TOTAL-PHONE', 10.0, 3);

        $this->client->request('GET', self::VALUATION_URL);
        $table = $this->client->getCrawler()->filter('[data-testid="report-stock-table"]');
        $hidden = $table->filter('thead .d-none.d-md-table-cell')->count();

        self::assertGreaterThan(0, $hidden);
        self::assertSame([$hidden, $hidden], $table->filter('tfoot tr')->each(static fn (Crawler $line): int => $line->filter('.d-none.d-md-table-cell')->count()));
    }

    public function testWithoutPurchasePriceTheMainSupplierGivesTheCost(): void
    {
        $pse = $this->pse($this->product('PRICE-SUPPLIED', 90.0, 2));
        $supplier = (new Supplier())->setName('Supplier of PRICE-SUPPLIED')->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $supplier->save($this->getPropelConnection());
        (new ProductSaleElementsSupplier())->setSupplierId($supplier->getId())->setProductSaleElementsId($pse->getId())->setPrice('35')->setIsMain(1)->save($this->getPropelConnection());

        $row = $this->rowOfListing('PRICE-SUPPLIED', self::VALUATION_URL);

        self::assertEqualsWithDelta(35.0, $row['unit'], 0.01);
        self::assertStringContainsString('Cost', $row['text']);
        self::assertEqualsWithDelta(70.0, $row['value'], 0.01);
    }

    public function testTheUnitPriceIsThePurchasePriceWhenEnteredElseTheSellingPriceAndTheRowSaysWhich(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: every row is at its selling price.');
        }

        $this->pse($this->product('PRICE-COST', 90.0, 4))->setPurchasePrice('60')->save($this->getPropelConnection());
        $this->product('PRICE-SELL', 90.0, 2);

        $costed = $this->rowOfListing('PRICE-COST', self::VALUATION_URL);
        self::assertEqualsWithDelta(60.0, $costed['unit'], 0.01);
        self::assertStringContainsString('Cost', $costed['text']);
        self::assertEqualsWithDelta(240.0, $costed['value'], 0.01);
        self::assertSame('-', $this->rowOfListing('PRICE-SELL', self::VALUATION_URL)['unitText'], 'no cost: no unit cost');
        $this->openPageListing('PRICE-SELL', self::VALUATION_URL);
        self::assertSame('-', $this->cellOf('PRICE-SELL', 'report-stock-value'), 'no cost: no value at cost');
        self::assertEqualsWithDelta(180.0, $this->sellingValueOf('PRICE-SELL'), 0.01);
    }

    public function testTheMethodAppliedIsShownAndTheSellingMethodIgnoresThePurchasePrice(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: both methods give the same figure.');
        }

        $this->pse($this->product('METHOD-ROW', 90.0, 4))->setPurchasePrice('60')->save($this->getPropelConnection());

        $this->assertPageRenders(self::VALUATION_URL);
        self::assertSame('cost', $this->methodOfTheActiveOption());
        self::assertSame('Cost', trim($this->client->getCrawler()->filter('[data-testid="report-method-cost"]')->text()));

        $this->assertPageRenders(self::VALUATION_URL.'?method=selling');
        self::assertSame('selling', $this->methodOfTheActiveOption());
        $row = $this->rowOfListing('METHOD-ROW', self::VALUATION_URL.'?method=selling');
        self::assertEqualsWithDelta(90.0, $row['unit'], 0.01);
        self::assertStringContainsString('Selling price excl. tax', $row['text']);
        self::assertStringNotContainsString('Cost', $row['text']);
    }

    public function testWithNoPurchasePriceNoRowHasACostAndEveryRowIsValuedAtItsSellingPriceExclTax(): void
    {
        $before = $this->countWithoutCost();
        $this->product('NOCOST-A', 90.0, 4);
        $this->product('NOCOST-B', 12.5, 2);

        self::assertSame($before + 2, $this->countWithoutCost(), 'the number is shown');

        foreach (['NOCOST-A' => 360.0, 'NOCOST-B' => 25.0] as $ref => $sellingValue) {
            $row = $this->rowOfListing($ref, self::VALUATION_URL);
            self::assertSame('-', $row['unitText'], $ref);
            self::assertStringNotContainsString('Cost', $row['text']);
            $this->openPageListing($ref, self::VALUATION_URL);
            self::assertSame('-', $this->cellOf($ref, 'report-stock-value'), $ref);
            self::assertEqualsWithDelta($sellingValue, $this->sellingValueOf($ref), 0.01);
        }

        $this->assertPageRenders(self::VALUATION_URL);
        self::assertStringContainsString('not an accounting value', $this->client->getCrawler()->filter('[data-testid="report-stock-warning"]')->text());
        self::assertStringContainsString('history of purchase prices is not kept', $this->client->getCrawler()->filter('[data-testid="report-stock-history-note"]')->text());
    }

    public function testWithPurchasePricesOnSomeCombinationsOnlyTheCostTotalAddsThoseAloneAndTheSellingTotalAddsAll(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no value at cost.');
        }

        $before = $this->valuationTotal();
        $sellingBefore = $this->sellingTotal() ?? 0.0;
        $withoutCostBefore = $this->countWithoutCost();
        $this->pse($this->product('MIXED-COST', 90.0, 4))->setPurchasePrice('60')->save($this->getPropelConnection());
        $this->product('MIXED-SELL', 90.0, 2);

        self::assertSame($withoutCostBefore + 1, $this->countWithoutCost());

        // At cost 4 * 60 only; at the selling price (4 + 2) * 90.
        self::assertEqualsWithDelta($before + 240, $this->valuationTotal(), 0.01);
        self::assertEqualsWithDelta($sellingBefore + 540, $this->sellingTotal(), 0.01);
        self::assertStringContainsString('not an accounting value', $this->client->getCrawler()->filter('[data-testid="report-stock-warning"]')->text('', true));
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="report-stock-mixed-note"]'), 'the two bases are no longer added together');
    }

    public function testTheTotalShownIsTheSumOfTheValuesOfTheRowsOfEveryPage(): void
    {
        $this->product('SUM-A', 70.0, 3);
        $this->product('SUM-B', 12.5, 2);

        $sum = array_sum(array_column($this->listing(self::VALUATION_URL), 'value'));

        self::assertEqualsWithDelta($sum, $this->valuationTotal(), 0.01);
    }

    public function testThePagesHoldTwentyFiveRowsAndTheTotalCoversEveryPageAndNotThePageShown(): void
    {
        $before = $this->valuationTotal();
        for ($index = 0; $index < self::PER_PAGE + 2; ++$index) {
            $product = $this->product('PAGE'.$index, 10.0, 1);
            // A cost equal to the selling price: the total is the same with or without purchase prices in the core.
            if (method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
                $this->pse($product)->setPurchasePrice('10')->save($this->getPropelConnection());
            }
        }
        $expected = $before + 10 * (self::PER_PAGE + 2);

        $this->assertPageRenders(self::VALUATION_URL);
        self::assertCount(self::PER_PAGE, $this->client->getCrawler()->filter('[data-testid="report-stock-row"]'));
        $firstPage = array_sum($this->client->getCrawler()->filter('[data-testid="report-stock-value"]')->each(fn ($cell): float => $this->amount($cell->text('', true))));
        $firstRefs = $this->client->getCrawler()->filter('[data-testid="report-stock-row"] code')->each(static fn ($code): string => $code->text('', true));

        // The total is the same on every page, and the rows of one page fall short of it.
        self::assertEqualsWithDelta($expected, $this->valuationTotal(), 0.01);
        self::assertLessThan($expected, $firstPage);
        self::assertEqualsWithDelta($expected, $this->valuationTotal(self::VALUATION_URL.'?page=2'), 0.01);

        // The second page (OFFSET 25) holds the rest: at least our two last rows, none of the first page.
        $secondRefs = $this->client->getCrawler()->filter('[data-testid="report-stock-row"] code')->each(static fn ($code): string => $code->text('', true));
        self::assertGreaterThanOrEqual(2, \count($secondRefs));
        self::assertLessThanOrEqual(self::PER_PAGE, \count($secondRefs));
        self::assertSame([], array_intersect($firstRefs, $secondRefs));
    }

    public function testAtCostTheCombinationWithoutCostHasNoValueAtCostAndNoSellingPriceEntersTheCostTotal(): void
    {
        $before = $this->valuationTotal();
        $this->stockWithAndWithoutCost();

        // 10 * 3 only: neither the 500 nor the 100 at the selling price is in the cost total.
        self::assertEqualsWithDelta($before + 30, $this->valuationTotal(), 0.001);

        $this->openPageListing('AB-COSTED', self::VALUATION_URL);
        self::assertEqualsWithDelta(30.0, $this->costValueOf('AB-COSTED'), 0.001);
        $this->openPageListing('AB-UNCOSTED', self::VALUATION_URL);
        self::assertNull($this->costValueOf('AB-UNCOSTED'), 'no cost: an empty value, not 0');
    }

    public function testAtCostEveryCombinationIsAlsoValuedAtItsSellingPriceAndTheSellingTotalAddsThemAll(): void
    {
        $this->assertPageRenders(self::VALUATION_URL);
        $before = $this->sellingTotal() ?? 0.0;
        $this->stockWithAndWithoutCost();

        $this->openPageListing('AB-UNCOSTED', self::VALUATION_URL);
        $uncosted = $this->sellingValueOf('AB-UNCOSTED');
        self::assertEqualsWithDelta(100.0, $uncosted, 0.001);
        $this->openPageListing('AB-COSTED', self::VALUATION_URL);
        $costed = $this->sellingValueOf('AB-COSTED');
        self::assertEqualsWithDelta(500.0, $costed, 0.001);
        self::assertEqualsWithDelta($before + $costed + $uncosted, $this->sellingTotal(), 0.001);
    }

    public function testTheSellingMethodKeepsItsRowsAndTotalWithoutAnythingAboutTheMissingCosts(): void
    {
        $url = self::VALUATION_URL.'?method=selling';
        $before = $this->valuationTotal($url);
        $this->stockWithAndWithoutCost();

        self::assertEqualsWithDelta($before + 600, $this->valuationTotal($url), 0.001);
        self::assertNull($this->withoutCost());
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="report-stock-without-cost-reset"]'));
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="report-stock-selling-total"]'));
        self::assertEqualsWithDelta(500.0, $this->rowOfListing('AB-COSTED', $url)['value'], 0.001);
        self::assertEqualsWithDelta(100.0, $this->rowOfListing('AB-UNCOSTED', $url)['value'], 0.001);
    }

    public function testTheDefaultMethodIsLabelledCostWithoutAnySellingPriceFallback(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no method to choose.');
        }

        $this->assertPageRenders(self::VALUATION_URL);

        self::assertSame('cost', $this->methodOfTheActiveOption());
        self::assertSame('Cost', trim($this->client->getCrawler()->filter('[data-testid="report-method-cost"]')->text()));
    }

    public function testAtCostTheLinesWithoutCostComeAfterTheLinesAtCostAcrossThePages(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no value at cost.');
        }

        $costed = [];
        for ($index = 0; $index < self::PER_PAGE + 1; ++$index) {
            $costed[] = $ref = 'ORDER-COSTED'.$index;
            $this->pse($this->product($ref, 50.0, 1))->setPurchasePrice('3')->save($this->getPropelConnection());
        }
        // A selling value far above every value at cost: a fallback on it would put these two first.
        $this->product('ORDER-UNCOSTED-A', 900.0, 5);
        $this->product('ORDER-UNCOSTED-B', 800.0, 5);

        $rows = $this->listing(self::VALUATION_URL);
        $positions = array_flip(array_column($rows, 'ref'));
        $lastCosted = max(array_map(static fn (string $ref): int => $positions[$ref], $costed));
        self::assertGreaterThan($lastCosted, $positions['ORDER-UNCOSTED-A']);
        self::assertGreaterThan($lastCosted, $positions['ORDER-UNCOSTED-B']);

        // The whole list, other rows of the test base included: descending values, then only empty ones.
        $values = array_column($rows, 'costValue');
        $atCost = array_values(array_filter($values, static fn (?float $value): bool => null !== $value));
        $descending = $atCost;
        rsort($descending);
        self::assertSame($descending, $atCost);
        self::assertSame($atCost, \array_slice($values, 0, \count($atCost)), 'no line at cost after a line without cost');
    }

    public function testTheDormantTabStillFallsBackOnTheSellingPriceAndKeepsItsLabel(): void
    {
        $this->stockWithAndWithoutCost();

        $this->openPageListing('AB-UNCOSTED', '/admin/reports/stock/dormant');

        self::assertEqualsWithDelta(100.0, $this->valueOf('AB-UNCOSTED'), 0.001);
        self::assertSame('cost', $this->methodOfTheActiveOption());
        self::assertSame('Cost, else selling price', trim($this->client->getCrawler()->filter('[data-testid="report-method-cost"]')->text()));
    }

    public function testACostOfZeroIsAKnownCostAndItsValueIsZero(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no value at cost.');
        }

        $before = $this->valuationTotal();
        $this->pse($this->product('COST-FREE', 90.0, 4))->setPurchasePrice('0')->save($this->getPropelConnection());

        self::assertEqualsWithDelta($before, $this->valuationTotal(), 0.001);
        $this->openPageListing('COST-FREE', self::VALUATION_URL);
        self::assertSame(0.0, $this->costValueOf('COST-FREE'), 'a cost of 0 is a value of 0, not an empty one');
    }

    public function testACombinationWithoutCostNorPriceHasBothValuesEmpty(): void
    {
        $this->assertPageRenders(self::VALUATION_URL);
        $costBefore = $this->valuationTotal();
        $sellingBefore = $this->sellingTotal() ?? 0.0;
        $withoutCostBefore = $this->countWithoutCost();
        $pse = $this->pse($this->product('NO-COST-NO-PRICE', 90.0, 4));
        ProductPriceQuery::create()->filterByProductSaleElementsId($pse->getId())->delete($this->getPropelConnection());

        self::assertSame($withoutCostBefore + 1, $this->countWithoutCost(), 'without cost nor price: still counted');

        $this->openPageListing('NO-COST-NO-PRICE', self::VALUATION_URL);
        self::assertNull($this->costValueOf('NO-COST-NO-PRICE'));
        self::assertNull($this->sellingValueOf('NO-COST-NO-PRICE'));
        self::assertEqualsWithDelta($costBefore, $this->valuationTotal(), 0.001);
        self::assertEqualsWithDelta($sellingBefore, $this->sellingTotal(), 0.001);
    }

    public function testWithNoCombinationHavingACostTheCostTotalIsZero(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no value at cost.');
        }

        $this->emptyTheStockOfTheTestBase();
        $this->product('ONLY-UNCOSTED', 20.0, 5);

        $this->assertPageRenders(self::VALUATION_URL);
        $total = $this->client->getCrawler()->filter('[data-testid="report-stock-total"]')->text();
        self::assertSame(0.0, $this->amountOrNull($total), 'a total of 0, neither empty nor the selling value');
        $this->openPageListing('ONLY-UNCOSTED', self::VALUATION_URL);
        self::assertNull($this->costValueOf('ONLY-UNCOSTED'));
    }

    public function testACostDoesNotBringBackAnEmptyStockAVirtualProductOrABundle(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no value at cost.');
        }

        $before = $this->valuationTotal();
        $this->pse($this->product('GUARD-ZERO', 90.0, 0))->setPurchasePrice('3')->save($this->getPropelConnection());
        $virtual = $this->product('GUARD-VIRTUAL', 90.0, 5);
        $virtual->setVirtual(1)->save($this->getPropelConnection());
        $this->pse($virtual)->setPurchasePrice('3')->save($this->getPropelConnection());
        $bundle = $this->product('GUARD-BUNDLE', 90.0, 5);
        $bundle->setIsBundle(1)->save($this->getPropelConnection());
        $this->pse($bundle)->setPurchasePrice('3')->save($this->getPropelConnection());

        self::assertEqualsWithDelta($before, $this->valuationTotal(), 0.001);
        self::assertStringNotContainsString('GUARD-', implode(' | ', array_column($this->listing(self::VALUATION_URL), 'ref')));
    }

    public function testTheNumberOfArticlesWithoutCostIsShownAboveTheTotalAndHiddenAtZero(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no value at cost.');
        }

        $this->emptyTheStockOfTheTestBase();
        $this->pse($this->product('COUNT-COSTED', 50.0, 10))->setPurchasePrice('3')->save($this->getPropelConnection());
        $this->assertPageRenders(self::VALUATION_URL);
        self::assertNull($this->withoutCost(), 'no article without cost: no number');

        $this->product('COUNT-UNCOSTED', 20.0, 5);
        $this->assertPageRenders(self::VALUATION_URL);

        self::assertSame('1 article without cost', $this->withoutCost());
        $inDocumentOrder = $this->client->getCrawler()->filter('[data-testid="report-stock-without-cost"], [data-testid="report-stock-total"]');
        self::assertSame('report-stock-without-cost', $inDocumentOrder->first()->attr('data-testid'), 'above the total');
    }

    public function testTheFilterListsTheArticlesWithoutCostOnlyAndKeepsTheTotalsAndTheNumber(): void
    {
        $this->emptyTheStockOfTheTestBase();
        $this->stockWithAndWithoutCost();
        $this->assertPageRenders(self::VALUATION_URL);
        $link = $this->client->getCrawler()->filter('[data-testid="report-stock-without-cost"]');
        self::assertCount(1, $link);
        $filteredUrl = (string) $link->attr('href');
        self::assertStringContainsString('without_cost=1', $filteredUrl);

        $this->assertPageRenders($filteredUrl);

        self::assertSame(['AB-UNCOSTED'], $this->refsOfThePage());
        self::assertSame('1 article without cost', $this->withoutCost());
        self::assertEqualsWithDelta(600.0, $this->sellingTotal(), 0.001);
        self::assertEqualsWithDelta(30.0, $this->valuationTotal($filteredUrl), 0.001);

        $reset = $this->client->getCrawler()->filter('[data-testid="report-stock-without-cost-reset"]');
        self::assertCount(1, $reset);
        $fullUrl = (string) $reset->attr('href');
        self::assertStringNotContainsString('without_cost', $fullUrl);

        $this->assertPageRenders($fullUrl);
        self::assertEqualsCanonicalizing(['AB-COSTED', 'AB-UNCOSTED'], $this->refsOfThePage());
    }

    public function testThePagesOfTheFilteredListKeepTheFilter(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no value at cost.');
        }

        $this->emptyTheStockOfTheTestBase();
        $this->pse($this->product('FILTER-COSTED', 50.0, 10))->setPurchasePrice('3')->save($this->getPropelConnection());
        for ($index = 0; $index < self::PER_PAGE + 1; ++$index) {
            $this->product('FILTER-UNCOSTED'.$index, 10.0, 1);
        }

        $this->assertPageRenders(self::VALUATION_URL.'?without_cost=1');
        $firstRefs = $this->refsOfThePage();
        self::assertCount(self::PER_PAGE, $firstRefs);
        $links = $this->client->getCrawler()->filter('[data-testid="report-pagination"] a[href]')->each(static fn ($link): string => (string) $link->attr('href'));
        $pageLinks = array_values(array_filter($links, static fn (string $href): bool => str_contains($href, 'page=')));
        self::assertNotEmpty($pageLinks);
        foreach ($pageLinks as $href) {
            self::assertStringContainsString('without_cost=1', $href);
        }
        $secondPage = array_values(array_filter($pageLinks, static fn (string $href): bool => 1 === preg_match('/[?&]page=2(&|$)/', $href)));
        self::assertNotEmpty($secondPage);

        $this->assertPageRenders($secondPage[0]);

        // Unfiltered, the second page would hold two rows.
        $secondRefs = $this->refsOfThePage();
        self::assertCount(1, $secondRefs);
        self::assertStringStartsWith('FILTER-UNCOSTED', $secondRefs[0]);
        self::assertNotContains($secondRefs[0], $firstRefs);
        self::assertCount(1, $this->client->getCrawler()->filter('[data-testid="report-stock-without-cost-reset"]'));
    }

    public function testWithoutTheRightOnThePurchasePricesTheAddressOfTheFilteredListIsIgnored(): void
    {
        $this->emptyTheStockOfTheTestBase();
        $this->stockWithAndWithoutCost();
        $this->signInWithoutTheRightOnThePurchasePrices();

        $this->assertPageRenders(self::VALUATION_URL.'?without_cost=1');

        self::assertEqualsCanonicalizing(['AB-COSTED', 'AB-UNCOSTED'], $this->refsOfThePage());
        self::assertNull($this->withoutCost());
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="report-stock-without-cost-reset"]'));
    }

    public function testWithNoArticleWithoutCostThereIsNoNumberAndTheFilteredAddressOpensAnEmptyListWithAWayBack(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no value at cost.');
        }

        $this->emptyTheStockOfTheTestBase();
        $this->pse($this->product('ALL-COSTED', 50.0, 10))->setPurchasePrice('3')->save($this->getPropelConnection());

        $this->assertPageRenders(self::VALUATION_URL);
        self::assertNull($this->withoutCost(), 'no number, so no link to the filter');
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="report-stock-without-cost-reset"]'));

        $this->assertPageRenders(self::VALUATION_URL.'?without_cost=1');
        self::assertSame([], $this->refsOfThePage());
        self::assertNull($this->withoutCost());
        $reset = $this->client->getCrawler()->filter('[data-testid="report-stock-without-cost-reset"]');
        self::assertCount(1, $reset);
        self::assertStringNotContainsString('without_cost', (string) $reset->attr('href'));
    }

    public function testACostOfZeroIsNotCountedNorListedAsWithoutCost(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no value at cost.');
        }

        $this->emptyTheStockOfTheTestBase();
        $this->pse($this->product('ZERO-COST', 90.0, 4))->setPurchasePrice('0')->save($this->getPropelConnection());
        $this->product('ZERO-UNCOSTED', 20.0, 5);

        $this->assertPageRenders(self::VALUATION_URL);
        self::assertSame('1 article without cost', $this->withoutCost());

        $this->assertPageRenders(self::VALUATION_URL.'?without_cost=1');
        self::assertSame(['ZERO-UNCOSTED'], $this->refsOfThePage());
    }

    public function testTheFilterIsIgnoredAtTheSellingPriceAndOnTheOtherTabs(): void
    {
        $this->emptyTheStockOfTheTestBase();
        $this->stockWithAndWithoutCost();

        foreach ([self::VALUATION_URL.'?method=selling', '/admin/reports/stock/dormant', '/admin/reports/stock/rotation'] as $url) {
            $this->assertPageRenders($url);
            $unfiltered = $this->refsOfThePage();

            $this->assertPageRenders($url.(str_contains($url, '?') ? '&' : '?').'without_cost=1');

            self::assertSame($unfiltered, $this->refsOfThePage(), $url);
            self::assertNull($this->withoutCost(), $url);
            self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="report-stock-without-cost-reset"]'), $url);
        }
    }

    /** Empties the stock of the rows of the test base (rolled back after the test): only ours is valued. */
    private function emptyTheStockOfTheTestBase(): void
    {
        ProductSaleElementsQuery::create()->update(['Quantity' => 0], $this->getPropelConnection());
    }

    /** The number of articles without cost the valuation shows, 0 when it shows none. */
    private function countWithoutCost(): int
    {
        $this->client->request('GET', self::VALUATION_URL);

        return (int) ($this->withoutCost() ?? '0');
    }

    /** @return list<string> */
    private function refsOfThePage(): array
    {
        // The first cell only: each row repeats its reference under the title for narrow screens.
        return $this->client->getCrawler()->filter('[data-testid="report-stock-row"] td:first-child code')->each(static fn ($code): string => $code->text('', true));
    }

    private function signInWithoutTheRightOnThePurchasePrices(): void
    {
        $catalogOnly = $this->factory->restrictedAdmin(['admin.product' => [AccessManager::VIEW]]);
        $catalogOnly->eraseCredentials();
        $this->injector?->setAdmin($catalogOnly);
    }

    /** 10 articles costing 3 and sold 50, 5 articles without cost sold 20. */
    private function stockWithAndWithoutCost(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: there is no value at cost.');
        }

        $this->pse($this->product('AB-COSTED', 50.0, 10))->setPurchasePrice('3')->save($this->getPropelConnection());
        $this->product('AB-UNCOSTED', 20.0, 5);
    }

    /** Leaves the crawler on the page of the list that holds the reference, for the readers of the current page. */
    private function openPageListing(string $ref, string $url): void
    {
        for ($page = 1; $page <= 400; ++$page) {
            $this->assertPageRenders($url.(str_contains($url, '?') ? '&' : '?').'page='.$page);
            if (str_contains($this->rowsText(), $ref)) {
                return;
            }
            if ($this->client->getCrawler()->filter('[data-testid="report-stock-row"]')->count() < self::PER_PAGE) {
                break;
            }
        }

        self::fail($ref.' is not listed.');
    }

    /**
     * Every row of every page of the list, the amounts read as numbers whatever the separators of the locale.
     *
     * @return list<array{ref: string, text: string, unit: float, unitText: string, value: float, costValue: ?float}>
     */
    private function listing(string $url): array
    {
        $rows = [];
        for ($page = 1; $page <= 400; ++$page) {
            $this->assertPageRenders($url.(str_contains($url, '?') ? '&' : '?').'page='.$page);
            $found = $this->client->getCrawler()->filter('[data-testid="report-stock-row"]')->each(fn ($row): array => [
                'ref' => $row->filter('td')->eq(0)->text('', true),
                'text' => $row->text('', true),
                'unit' => $this->amount($row->filter('td')->eq(3)->text('', true)),
                'unitText' => $row->filter('td')->eq(3)->text('', true),
                'value' => $this->amount($row->filter('[data-testid="report-stock-value"]')->text('', true)),
                'costValue' => $this->amountOrNull($row->filter('[data-testid="report-stock-value"]')->text(null, true)),
            ]);
            $rows = [...$rows, ...$found];
            if (\count($found) < self::PER_PAGE) {
                break;
            }
            if (400 === $page) {
                self::fail('The listing is still full on page 400: the walk would stop short of the rest.');
            }
        }

        return $rows;
    }

    /**
     * @return array{ref: string, text: string, unit: float, unitText: string, value: float, costValue: ?float}
     */
    private function rowOfListing(string $ref, string $url): array
    {
        foreach ($this->listing($url) as $row) {
            if ($ref === $row['ref']) {
                return $row;
            }
        }

        self::fail($ref.' is not listed.');
    }
}
