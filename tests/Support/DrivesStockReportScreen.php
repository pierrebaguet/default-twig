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

namespace BackOfficeDefaultTwigBundle\Tests\Support;

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * What the tests of the "Reports > Stock" screen share: an admin session, product fixtures and the readers of the table.
 * The using class defines VALUATION_URL.
 */
trait DrivesStockReportScreen
{
    private ?AdminSessionInjector $injector = null;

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
        $this->injector?->clear();

        parent::tearDown();
    }

    private function product(string $ref, float $price, int $quantity): Product
    {
        return $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            Currency::getDefaultCurrency(),
            ['ref' => $ref, 'title' => 'Title '.$ref, 'basePrice' => $price, 'baseQuantity' => $quantity],
        );
    }

    private function pse(Product $product): ProductSaleElements
    {
        return ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne($this->getPropelConnection());
    }

    private function methodOfTheActiveOption(): string
    {
        return str_replace('report-method-', '', (string) $this->client->getCrawler()->filter('[data-testid="report-method-options"] a[aria-current="true"]')->attr('data-testid'));
    }

    private function valuationTotal(string $url = self::VALUATION_URL): float
    {
        $this->client->request('GET', $url);
        $text = $this->client->getCrawler()->filter('[data-testid="report-stock-total"]')->text();

        // Whatever the separators of the locale, the amount has two decimals.
        return (float) preg_replace('/\D/', '', $text) / 100;
    }

    private function rowsText(): string
    {
        return implode(' | ', $this->client->getCrawler()->filter('[data-testid="report-stock-row"]')->each(static fn ($row): string => $row->text('', true)));
    }

    private function rowOf(string $ref): string
    {
        foreach ($this->client->getCrawler()->filter('[data-testid="report-stock-row"]') as $row) {
            if (str_contains($row->textContent, $ref)) {
                return preg_replace('/\s+/u', ' ', $row->textContent) ?? '';
            }
        }

        self::fail($ref.' is not listed.');
    }

    private function valueOf(string $ref): float
    {
        foreach ($this->client->getCrawler()->filter('[data-testid="report-stock-row"]') as $row) {
            if (str_contains($row->textContent, $ref)) {
                return $this->amount((new Crawler($row))->filter('[data-testid="report-stock-value"]')->text('', true));
            }
        }

        self::fail($ref.' is not listed.');
    }

    /** Reads the current page: null for a cell without an amount, unlike a real 0.00. */
    private function sellingTotal(): ?float
    {
        return $this->amountOrNull($this->client->getCrawler()->filter('[data-testid="report-stock-selling-total"]')->text(null, true));
    }

    /** The text of the number of articles without cost, null when the screen does not show it. */
    private function withoutCost(): ?string
    {
        $count = $this->client->getCrawler()->filter('[data-testid="report-stock-without-cost"]');

        return $count->count() > 0 ? $count->text('', true) : null;
    }

    private function costValueOf(string $ref): ?float
    {
        return $this->amountOrNull($this->cellOf($ref, 'report-stock-value'));
    }

    private function sellingValueOf(string $ref): ?float
    {
        return $this->amountOrNull($this->cellOf($ref, 'report-stock-selling-value'));
    }

    private function cellOf(string $ref, string $testId): string
    {
        foreach ($this->client->getCrawler()->filter('[data-testid="report-stock-row"]') as $row) {
            if (str_contains($row->textContent, $ref)) {
                // No default text: a missing cell must fail, not read as an empty one.
                return (new Crawler($row))->filter('[data-testid="'.$testId.'"]')->text(null, true);
            }
        }

        self::fail($ref.' is not listed.');
    }

    private function amountOrNull(string $text): ?float
    {
        return preg_match('/\d/', $text) === 1 ? $this->amount($text) : null;
    }

    // shortcut: two decimals and a positive amount only (every non-digit is dropped, the sign too), enough for these fixtures.
    private function amount(string $text): float
    {
        return (float) preg_replace('/\D/', '', $text) / 100;
    }
}
