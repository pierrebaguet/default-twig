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
use Thelia\Core\Event\Administrator\AdministratorSaleUnitsEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Catalog\Bundle\BundleCompositionService;
use Thelia\Domain\Catalog\Bundle\BundlePriceMode;
use Thelia\Domain\Purchasing\Margin\PriceFromCost;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductPriceTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\SaleUnit;
use Thelia\Model\SaleUnitQuery;
use Thelia\Model\Supplier;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * Setting the prices from the cost in the back office: the helper beside the price of a
 * combination, the warning of a price under the cost, and the bulk action of the product list
 * with its preview. All of it for who holds the right on the purchase prices and may write the
 * products, and nowhere else.
 */
final class PriceFromCostBackOfficeTest extends WebIntegrationTestCase
{
    private const ALL = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private const PREVIEW = '/admin/products/price-from-cost/preview';

    private const APPLY = '/admin/products/price-from-cost/apply';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!class_exists(PriceFromCost::class)) {
            self::markTestSkipped('The core does not set prices from the cost yet.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheCombinationOffersTheHelperWithFieldsThatAreNeverSubmitted(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $saleElements = $this->costed('10.000000');

        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$saleElements->getProductId());

        $helper = $crawler->filter(\sprintf('[data-testid="combinations-from-cost-%d"]', $saleElements->getId()));
        self::assertCount(1, $helper);
        self::assertCount(0, $helper->filter('[name]'), 'The helper fields have no name: a disabled or named field would be validated and submitted.');

        // A price of 25 over a cost of 10: neither warning shows until a price under the cost is typed.
        foreach (['combinations-loss-notice-%d', 'combinations-sale-loss-notice-%d', 'combinations-from-cost-error-%d'] as $testId) {
            $notice = $crawler->filter(\sprintf('[data-testid="'.$testId.'"]', $saleElements->getId()));
            self::assertCount(1, $notice, $testId);
            self::assertNotNull($notice->attr('hidden'), $testId.' is hidden as rendered.');
            self::assertDoesNotMatchRegularExpression('/\\bd-(block|flex|inline\\S*)\\b/', (string) $notice->attr('class'), $testId.': a display class would win over the hidden attribute.');
        }

        // Each warning sits in the cell of the field it is about.
        self::assertCount(1, $crawler->filterXPath(\sprintf('//td[.//input[@name="price[%1$d]"]]//*[@data-testid="combinations-loss-notice-%1$d"]', $saleElements->getId())));
        self::assertCount(1, $crawler->filterXPath(\sprintf('//td[.//input[@name="sale_price[%1$d]"]]//*[@data-testid="combinations-sale-loss-notice-%1$d"]', $saleElements->getId())));
    }

    public function testARestrictedAdministratorCannotPriceFromTheCost(): void
    {
        $saleElements = $this->costed('10.000000');
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $token = $this->bulkToken();
        $this->restrictToASaleUnit([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);

        $crawler = $this->client->request('GET', '/admin/products');
        self::assertCount(0, $crawler->filter('[data-testid="product-bulk-price-from-cost-option"]'), 'The prices hold for every sale unit.');

        foreach ([self::PREVIEW, self::APPLY] as $url) {
            $this->client->request('POST', $url, ['_token' => $token, 'mode' => 'coefficient', 'value' => '2', 'product_ids' => [$saleElements->getProductId()]]);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $url);
        }

        self::assertSame('25.000000', $this->priceOf($saleElements));
    }

    public function testAPreviewWhoseCostsChangedIsNotApplied(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $costed = $this->costed('10.000000');
        $token = $this->bulkToken();
        $fingerprint = $this->fingerprint($token, 'coefficient', '3', [$costed->getProductId()]);

        ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($costed->getId())->update(['Price' => '12.000000'], $this->getPropelConnection());
        $this->client->request('POST', self::APPLY, ['_token' => $token, 'mode' => 'coefficient', 'value' => '3', 'fingerprint' => $fingerprint, 'product_ids' => [$costed->getProductId()]]);

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('The costs have changed since the preview', $crawler->filter('[data-testid="bo-flash-danger"]')->text());
        self::assertSame('25.000000', $this->priceOf($costed), 'Nothing is written.');

        $this->client->request('POST', self::APPLY, ['_token' => $token, 'mode' => 'coefficient', 'value' => '3', 'product_ids' => [$costed->getProductId()]]);
        self::assertSame('25.000000', $this->priceOf($costed), 'An application without the preview it confirms writes nothing either.');
    }

    public function testTheRefusalsOfTheCoreAreTranslated(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $costed = $this->costed('10.000000');
        $token = $this->bulkToken();
        $this->client->request('GET', '/admin/products?lang=fr_FR');

        foreach ([
            [self::PREVIEW, 'coefficient', '0', 'Un coefficient doit être supérieur à zéro.'],
            [self::PREVIEW, 'coefficient', 'abc', 'Le coefficient n\'est pas un nombre.'],
            [self::PREVIEW, 'coefficient', '1000001', 'Le prix est trop grand pour être calculé.'],
            [self::PREVIEW, 'markup_rate', '100', "Un taux de marque doit être compris entre 0\u{00A0}% inclus et 100\u{00A0}% exclu."],
            [self::PREVIEW, 'markup_rate', 'abc', 'Le taux de marque n\'est pas un nombre.'],
            [self::APPLY, 'coefficient', '3', "Les coûts ont changé depuis l'aperçu\u{00A0}: relancez-le."],
        ] as [$url, $mode, $value, $french]) {
            $this->client->request('POST', $url, ['_token' => $token, 'mode' => $mode, 'value' => $value, 'fingerprint' => 'stale', 'product_ids' => [$costed->getProductId()]]);
            $crawler = $this->client->followRedirect();
            self::assertSame($french, trim($crawler->filter('[data-testid="bo-flash-danger"]')->text()), $mode.' '.$value);
        }

        // Refusals no screen can provoke today, translated all the same.
        $catalogue = require \dirname(__DIR__, 2).'/translations/backoffice.fr_FR.php';
        self::assertSame('Le coût n\'est pas un nombre.', $catalogue['The cost is not a number.'] ?? null);
        self::assertSame('Le coût ne peut pas être négatif.', $catalogue['The cost cannot be negative.'] ?? null);
        self::assertSame("Un taux de marque doit être inférieur à 100\u{00A0}%.", $catalogue['A markup rate must be below 100 %.'] ?? null);
    }

    public function testNeitherTheHelperNorTheBulkActionWithoutBothRights(): void
    {
        $saleElements = $this->costed('10.000000');

        foreach ([
            [AdminResources::PRODUCT => self::ALL],
            [AdminResources::PRODUCT => [AccessManager::VIEW, AccessManager::UPDATE], AdminResources::PURCHASE_PRICE => []],
            [AdminResources::PRODUCT => [AccessManager::VIEW], AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]],
        ] as $grants) {
            $this->as($grants);
            $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$saleElements->getProductId());
            self::assertCount(0, $crawler->filter('[data-testid^="combinations-from-cost-"]'));

            $crawler = $this->client->request('GET', '/admin/products');
            self::assertCount(0, $crawler->filter('[data-testid="product-bulk-price-from-cost-option"]'));
            self::assertCount(0, $crawler->filter('[data-testid="product-bulk-price-from-cost-modal"]'));
        }

        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $crawler = $this->client->request('GET', '/admin/products');
        self::assertCount(1, $crawler->filter('[data-testid="product-bulk-price-from-cost-option"]'));
    }

    public function testTheBulkRoutesRefuseWhoLacksARight(): void
    {
        $saleElements = $this->costed('10.000000');
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $token = $this->bulkToken();

        foreach ([[AdminResources::PRODUCT => self::ALL], [AdminResources::PRODUCT => [AccessManager::VIEW], AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]] as $grants) {
            $this->as($grants);

            foreach ([self::PREVIEW, self::APPLY] as $url) {
                $this->client->request('POST', $url, ['_token' => $token, 'mode' => 'coefficient', 'value' => '2', 'product_ids' => [$saleElements->getProductId()]]);
                self::assertSame(403, $this->client->getResponse()->getStatusCode(), $url);
            }
        }

        self::assertSame('25.000000', $this->priceOf($saleElements));
    }

    public function testThePreviewShowsOldAndNewPricesAndTheArticlesWithoutCostAndWritesNothing(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $costed = $this->costed('10.000000');
        $uncosted = $this->costed(null);
        $token = $this->bulkToken();

        $crawler = $this->client->request('POST', self::PREVIEW, ['_token' => $token, 'mode' => 'coefficient', 'value' => '3', 'product_ids' => [$costed->getProductId(), $uncosted->getProductId()]]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $line = $crawler->filter(\sprintf('[data-testid="price-from-cost-line-%d"]', $costed->getId()));
        self::assertCount(1, $line);
        self::assertStringContainsString('25', $line->text(), 'The current price.');
        self::assertStringContainsString('30', $line->text(), 'The new price: cost 10, coefficient 3.');
        self::assertCount(1, $crawler->filter(\sprintf('[data-testid="price-from-cost-skipped-%d"]', $uncosted->getId())));
        self::assertCount(0, $crawler->filter(\sprintf('[data-testid="price-from-cost-line-%d"]', $uncosted->getId())));
        self::assertCount(1, $crawler->filter('[data-testid="price-from-cost-apply"]'));
        self::assertSame('25.000000', $this->priceOf($costed), 'A preview writes nothing.');
    }

    public function testThePreviewLeavesAsideAnArticleThatCostsNothingAndSaysWhy(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $free = $this->costed('0.000000');
        $uncosted = $this->costed(null);
        $token = $this->bulkToken();

        $crawler = $this->client->request('POST', self::PREVIEW, ['_token' => $token, 'mode' => 'coefficient', 'value' => '3', 'product_ids' => [$free->getProductId(), $uncosted->getProductId()]]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter(\sprintf('[data-testid="price-from-cost-line-%d"]', $free->getId())), 'no price of zero offered');
        self::assertStringContainsString('zero cost', $crawler->filter(\sprintf('[data-testid="price-from-cost-skipped-reason-%d"]', $free->getId()))->text());
        self::assertStringContainsString('no cost', $crawler->filter(\sprintf('[data-testid="price-from-cost-skipped-reason-%d"]', $uncosted->getId()))->text());
    }

    public function testApplyWritesThePricesOfTheCostedArticlesAndLeavesTheOthers(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $costed = $this->costed('10.000000');
        $uncosted = $this->costed(null);
        $token = $this->bulkToken();

        $ids = [$costed->getProductId(), $uncosted->getProductId()];
        $this->client->request('POST', self::APPLY, ['_token' => $token, 'mode' => 'markup_rate', 'value' => '60', 'fingerprint' => $this->fingerprint($token, 'markup_rate', '60', $ids), 'product_ids' => $ids]);

        self::assertTrue($this->client->getResponse()->isRedirection());
        self::assertSame('25.000000', $this->priceOf($costed), 'Cost 10 at a 60 % markup rate: 25.');
        self::assertSame('25.000000', $this->priceOf($uncosted), 'No cost: left as it is.');

        $this->client->request('POST', self::APPLY, ['_token' => $token, 'mode' => 'coefficient', 'value' => '3', 'fingerprint' => $this->fingerprint($token, 'coefficient', '3', [$costed->getProductId()]), 'product_ids' => [$costed->getProductId()]]);
        self::assertSame('30.000000', $this->priceOf($costed));
    }

    public function testARefusedWriteIsReportedAsAWholeAndTheRefusedPriceIsUntouched(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $first = $this->costed('10.000000');
        $refused = $this->costed('10.000000', false);
        $token = $this->bulkToken();

        // The product without a title cannot be saved by the real price update: the whole action stops.
        $ids = [$first->getProductId(), $refused->getProductId()];
        $this->client->request('POST', self::APPLY, ['_token' => $token, 'mode' => 'coefficient', 'value' => '3', 'fingerprint' => $this->fingerprint($token, 'coefficient', '3', $ids), 'product_ids' => $ids]);

        $crawler = $this->client->followRedirect();
        $danger = trim($crawler->filter('[data-testid="bo-flash-danger"]')->text());
        self::assertSame('No price was changed: the update was refused. The reason is in the log of the shop.', $danger, 'The raw reason of the failure stays in the log.');
        // That the price written before the refusal is rolled back is proved by the core test of the
        // bulk action: the transaction this test class runs in swallows a nested rollback.
        self::assertSame('25.000000', $this->priceOf($refused));
    }

    public function testAMarkupRateOfOneHundredPercentIsRefusedAndNothingIsWritten(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $costed = $this->costed('10.000000');
        $token = $this->bulkToken();

        foreach ([self::PREVIEW, self::APPLY] as $url) {
            $this->client->request('POST', $url, ['_token' => $token, 'mode' => 'markup_rate', 'value' => '100', 'product_ids' => [$costed->getProductId()]]);
            self::assertTrue($this->client->getResponse()->isRedirection(), $url);
            $crawler = $this->client->followRedirect();
            self::assertCount(1, $crawler->filter('[data-testid="bo-flash-danger"]'), $url);
        }

        self::assertSame('25.000000', $this->priceOf($costed));
    }

    public function testASavedPriceUnderTheCostIsWarnedAboutButSaved(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $saleElements = $this->costed('10.000000');
        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$saleElements->getProductId());
        $token = (string) $crawler->filter('form[data-testid="combinations-form"] input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', '/admin/product/combinations/update', $this->grid($saleElements, $token, '9', true, '8'));

        self::assertTrue($this->client->getResponse()->isRedirection());
        self::assertSame('9.000000', $this->priceOf($saleElements), 'The save is not blocked.');
        $crawler = $this->client->followRedirect();
        $warning = $crawler->filter('[data-testid="bo-flash-warning"]');
        self::assertCount(1, $warning);
        self::assertStringContainsString('regulated by law in France', $warning->text());
        self::assertStringContainsString((string) $saleElements->getRef(), $warning->text());
    }

    public function testABundleSavedUnderTheCostOfItsCompositionIsWarnedAbout(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $first = $this->costed('10.000000');
        $second = $this->costed('4.000000');
        $bundle = $this->costed('1.000000');
        $service = $this->getService(BundleCompositionService::class);
        $service->setBundleSettings((int) $bundle->getProductId(), true, BundlePriceMode::Fixed);
        $service->addItem((int) $bundle->getProductId(), (int) $first->getId(), '1');
        $service->addItem((int) $bundle->getProductId(), (int) $second->getId(), '2');
        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$bundle->getProductId());
        $token = (string) $crawler->filter('form[data-testid="combinations-form"] input[name="_token"]')->first()->attr('value');

        // 15 is above the cost of its own combination (1) but under the cost of its composition (10 + 2 × 4).
        $this->client->request('POST', '/admin/product/combinations/update', $this->grid($bundle, $token, '15', false, '0'));

        $crawler = $this->client->followRedirect();
        $warning = $crawler->filter('[data-testid="bo-flash-warning"]');
        self::assertCount(1, $warning);
        self::assertStringContainsString((string) $bundle->getRef(), $warning->text());
    }

    public function testAPriceAboveTheCostGivesNoWarning(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL, AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $saleElements = $this->costed('10.000000');
        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$saleElements->getProductId());
        $token = (string) $crawler->filter('form[data-testid="combinations-form"] input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', '/admin/product/combinations/update', $this->grid($saleElements, $token, '10', false, '0'));

        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('[data-testid="bo-flash-warning"]'), 'A price equal to the cost is not a loss.');
    }

    public function testWithoutTheRightOnThePurchasePricesNoCostLeaksThroughTheWarning(): void
    {
        $this->as([AdminResources::PRODUCT => self::ALL]);
        $saleElements = $this->costed('10.000000');
        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$saleElements->getProductId());
        $token = (string) $crawler->filter('form[data-testid="combinations-form"] input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', '/admin/product/combinations/update', $this->grid($saleElements, $token, '9', false, '0'));

        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('[data-testid="bo-flash-warning"]'));
    }

    /**
     * @return array<string, mixed>
     */
    private function grid(ProductSaleElements $saleElements, string $token, string $price, bool $onSale, string $salePrice): array
    {
        $id = $saleElements->getId();

        return [
            '_token' => $token,
            'product_id' => $saleElements->getProductId(),
            'tax_rule' => $saleElements->getProduct()->getTaxRuleId(),
            'currency' => Currency::getDefaultCurrency()->getId(),
            'product_sale_element_id' => [$id],
            'reference' => [$id => $saleElements->getRef()],
            'price' => [$id => $price],
            'sale_price' => [$id => $salePrice],
            'quantity' => [$id => 5],
            'weight' => [$id => 1],
            'default_pse' => $id,
        ] + ($onSale ? ['onsale' => [$id => 1]] : []);
    }

    /**
     * @param list<int> $productIds
     */
    private function fingerprint(string $token, string $mode, string $value, array $productIds): string
    {
        $crawler = $this->client->request('POST', self::PREVIEW, ['_token' => $token, 'mode' => $mode, 'value' => $value, 'product_ids' => $productIds]);
        $fingerprint = $crawler->filter('form[data-testid="price-from-cost-apply-form"] input[name="fingerprint"]');
        self::assertCount(1, $fingerprint, 'The preview carries what it showed.');

        return (string) $fingerprint->attr('value');
    }

    /**
     * @param array<string, list<string>> $grants
     */
    private function restrictToASaleUnit(array $grants): void
    {
        // The suite may run on a shop that already declares sale units.
        SaleUnitQuery::create()->find($this->getPropelConnection())->delete($this->getPropelConnection());
        $unit = (new SaleUnit())->setCode('north')->setActive(true)->setPosition(1)->setLocale('en_US')->setTitle('north title');
        $unit->save($this->getPropelConnection());

        $admin = $this->factory->restrictedAdmin($grants);
        $admin->eraseCredentials();
        $this->getService(EventDispatcherInterface::class)->dispatch(
            new AdministratorSaleUnitsEvent((int) $admin->getId(), [(int) $unit->getId()]),
            TheliaEvents::ADMINISTRATOR_UPDATE_SALE_UNITS,
        );
        $this->injector->setAdmin($admin);
    }

    private function bulkToken(): string
    {
        $crawler = $this->client->request('GET', '/admin/products');
        $token = $crawler->filter('form[data-testid="product-bulk-price-from-cost-form"] input[name="_token"]');
        self::assertSame(1, $token->count(), 'The product list renders no price from the cost form.');

        return (string) $token->attr('value');
    }

    /**
     * @param array<string, list<string>> $grants
     */
    private function as(array $grants): void
    {
        $admin = $this->factory->restrictedAdmin($grants);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    private function costed(?string $cost, bool $titled = true): ProductSaleElements
    {
        // The update of a price saves the product, which needs a title for its address.
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency(), $titled ? ['title' => 'Price from cost '.uniqid('', false)] : []);
        $saleElements = $product->getDefaultSaleElements();
        ProductPriceQuery::create()
            ->filterByProductSaleElementsId($saleElements->getId())
            ->filterByCurrencyId(Currency::getDefaultCurrency()->getId())
            ->findOneOrCreate()
            ->setPrice('25.000000')
            ->setPromoPrice('20.000000')
            ->setFromDefaultCurrency(0)
            ->save($this->getPropelConnection());

        if (null !== $cost) {
            $supplier = (new Supplier())->setName('Price supplier')->setCurrencyId(Currency::getDefaultCurrency()->getId());
            $supplier->save($this->getPropelConnection());
            (new ProductSaleElementsSupplier())
                ->setSupplierId($supplier->getId())
                ->setProductSaleElementsId($saleElements->getId())
                ->setPrice($cost)
                ->setIsMain(1)
                ->save($this->getPropelConnection());
        }

        return $saleElements;
    }

    private function priceOf(ProductSaleElements $saleElements): string
    {
        ProductPriceTableMap::clearInstancePool();

        return (string) ProductPriceQuery::create()
            ->filterByProductSaleElementsId($saleElements->getId())
            ->filterByCurrencyId(Currency::getDefaultCurrency()->getId())
            ->findOne($this->getPropelConnection())
            ->getPrice();
    }
}
