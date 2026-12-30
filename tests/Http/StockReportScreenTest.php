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
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Admin;
use Thelia\Model\ExportQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The "Reports > Stock" screen: what the stock is worth, how fast it sells, what does not sell.
 */
final class StockReportScreenTest extends WebIntegrationTestCase
{
    use DrivesStockReportScreen;

    private const VALUATION_URL = '/admin/reports/stock/valuation';

    private const ROTATION_URL = '/admin/reports/stock/rotation';

    private const DORMANT_URL = '/admin/reports/stock/dormant';

    public function testTheSellingPriceMethodValuesEveryCombinationAtItsSellingPriceWhateverItsPurchasePrice(): void
    {
        if (!method_exists(ProductSaleElements::class, 'setPurchasePrice')) {
            self::markTestSkipped('The core has no purchase price: both methods give the same figure.');
        }

        $costBefore = $this->valuationTotal();
        $sellingBefore = $this->valuationTotal(self::VALUATION_URL.'?method=selling');

        $this->pse($this->product('METHODCOSTED', 1000.0, 4))->setPurchasePrice('600')->save($this->getPropelConnection());
        $this->pse($this->product('METHODB', 10.0, 1))->setPurchasePrice('3')->save($this->getPropelConnection());

        $cost = $this->valuationTotal();
        $selling = $this->valuationTotal(self::VALUATION_URL.'?method=selling');

        // Deltas: the rest of the stock may hold rows without a cost, which only the selling total counts.
        self::assertEqualsWithDelta(4 * 600 + 3, $cost - $costBefore, 0.01);
        self::assertEqualsWithDelta(4 * 1000 + 10, $selling - $sellingBefore, 0.01);
        self::assertStringContainsString('whatever its cost', $this->client->getCrawler()->filter('[data-testid="report-stock-warning"]')->text());
        self::assertSame('selling', $this->methodOfTheActiveOption());
        self::assertStringNotContainsString('Cost', $this->client->getCrawler()->filter('[data-testid="report-stock-table"]')->text());
    }

    public function testTheMethodSurvivesThePaginationTheTabsAndTheCustomPeriod(): void
    {
        $this->assertPageRenders(self::VALUATION_URL.'?method=selling');
        self::assertStringContainsString('method=selling', (string) $this->client->getCrawler()->filter('[data-testid="report-tab-dormant"]')->attr('href'));

        $this->assertPageRenders(self::DORMANT_URL.'?method=selling');
        self::assertSame('selling', $this->methodOfTheActiveOption());
        self::assertStringContainsString('method=selling', (string) $this->client->getCrawler()->filter('[data-testid="report-tab-valuation"]')->attr('href'));
        self::assertSame('selling', $this->client->getCrawler()->filter('[data-testid="report-dormant-days-form"] input[name="method"]')->attr('value'));

        $this->assertPageRenders(self::ROTATION_URL.'?method=selling');
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="report-method-options"]'), 'The rotation values nothing: no method to choose.');
    }

    public function testEachTabOffersTheExportOfItsReport(): void
    {
        if (null === ExportQuery::create()->findOneByRef('thelia.export.stock_valuation')) {
            self::markTestSkipped('The core has no stock export.');
        }

        foreach ([self::VALUATION_URL, self::ROTATION_URL, self::DORMANT_URL] as $url) {
            $this->assertPageRenders($url);

            self::assertCount(1, $this->client->getCrawler()->filter('[data-testid="report-export-button"]'), $url);
        }
    }

    public function testAnUnknownMethodFallsBackToTheDefaultOne(): void
    {
        $this->assertPageRenders(self::VALUATION_URL.'?method=whatever');

        self::assertSame('cost', $this->methodOfTheActiveOption());
    }

    public function testTheRotationCountsThePaidSalesOfThePeriodOnly(): void
    {
        $product = $this->product('ROTATING', 50.0, 8);
        $ref = $this->pse($product)->getRef();
        $this->order(OrderStatus::CODE_PAID, $ref, 4, '-2 days');
        $this->order(OrderStatus::CODE_NOT_PAID, $ref, 100, '-2 days');
        $this->order(OrderStatus::CODE_PAID, $ref, 100, '-200 days');

        $this->assertPageRenders(self::ROTATION_URL);

        $row = $this->rowOf('ROTATING');
        // 4 sold on an average stock of 8 + 4 / 2 = 10.
        self::assertStringContainsString('0.40', $row);
        self::assertStringContainsString('Estimate', $this->client->getCrawler()->filter('[data-testid="report-stock-note"]')->text());
    }

    public function testTheRotationOpensOnTheSlowestReferencesAndTheSortReverses(): void
    {
        $slow = $this->product('ROT-SLOW', 10.0, 40);
        $fast = $this->product('ROT-FAST', 10.0, 1);
        $this->order(OrderStatus::CODE_PAID, $this->pse($slow)->getRef(), 1, '-2 days');
        $this->order(OrderStatus::CODE_PAID, $this->pse($fast)->getRef(), 9, '-2 days');

        $this->assertPageRenders(self::ROTATION_URL);
        self::assertLessThan(strpos($this->rowsText(), 'ROT-FAST'), strpos($this->rowsText(), 'ROT-SLOW'));

        $this->assertPageRenders(self::ROTATION_URL.'?dir=desc');
        self::assertLessThan(strpos($this->rowsText(), 'ROT-SLOW'), strpos($this->rowsText(), 'ROT-FAST'));
        self::assertStringContainsString('dir=asc', (string) $this->client->getCrawler()->filter('[data-testid="sort-rotation"]')->attr('href'));
    }

    public function testTheRotationListsTheReferencesWithoutSaleAtZeroAndLeavesOutThoseWithNoStockEither(): void
    {
        $this->product('ROT-NEVER', 10.0, 7);
        $this->product('ROT-NEVER-EMPTY', 10.0, 0);
        $unpaid = $this->product('ROT-UNPAID', 10.0, 5);
        $this->order(OrderStatus::CODE_NOT_PAID, $this->pse($unpaid)->getRef(), 3, '-2 days');
        $sold = $this->product('ROT-SOLD', 10.0, 7);
        $this->order(OrderStatus::CODE_PAID, $this->pse($sold)->getRef(), 1, '-2 days');

        $this->assertPageRenders(self::ROTATION_URL);

        // No sale in the period: a rotation of zero, listed before the references that sold.
        self::assertStringContainsString('0.00', $this->rowOf('ROT-NEVER'));
        self::assertStringContainsString('0.00', $this->rowOf('ROT-UNPAID'));
        self::assertLessThan(strpos($this->rowsText(), 'ROT-SOLD'), strpos($this->rowsText(), 'ROT-NEVER'));
        // Nothing in stock and nothing sold: no stock turns over, the dormant tab is where it shows.
        self::assertStringNotContainsString('ROT-NEVER-EMPTY', $this->rowsText());
    }

    public function testTheDormantStockListsTheCombinationsWithoutSaleEvenWithAnEmptyStock(): void
    {
        $this->product('SLEEPING', 10.0, 7);
        $this->product('SLEEPING-EMPTY', 10.0, 0);
        $sold = $this->product('SELLING', 10.0, 7);
        $this->order(OrderStatus::CODE_PAID, $this->pse($sold)->getRef(), 1, '-2 days');

        $this->assertPageRenders(self::DORMANT_URL);

        $rows = $this->rowsText();
        self::assertStringContainsString('SLEEPING-EMPTY', $rows);
        self::assertStringContainsString('SLEEPING', $rows);
        self::assertStringNotContainsString('SELLING', $rows);
        // Each one carries its value, at the selling price here: 7 units at 10, then nothing in stock.
        self::assertEqualsWithDelta(70.0, $this->valueOf('SLEEPING'), 0.01);
        self::assertEqualsWithDelta(0.0, $this->valueOf('SLEEPING-EMPTY'), 0.01);
    }

    public function testTheScreenFollowsTheProductPermission(): void
    {
        $this->injector?->setAdmin($this->restricted([AdminResources::ORDER => [AccessManager::VIEW]]));
        foreach ([self::VALUATION_URL, self::ROTATION_URL, self::DORMANT_URL] as $url) {
            $this->client->request('GET', $url);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $url);
        }

        $this->injector?->setAdmin($this->restricted([AdminResources::PRODUCT => [AccessManager::VIEW]]));
        $this->assertPageRenders(self::VALUATION_URL);
    }

    private function restricted(array $grants): Admin
    {
        $admin = $this->factory->restrictedAdmin($grants);
        $admin->eraseCredentials();

        return $admin;
    }

    private function order(string $statusCode, string $pseRef, int $quantity, string $when): void
    {
        $order = $this->factory->order($this->factory->customer($this->factory->customerTitle()), ['statusCode' => $statusCode]);
        $order->setCreatedAt(new \DateTimeImmutable($when))->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['quantity' => $quantity, 'productSaleElementsRef' => $pseRef, 'productSaleElementsId' => ProductSaleElementsQuery::create()->findOneByRef($pseRef)?->getId()]);
    }
}
