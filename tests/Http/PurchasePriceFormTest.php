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

use BackOfficeDefaultTwigBundle\Tests\Support\CombinationGridFields;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The purchase price of a combination through the grid of the combinations tab:
 * typed then shown again, cleared back to "not entered" (NULL), and a zero kept
 * as a cost of zero, which is not the same as empty.
 */
final class PurchasePriceFormTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop.');
        }

        if (!method_exists(ProductSaleElements::class, 'getPurchasePrice')) {
            self::markTestSkipped('The core of this checkout predates the purchase price of a combination.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->injector->clear();
        }

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testATypedPriceIsShownAgainAfterReload(): void
    {
        [$product, $pse] = $this->productWithACombination();

        $this->save($product, $pse, '4.00');

        self::assertSame(4.0, (float) $this->stored($pse));
        self::assertSame('4', $this->shown($product, $pse), 'The grid shows the saved cost without trailing zeros.');
    }

    public function testAClearedPriceIsEmptyInTheFieldAndNullInTheDatabase(): void
    {
        [$product, $pse] = $this->productWithACombination();
        $this->save($product, $pse, '4.00');

        $this->save($product, $pse, '');

        self::assertNull($this->stored($pse));
        self::assertSame('', $this->shown($product, $pse));
    }

    public function testAZeroIsSavedAsZeroAndNotAsEmpty(): void
    {
        [$product, $pse] = $this->productWithACombination();

        $this->save($product, $pse, '0');

        self::assertNotNull($this->stored($pse), 'A cost of zero is not an absence.');
        self::assertSame(0.0, (float) $this->stored($pse));
        self::assertSame('0', $this->shown($product, $pse));
    }

    public function testWithoutTheRightOnThePurchasePricesTheFieldIsNotShownAndAPostedPriceIsNotWritten(): void
    {
        [$product, $pse] = $this->productWithACombination();
        $this->save($product, $pse, '4.00');
        $catalogOnly = $this->factory->restrictedAdmin(['admin.product' => [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE]]);

        $this->save($product, $pse, '9.00', $catalogOnly);

        self::assertSame(4.0, (float) $this->stored($pse), 'the purchase price is written only with the right on the purchase prices');
        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$product->getId());
        self::assertCount(0, $crawler->filter('[data-testid="combinations-purchase-price-'.$pse->getId().'"]'));
        self::assertCount(0, $crawler->filter('[data-testid="combinations-purchase-price-help-'.$pse->getId().'"]'));
    }

    public function testWithTheViewRightOnlyTheFieldIsShownReadOnly(): void
    {
        [$product, $pse] = $this->productWithACombination();
        $this->save($product, $pse, '4.00');
        $reader = $this->factory->restrictedAdmin([
            'admin.product' => [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE],
            'admin.purchase-price' => [AccessManager::VIEW],
        ]);

        $this->save($product, $pse, '9.00', $reader);

        self::assertSame(4.0, (float) $this->stored($pse));
        $field = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$product->getId())->filter('[data-testid="combinations-purchase-price-'.$pse->getId().'"]');
        self::assertCount(1, $field);
        self::assertSame('4', $field->attr('value'));
        $help = $this->client->getCrawler()->filter('[data-testid="combinations-purchase-price-help-'.$pse->getId().'"]');
        self::assertStringContainsString('Recalculated at each reception', $help->text(), 'how the receptions move the cost');
        self::assertSame($help->attr('id'), $field->attr('aria-describedby'), 'the help is read with the field');
        self::assertNotNull($field->attr('readonly'));
        self::assertNull($field->attr('name'), 'a read-only field posts nothing');
    }

    public function testTheFieldShowsTheSymbolOfTheDefaultCurrencyOfTheShop(): void
    {
        [$product, $pse] = $this->productWithACombination();
        $defaultCurrency = CurrencyQuery::create()->findOneByByDefault(1, $this->getPropelConnection());
        self::assertNotNull($defaultCurrency);
        $admin = $this->factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$product->getId());

        $symbol = $crawler->filter('input[name="purchase_price['.$pse->getId().']"] + .input-group-text');
        self::assertCount(1, $symbol, 'The purchase price is expressed in the accounting currency, shown beside the field.');
        self::assertSame((string) $defaultCurrency->getSymbol(), trim($symbol->text()));
    }

    public function testATypedPriceMovesTheValuationOfTheLineFromTheSellingPriceToThePurchasePrice(): void
    {
        [$product, $pse] = $this->productWithACombination();
        $this->save($product, $pse, '');

        $before = $this->valuationRow((string) $pse->getRef());
        self::assertSame('-', $before['cost'], 'Without a purchase price the value at cost is empty.');
        self::assertEqualsWithDelta(175.0, $this->amount($before['selling']), 0.01, '7 in stock at 25.');

        $this->save($product, $pse, '4');

        $after = $this->valuationRow((string) $pse->getRef());
        self::assertStringContainsString('Cost', $after['text']);
        self::assertStringNotContainsString('Selling price excl. tax', $after['text']);
        self::assertEqualsWithDelta(28.0, $this->amount($after['cost']), 0.01, '7 in stock at the purchase price of 4.');
    }

    private function amount(string $cell): float
    {
        return (float) preg_replace('/\D/', '', $cell) / 100;
    }

    /**
     * @return array{text: string, cost: string, selling: string}
     */
    private function valuationRow(string $ref): array
    {
        for ($page = 1; $page <= 400; ++$page) {
            $crawler = $this->client->request('GET', '/admin/reports/stock/valuation?page='.$page);
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            $rows = $crawler->filter('[data-testid="report-stock-row"]');
            foreach ($rows as $row) {
                if ($ref === trim($row->getElementsByTagName('code')->item(0)?->textContent ?? '')) {
                    $cells = new \Symfony\Component\DomCrawler\Crawler($row);

                    return [
                        'text' => preg_replace('/\s+/u', ' ', $row->textContent) ?? '',
                        'cost' => $cells->filter('[data-testid="report-stock-value"]')->text('', true),
                        'selling' => $cells->filter('[data-testid="report-stock-selling-value"]')->text('', true),
                    ];
                }
            }
            if (\count($rows) < 25) {
                break;
            }
        }

        self::fail($ref.' is not listed in the valuation.');
    }

    private function save(Product $product, ProductSaleElements $pse, string $purchasePrice, ?Admin $admin = null): void
    {
        $admin ??= $this->factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$product->getId());
        $token = (string) $crawler->filter('form[data-testid="combinations-form"] input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', '/admin/product/combinations/update', [
            '_token' => $token,
            'product_id' => $product->getId(),
            'tax_rule' => $product->getTaxRuleId(),
            'default_pse' => $pse->getId(),
        ] + CombinationGridFields::of([[$pse, [
            'reference' => (string) $pse->getRef(),
            'quantity' => (float) $pse->getQuantity(),
            'price' => '25',
            'purchase_price' => $purchasePrice,
        ]]]));

        self::assertSame(302, $this->client->getResponse()->getStatusCode());
    }

    private function shown(Product $product, ProductSaleElements $pse): ?string
    {
        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$product->getId());

        return $crawler->filter('input[name="purchase_price['.$pse->getId().']"]')->attr('value');
    }

    private function stored(ProductSaleElements $pse): string|float|null
    {
        ProductSaleElementsTableMap::clearInstancePool();
        $fresh = ProductSaleElementsQuery::create()->findPk($pse->getId(), $this->getPropelConnection());
        self::assertNotNull($fresh);

        return $fresh->getPurchasePrice();
    }

    /**
     * @return array{Product, ProductSaleElements}
     */
    private function productWithACombination(): array
    {
        $currency = CurrencyQuery::create()->findOneByByDefault(1, $this->getPropelConnection())
            ?? $this->factory->currency(['byDefault' => 1]);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency, ['basePrice' => 25.0, 'baseQuantity' => 7]);
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne($this->getPropelConnection());
        self::assertNotNull($pse);
        $this->factory->attributeCombination($pse, $this->factory->attributeAv($this->factory->attribute(['title' => 'Size']), ['title' => 'Large']));

        return [$product, $pse];
    }
}
