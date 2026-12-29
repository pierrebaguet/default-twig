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

namespace BackOfficeDefaultTwigBundle\Service\Product;

use BackOfficeDefaultTwigBundle\Service\Bundle\BundleCore;
use BackOfficeDefaultTwigBundle\Service\Catalog\ProductFilterCatalog;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Catalog\Product\Identifier\GtinDuplicateFinder;
use Thelia\Domain\Catalog\Product\Identifier\GtinSharer;
use Thelia\Domain\Catalog\Quantity\UnitCode;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Catalog\Stock\SellableStock;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Domain\Taxation\TaxEngine\Calculator;
use Thelia\Model\Attribute;
use Thelia\Model\AttributeAv;
use Thelia\Model\AttributeAvQuery;
use Thelia\Model\AttributeQuery;
use Thelia\Model\AttributeTemplateQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\TaxRule;
use Thelia\Model\TaxRuleQuery;

final readonly class CombinationsTabContextBuilder
{
    public function __construct(
        private GtinDuplicateFinder $duplicateFinder = new GtinDuplicateFinder(),
        private ProductFilterCatalog $catalog = new ProductFilterCatalog(),
        private CombinationLabeler $labeler = new CombinationLabeler(),
        private CombinationDisplayOrder $displayOrder = new CombinationDisplayOrder(),
        private StockSettings $stockSettings = new StockSettings(),
        private ?CombinationSellableReader $sellableReader = null,
        private CombinationExchangeRate $exchangeRate = new CombinationExchangeRate(),
    ) {
    }

    /**
     * @return array{
     *     product: Product,
     *     pse_rows: list<array<string, mixed>>,
     *     has_combinations: bool,
     *     default_pse: array<string, mixed>|null,
     *     tax_rule_id: int,
     *     tax_rules: list<array{id: int, title: string}>,
     *     currency: array{id: int, symbol: string, name: string, code: string, is_default: bool},
     *     template_attributes: list<array{id: int, title: string, values: list<array{id: int, title: string}>}>,
     *     stock_policies: list<array{value: int, label: string}>,
     *     limited_policy: int,
     *     unlimited_policy: int,
     *     without_limit_policies: list<int>,
     *     default_low_stock_threshold: float,
     *     purchase_price_supported: bool,
     *     purchase_price_currency_symbol: string,
     *     unit_choices: list<array{code: string, label: string, symbol: string}>,
     *     decimals_choices: list<int>
     * }
     */
    public function build(Product $product, ?int $currencyId = null, ?string $uiLocale = null): array
    {
        $uiLocale ??= $this->defaultLocale();
        $locale = $uiLocale;
        $currency = $this->resolveCurrency($currencyId);
        $rows = [];
        $hasCombinations = false;
        $taxed = $this->taxedPriceOf($product, $currency);
        $combinations = $this->displayOrder->of($product);
        // The combination of a bundle holds no stock of its own: the stock of its components decides, so no figure is shown.
        $isBundle = BundleCore::present() && 1 === (int) $product->getIsBundle();
        $sellable = $isBundle ? [] : ($this->sellableReader?->of($combinations) ?? []);
        $shopThreshold = $this->stockSettings->lowStockThreshold();
        foreach ($combinations as $pse) {
            $description = $this->labeler->describe($pse, $locale);
            $hasCombinations = $hasCombinations || CombinationLabeler::DEFAULT_LABEL !== $description['label'];

            // A combination written without any price (by the API, an import) has no
            // row to read or to convert: the tab shows it unpriced instead of failing.
            try {
                $price = $pse->getPricesByCurrency($currency);
            } catch (PropelException $databaseFailure) {
                throw $databaseFailure;
            } catch (\RuntimeException) {
                $price = null;
            }
            $row = [
                'id' => (int) $pse->getId(),
                'label' => $description['label'],
                'ref' => (string) $pse->getRef(),
                // Null, never 0: a 0 shown here would be saved back as a free price.
                'price' => $price?->getPrice(),
                'sale_price' => $price?->getPromoPrice(),
                'price_with_tax' => $taxed($price?->getPrice()),
                'sale_price_with_tax' => $taxed($price?->getPromoPrice()),
                'quantity' => (float) $pse->getQuantity(),
                'sellable' => $sellable[(int) $pse->getId()] ?? null,
                'out_of_stock_policy' => OutOfStockPolicy::fromStored($pse->getOutOfStockPolicy())->value,
                'preorder_limit' => $pse->getPreorderLimit(),
                'restock_date' => $pse->getRestockDate('Y-m-d'),
                'low_stock_threshold' => $pse->getLowStockThreshold(),
                'purchase_price' => PurchasePriceContext::shown($pse),
                'weight' => (float) $pse->getWeight(),
                'ean_code' => (string) $pse->getEanCode(),
                'mpn' => (string) $pse->getMpn(),
                'manufacturer_brand_id' => (int) $pse->getManufacturerBrandId(),
                'gtin_shared_with' => [],
                'onsale' => (bool) $pse->getPromo(),
                'isnew' => (bool) $pse->getNewness(),
                'isdefault' => (bool) $pse->getIsDefault(),
                'visible' => (bool) $pse->getVisible(),
                'position' => (int) $pse->getPosition(),
            ] + $this->quantityRuleFields($pse, $uiLocale);
            $row['unit_symbol'] = UnitCode::tryFrom($row['unit_code'])?->symbol();
            $row['sellable_state'] = $this->sellableState($row);
            $row['sellable_available'] = $row['sellable'] !== null ? $this->sellableAvailable($row) : null;
            $row['low_stock_threshold_applied'] = $row['low_stock_threshold'] ?? $shopThreshold;
            // Same rule as the core alert.
            $row['low_stock'] = $row['sellable'] !== null && $row['quantity'] <= $row['low_stock_threshold_applied'];
            $rows[] = $row;
        }

        $rows = $this->withSharedCodes($rows);
        $defaultPse = null;
        foreach ($rows as $row) {
            if ($row['isdefault']) {
                $defaultPse = $row;
                break;
            }
        }

        if ($defaultPse === null && $rows !== []) {
            $defaultPse = $rows[0];
        }

        return [
            'product' => $product,
            'pse_rows' => $rows,
            'has_combinations' => $hasCombinations,
            'default_pse' => $defaultPse,
            'tax_rule_id' => (int) $product->getTaxRuleId(),
            'tax_rules' => $this->collectTaxRules($locale),
            'currency' => [
                'id' => (int) $currency->getId(),
                'symbol' => (string) $currency->getSymbol(),
                'name' => (string) $currency->getName(),
                'code' => (string) $currency->getCode(),
                'is_default' => (bool) $currency->getByDefault(),
            ],
            'available_currencies' => $this->collectCurrencies(),
            'follows_exchange_rate' => !$currency->getByDefault()
                && $this->exchangeRate->allFollow(array_map(static fn (array $row): int => $row['id'], $rows), (int) $currency->getId()),
            'template_attributes' => $this->collectTemplateAttributes($product, $locale),
            'stock_policies' => $this->stockPolicies(),
            'limited_policy' => OutOfStockPolicy::Limited->value,
            'unlimited_policy' => OutOfStockPolicy::Unlimited->value,
            'without_limit_policies' => self::withoutLimitPolicies(),
            'default_low_stock_threshold' => $this->stockSettings->lowStockThreshold(),
            'purchase_price_supported' => PurchasePriceContext::coreHasPurchasePrice(),
            // The accounting currency is the default one: core/lib/Thelia/Domain/Accounting/SalesJournal.php:64 reads it as $shopCurrency.
            'purchase_price_currency_symbol' => (string) $this->resolveCurrency(null)->getSymbol(),
            'brand_options' => $this->catalog->brands($locale),
            'product_brand_title' => $this->productBrandTitle($product, $locale),
            'unit_choices' => $this->unitChoices($uiLocale),
            'decimals_choices' => [0, 1, 2, 3],
        ];
    }

    /**
     * The price with taxes as the calculate-price endpoint gives it. Null when there is no price or the
     * rule cannot convert it: the field stays empty rather than showing the price without taxes.
     *
     * @return \Closure(float|string|null): ?float
     */
    private function taxedPriceOf(Product $product, Currency $currency): \Closure
    {
        $taxRule = TaxRuleQuery::create()->findPk((int) $product->getTaxRuleId());
        $country = CountryQuery::create()->findOneByByDefault(1);
        $calculator = null;
        if ($taxRule !== null && $country !== null) {
            try {
                $calculator = (new Calculator())->inCurrency($currency)->loadTaxRule($taxRule, $country, $product);
            } catch (PropelException $databaseFailure) {
                throw $databaseFailure;
            } catch (\Throwable) {
                $calculator = null;
            }
        }

        return static function (float|string|null $price) use ($calculator): ?float {
            if ($price === null || $calculator === null) {
                return null;
            }

            try {
                return round((float) $calculator->getTaxedPrice((float) $price), 6);
            } catch (PropelException $databaseFailure) {
                throw $databaseFailure;
            } catch (\Throwable) {
                return null;
            }
        };
    }

    /**
     * The quantity rules of a combination as the tab shows them: the numbers written with
     * the decimal separator of the admin's language and without trailing zeros, "0,75"
     * rather than "0.750000".
     *
     * @return array{min_quantity: string, quantity_step: string, quantity_decimals: int, unit_quantity: string, reference_unit_quantity: string, unit_code: string}
     */
    private function quantityRuleFields(ProductSaleElements $pse, string $uiLocale): array
    {
        return [
            'min_quantity' => $this->displayed($pse->getMinQuantity() ?? '1', $uiLocale),
            'quantity_step' => $this->displayed($pse->getQuantityStep() ?? '1', $uiLocale),
            'quantity_decimals' => (int) $pse->getQuantityDecimals(),
            'unit_quantity' => $this->displayed($pse->getUnitQuantity(), $uiLocale),
            'reference_unit_quantity' => $this->displayed($pse->getReferenceUnitQuantity(), $uiLocale),
            'unit_code' => (string) $pse->getUnitCode(),
        ];
    }

    /**
     * unlimited, pre, none, held (differs from the stock) or sync; null for a bundle.
     *
     * @param array<string, mixed> $row
     */
    private function sellableState(array $row): ?string
    {
        $sellable = $row['sellable'];
        if ($sellable === null) {
            return null;
        }

        if ($sellable['unlimited']) {
            return 'unlimited';
        }

        $available = $this->sellableAvailable($row);
        if ($available <= 0.0) {
            return 'none';
        }

        if ($row['out_of_stock_policy'] === OutOfStockPolicy::Limited->value && $row['quantity'] <= 0.0) {
            return 'pre';
        }

        return abs($available - $row['quantity']) > 1e-9 ? 'held' : 'sync';
    }

    /**
     * Whole pieces for a combination sold by the piece.
     *
     * @param array<string, mixed> $row
     */
    private function sellableAvailable(array $row): float
    {
        $available = (float) $row['sellable']['available'];

        return max(0.0, $row['quantity_decimals'] > 0 ? $available : floor($available));
    }

    private function displayed(?string $decimalColumn, string $uiLocale): string
    {
        if ($decimalColumn === null || trim($decimalColumn) === '') {
            return '';
        }

        $written = str_contains($decimalColumn, '.') ? rtrim(rtrim($decimalColumn, '0'), '.') : $decimalColumn;
        $separator = (new \NumberFormatter($uiLocale, \NumberFormatter::DECIMAL))->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);

        return str_replace('.', $separator !== '' ? $separator : '.', $written);
    }

    /**
     * The units the core knows, named in the admin's language, read once per tab.
     *
     * @return list<array{code: string, label: string, symbol: string}>
     */
    private function unitChoices(string $uiLocale): array
    {
        return array_map(
            static fn (UnitCode $unit): array => ['code' => $unit->value, 'label' => $unit->label($uiLocale).' ('.$unit->symbol().')', 'symbol' => $unit->symbol()],
            UnitCode::cases(),
        );
    }

    /**
     * Marks the rows whose GTIN another combination of the shop carries too, with the
     * references of those combinations: the tab is rendered as a sub-request, so the
     * warning shown after a save cannot be read from the flash messages here.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function withSharedCodes(array $rows): array
    {
        $sharersById = $this->duplicateFinder->sharersAmong(array_map(static fn (array $row): int => (int) $row['id'], $rows));

        foreach ($rows as $index => $row) {
            $rows[$index]['gtin_shared_with'] = array_map(
                static fn (GtinSharer $sharer): string => $sharer->productRef.' / '.$sharer->productSaleElementsRef,
                $sharersById[(int) $row['id']] ?? [],
            );
        }

        return $rows;
    }

    private function productBrandTitle(Product $product, string $locale): ?string
    {
        $brand = $product->getBrand();

        return $brand === null ? null : (string) $brand->setLocale($locale)->getTitle();
    }

    /**
     * @return list<array{id: int, code: string, symbol: string}>
     */
    private function collectCurrencies(): array
    {
        $currencies = [];
        foreach (CurrencyQuery::create()->orderByPosition()->find() as $currency) {
            $currencies[] = [
                'id' => (int) $currency->getId(),
                'code' => (string) $currency->getCode(),
                'symbol' => (string) $currency->getSymbol(),
            ];
        }

        return $currencies;
    }

    /**
     * @return list<array{id: int, title: string, values: list<array{id: int, title: string}>}>
     */
    private function collectTemplateAttributes(Product $product, string $locale): array
    {
        $templateId = (int) ($product->getTemplateId() ?? 0);
        if ($templateId <= 0) {
            return [];
        }

        $attributeIds = [];
        foreach (AttributeTemplateQuery::create()->filterByTemplateId($templateId)->orderByPosition()->find() as $entry) {
            $attributeIds[] = (int) $entry->getAttributeId();
        }
        if ($attributeIds === []) {
            return [];
        }

        $attributes = AttributeQuery::create()->filterById($attributeIds, Criteria::IN)->find();
        $byId = [];
        foreach ($attributes as $attribute) {
            \assert($attribute instanceof Attribute);
            $attribute->setLocale($locale);
            $byId[(int) $attribute->getId()] = $attribute;
        }

        $items = [];
        foreach ($attributeIds as $attributeId) {
            if (!isset($byId[$attributeId])) {
                continue;
            }
            $attribute = $byId[$attributeId];

            $values = [];
            $avRecords = AttributeAvQuery::create()
                ->filterByAttributeId($attributeId)
                ->orderByPosition()
                ->find();
            foreach ($avRecords as $av) {
                \assert($av instanceof AttributeAv);
                $av->setLocale($locale);
                $values[] = [
                    'id' => (int) $av->getId(),
                    'title' => (string) $av->getTitle(),
                ];
            }

            if ($values === []) {
                continue;
            }

            $items[] = [
                'id' => $attributeId,
                'title' => (string) $attribute->getTitle(),
                'values' => $values,
            ];
        }

        return $items;
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    private function collectTaxRules(string $locale): array
    {
        $rules = [];
        foreach (TaxRuleQuery::create()->orderById()->find() as $taxRule) {
            \assert($taxRule instanceof TaxRule);
            $taxRule->setLocale($locale);
            $rules[] = [
                'id' => (int) $taxRule->getId(),
                'title' => (string) $taxRule->getTitle(),
            ];
        }

        return $rules;
    }

    private function defaultLocale(): string
    {
        return LangQuery::create()->findOneByByDefault(1)?->getLocale() ?? 'en_US';
    }

    private function resolveCurrency(?int $currencyId): Currency
    {
        if ($currencyId !== null && $currencyId > 0) {
            $currency = CurrencyQuery::create()->findPk($currencyId);
            if ($currency !== null) {
                return $currency;
            }
        }

        $currency = CurrencyQuery::create()->findOneByByDefault(1);
        if ($currency !== null) {
            return $currency;
        }
        $first = CurrencyQuery::create()->orderByPosition()->findOne();
        if ($first === null) {
            throw new \RuntimeException('No currency configured.');
        }

        return $first;
    }

    /**
     * @return list<array{value: int, label: string}> labels are translation keys, translated by the template
     */
    private function stockPolicies(): array
    {
        return array_map(static fn (OutOfStockPolicy $policy): array => [
            'value' => $policy->value,
            'label' => self::stockPolicyLabel($policy->value),
        ], OutOfStockPolicy::cases());
    }

    /**
     * The modes that sell whatever the stock: those the core gives no ceiling, the modes it adds included.
     *
     * @return list<int>
     */
    private static function withoutLimitPolicies(): array
    {
        return array_values(array_map(
            static fn (OutOfStockPolicy $policy): int => $policy->value,
            array_filter(
                OutOfStockPolicy::cases(),
                static fn (OutOfStockPolicy $policy): bool => null === SellableStock::ceilingOf(0.0, $policy, null),
            ),
        ));
    }

    private static function stockPolicyLabel(int $policy): string
    {
        return match ($policy) {
            OutOfStockPolicy::Refuse->value => 'Refuse the sale',
            OutOfStockPolicy::Limited->value => 'Sell up to a limit (preorder)',
            OutOfStockPolicy::OrderFromSupplier->value => 'Sell and order from the supplier',
            default => 'Keep selling',
        };
    }
}
