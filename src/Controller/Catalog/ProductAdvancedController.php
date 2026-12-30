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

namespace BackOfficeDefaultTwigBundle\Controller\Catalog;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormAction;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\Admin\SaveConfirmation;
use BackOfficeDefaultTwigBundle\Service\Bundle\BundleCore;
use BackOfficeDefaultTwigBundle\Service\File\ProductVideoPresenter;
use BackOfficeDefaultTwigBundle\Service\I18n\EditLocaleResolver;
use BackOfficeDefaultTwigBundle\Service\Product\CombinationExchangeRate;
use BackOfficeDefaultTwigBundle\Service\Product\CombinationIdentifierNotices;
use BackOfficeDefaultTwigBundle\Service\Product\CombinationPositionMover;
use BackOfficeDefaultTwigBundle\Service\Product\CombinationsTabContextBuilder;
use BackOfficeDefaultTwigBundle\Service\Product\GroupPricesContextBuilder;
use BackOfficeDefaultTwigBundle\Service\Product\QuantityRuleSubmission;
use BackOfficeDefaultTwigBundle\Service\Product\ReferencePriceLineWriter;
use BackOfficeDefaultTwigBundle\Service\Product\ReferenceUnitPricePresenter;
use BackOfficeDefaultTwigBundle\Service\Product\SaleUnitValuesContextBuilder;
use BackOfficeDefaultTwigBundle\Service\Product\StockSettingsSubmission;
use BackOfficeDefaultTwigBundle\Service\Product\UnknownUnitCodeException;
use BackOfficeDefaultTwigBundle\Service\Purchasing\MarginScreens;
use BackOfficeDefaultTwigBundle\Service\SaleUnit\RestrictedAdminGuard;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Action\Image as ImageAction;
use Thelia\Core\Event\FeatureProduct\FeatureProductDeleteEvent;
use Thelia\Core\Event\FeatureProduct\FeatureProductUpdateEvent;
use Thelia\Core\Event\Image\ImageEvent;
use Thelia\Core\Event\Product\ProductCombinationGenerationEvent;
use Thelia\Core\Event\Product\ProductSetTemplateEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementCreateEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementDeleteEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementToggleVisibilityEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Event\UpdatePositionEvent;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Exception\TokenAuthenticationException;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Catalog\Product\Identifier\InvalidGtinException;
use Thelia\Domain\Catalog\Product\Identifier\InvalidMpnException;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\QuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\ReferenceUnitPriceCalculator;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Domain\Purchasing\Supplier\OrderingSupplierResolver;
use Thelia\Model\AccessoryQuery;
use Thelia\Model\Attribute;
use Thelia\Model\AttributeAvQuery;
use Thelia\Model\AttributeQuery;
use Thelia\Model\AttributeTemplateQuery;
use Thelia\Model\ContentQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Feature;
use Thelia\Model\FeatureAv;
use Thelia\Model\FeatureAvQuery;
use Thelia\Model\FeatureProductQuery;
use Thelia\Model\FeatureQuery;
use Thelia\Model\FeatureTemplateQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductAssociationTypeQuery;
use Thelia\Model\ProductDocument;
use Thelia\Model\ProductDocumentQuery;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductImage;
use Thelia\Model\ProductImageQuery;
use Thelia\Model\ProductPrice;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsProductDocument;
use Thelia\Model\ProductSaleElementsProductDocumentQuery;
use Thelia\Model\ProductSaleElementsProductImage;
use Thelia\Model\ProductSaleElementsProductImageQuery;
use Thelia\Model\ProductSaleElementsProductVideo;
use Thelia\Model\ProductSaleElementsProductVideoQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductVideoQuery;
use Thelia\Model\Template;
use Thelia\Model\TemplateQuery;
use Thelia\Tools\TokenProvider;
use Twig\Environment;

final class ProductAdvancedController
{
    private const RESOURCE = AdminResources::PRODUCT;
    private const EDIT_ROUTE = 'admin.products.update';
    private const PSE_THUMBNAIL_WIDTH = 200;
    private const PSE_THUMBNAIL_HEIGHT = 200;
    private const ASSOCIATION_SEARCH_LIMIT = 20;

    public function __construct(
        private readonly AdminFormAction $action,
        private readonly AdminAccessChecker $access,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly CombinationsTabContextBuilder $combinationsTabContextBuilder,
        private readonly EventDispatcherInterface $imageEvents,
        private readonly TokenProvider $tokens,
        private readonly ProductVideoPresenter $videoPresenter,
        private readonly CombinationIdentifierNotices $identifierNotices,
        private readonly TranslatorInterface $translator,
        private readonly SaleUnitValuesContextBuilder $saleUnitValuesContextBuilder,
        private readonly GroupPricesContextBuilder $groupPricesContextBuilder,
        private readonly RequestStack $requestStack,
        private readonly RestrictedAdminGuard $restricted,
        private readonly QuantityRuleSubmission $quantityRules,
        private readonly ReferenceUnitPriceCalculator $referenceUnitPrices,
        private readonly ReferenceUnitPricePresenter $referenceUnitPricePresenter,
        private readonly ReferencePriceLineWriter $referencePriceLines,
        private readonly MarginScreens $margins,
        private readonly AdminLogger $adminLogger,
        private readonly EditLocaleResolver $editLocale,
        private readonly LoggerInterface $logger,
        private readonly SaveConfirmation $saveConfirmation,
        private readonly CombinationExchangeRate $exchangeRate = new CombinationExchangeRate(),
    ) {
    }

    #[Route('/admin/product/{productId}/available-content/{folderId}.{_format}', name: 'admin.product.available-related-content', methods: ['GET'], requirements: ['productId' => '\d+', 'folderId' => '\d+'])]
    public function availableRelatedContent(int $productId, int $folderId, string $_format, Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $locale = $request->getLocale();
        $alreadyAssigned = \Thelia\Model\ProductAssociatedContentQuery::create()
            ->select('content_id')
            ->findByProductId($productId)
            ->toArray();

        $query = ContentQuery::create()
            ->useContentFolderQuery()
            ->filterByFolderId($folderId)
            ->endUse()
            ->filterById($alreadyAssigned, Criteria::NOT_IN)
            ->orderByPosition();

        $items = [];
        foreach ($query->find() as $content) {
            $items[] = ['id' => (int) $content->getId(), 'title' => $this->lookupTitle(static fn (string $in): string => (string) $content->setLocale($in)->getTitle(), $locale, '#'.$content->getId())];
        }

        return $_format === 'json' ? new JsonResponse($items) : new Response('');
    }

    #[Route('/admin/product/{productId}/available-accessories/{categoryId}.{_format}', name: 'admin.product.accessories-content', methods: ['GET'], requirements: ['productId' => '\d+', 'categoryId' => '\d+'])]
    public function availableAccessories(int $productId, int $categoryId, string $_format, Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $locale = $request->getLocale();
        $isBundlePicker = $request->query->getBoolean('bundle_component') && BundleCore::present();
        $query = ProductQuery::create()
            ->useProductCategoryQuery()
            ->filterByCategoryId($categoryId)
            ->endUse()
            ->orderByPosition();

        if ($isBundlePicker) {
            // The products a bundle may be made of: any product but a bundle, and not the
            // bundle itself. The accessories of the product do not come into it.
            $query->filterById($productId, Criteria::NOT_EQUAL)->filterByIsBundle(0);
        } else {
            $alreadyAssigned = AccessoryQuery::create()
                ->select('accessory')
                ->findByProductId($productId)
                ->toArray();
            $query->filterById(array_merge([$productId], array_map('intval', $alreadyAssigned)), Criteria::NOT_IN);
        }

        $items = [];
        foreach ($query->find() as $product) {
            $items[] = ['id' => (int) $product->getId(), 'title' => $this->lookupTitle(static fn (string $in): string => (string) $product->setLocale($in)->getTitle(), $locale, (string) $product->getRef()), 'ref' => (string) $product->getRef()];
        }

        return $_format === 'json' ? new JsonResponse($items) : new Response('');
    }

    /**
     * The products matching a search on reference or title, offered for a relation of this type.
     *
     * Products already related under this very type are out, and so is the product
     * itself. Products related under another type stay in: a case may be both an
     * accessory of the phone and a cross-sell of the charger, and excluding every
     * relation whatever its type would hide them from the other blocks.
     */
    #[Route('/admin/product/{productId}/available-associations/{typeCode}.json', name: 'admin.product.associations-content', methods: ['GET'], requirements: ['productId' => '\d+', 'typeCode' => '[a-z0-9_]+'])]
    public function availableAssociations(int $productId, string $typeCode, Request $request): JsonResponse
    {
        if ($this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return new JsonResponse([], Response::HTTP_FORBIDDEN);
        }

        $term = trim((string) $request->query->get('q', ''));
        $type = ProductAssociationTypeQuery::create()->filterByCode($typeCode)->findOne();

        if ('' === $term || null === $type) {
            return new JsonResponse([]);
        }

        $alreadyRelated = AccessoryQuery::create()
            ->filterByProductId($productId)
            ->filterByTypeId($type->getId())
            ->select('accessory')
            ->find()
            ->toArray();
        $excluded = array_merge([$productId], array_map('intval', $alreadyRelated));
        $pattern = '%'.addcslashes($term, '%_\\').'%';

        // The title is searched in every language, so the operator finds a product
        // by the name they know it under, whichever translation carries it.
        $products = ProductQuery::create()
            ->leftJoinProductI18n('search_i18n')
            ->condition('byRef', 'Product.Ref LIKE ?', $pattern)
            ->condition('byTitle', 'search_i18n.Title LIKE ?', $pattern)
            ->where(['byRef', 'byTitle'], Criteria::LOGICAL_OR)
            ->filterById($excluded, Criteria::NOT_IN)
            ->distinct()
            ->orderByRef()
            ->limit(self::ASSOCIATION_SEARCH_LIMIT)
            ->find();

        $productIds = array_map(static fn (Product $product): int => (int) $product->getId(), iterator_to_array($products));
        $titles = [];
        $translations = ProductI18nQuery::create()
            ->filterById($productIds, Criteria::IN)
            ->filterByLocale($this->associationSearchLocale($request))
            ->find();
        foreach ($translations as $translation) {
            $titles[(int) $translation->getId()] = (string) $translation->getTitle();
        }

        $items = [];
        foreach ($products as $product) {
            $productId = (int) $product->getId();
            $items[] = [
                'id' => $productId,
                'title' => $titles[$productId] ?? '',
                'ref' => (string) $product->getRef(),
                'visible' => (bool) $product->getVisible(),
            ];
        }

        return new JsonResponse($items);
    }

    #[Route('/admin/product/update-association-position', name: 'admin.product.update-association-position', methods: ['POST'])]
    public function updateAssociationPosition(Request $request): Response
    {
        $event = new UpdatePositionEvent(
            (int) ($request->query->get('association_id') ?? $request->request->get('association_id', 0)),
            (int) ($request->query->get('mode') ?? $request->request->get('mode', UpdatePositionEvent::POSITION_ABSOLUTE)),
            (int) ($request->query->get('position') ?? $request->request->get('position', 0)),
        );

        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            request: $request,
            event: $event,
            eventName: TheliaEvents::PRODUCT_UPDATE_ASSOCIATION_POSITION,
            actionLabel: 'Product relation reorder',
            successRoute: self::EDIT_ROUTE,
            successParameters: ['product_id' => (int) ($request->query->get('product_id') ?? $request->request->get('product_id', 0)), 'current_tab' => 'related'],
        );
    }

    #[Route('/admin/product/update-content-position', name: 'admin.product.update-content-position', methods: ['POST'])]
    public function updateContentPosition(Request $request): Response
    {
        $event = new UpdatePositionEvent(
            (int) ($request->query->get('content_id') ?? $request->request->get('content_id', 0)),
            (int) ($request->query->get('mode') ?? $request->request->get('mode', UpdatePositionEvent::POSITION_ABSOLUTE)),
            (int) ($request->query->get('position') ?? $request->request->get('position', 0)),
        );

        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            request: $request,
            event: $event,
            eventName: TheliaEvents::PRODUCT_UPDATE_CONTENT_POSITION,
            actionLabel: 'Product content reorder',
            successRoute: self::EDIT_ROUTE,
            successParameters: ['product_id' => (int) ($request->query->get('product_id') ?? $request->request->get('product_id', 0)), 'current_tab' => 'related'],
        );
    }

    #[Route('/admin/product/update-accessory-position', name: 'admin.product.update-accessory-position', methods: ['POST'])]
    public function updateAccessoryPosition(Request $request): Response
    {
        $event = new UpdatePositionEvent(
            (int) ($request->query->get('accessory_id') ?? $request->request->get('accessory_id', 0)),
            (int) ($request->query->get('mode') ?? $request->request->get('mode', UpdatePositionEvent::POSITION_ABSOLUTE)),
            (int) ($request->query->get('position') ?? $request->request->get('position', 0)),
        );

        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            request: $request,
            event: $event,
            eventName: TheliaEvents::PRODUCT_UPDATE_ACCESSORY_POSITION,
            actionLabel: 'Product accessory reorder',
            successRoute: self::EDIT_ROUTE,
            successParameters: ['product_id' => (int) ($request->query->get('product_id') ?? $request->request->get('product_id', 0)), 'current_tab' => 'related'],
        );
    }

    #[Route('/admin/product/calculate-price', name: 'admin.product.calculate-price', methods: ['GET'])]
    public function calculatePrice(Request $request): JsonResponse
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return new JsonResponse([], Response::HTTP_FORBIDDEN);
        }

        $price = (float) $request->query->get('price', 0);
        $taxRuleId = (int) $request->query->get('tax_rule_id', 0);
        $action = (string) $request->query->get('action', 'untaxed_to_taxed');
        // A tax whose amount is a feature of the product (FeatureFixAmountTaxType) needs it; the rule is the one sent, not the stored one.
        $product = ProductQuery::create()->findPk((int) $request->query->get('product_id', 0));

        $taxRule = \Thelia\Model\TaxRuleQuery::create()->findPk($taxRuleId);
        $country = \Thelia\Model\CountryQuery::create()->findOneByByDefault(1);

        // Refused rather than echoed: the form would write the price in the other field as if converted.
        if ($taxRule === null || $country === null) {
            return new JsonResponse(['error' => 'No tax rule or no default country'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // A tax of a fixed amount follows the currency the price is typed in, as in the shop.
        $calculator = (new \Thelia\Domain\Taxation\TaxEngine\Calculator())
            ->inCurrency(CurrencyQuery::create()->findPk((int) $request->query->get('currency_id', 0)));
        try {
            $product !== null
                ? $calculator->loadTaxRule($taxRule, $country, $product)
                : $calculator->loadTaxRuleWithoutProduct($taxRule, $country);
            $result = match ($action) {
                'taxed_to_untaxed' => $calculator->getUntaxedPrice($price),
                default => $calculator->getTaxedPrice($price),
            };
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'The price could not be converted'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse([
            'price' => $price,
            'tax_rule_id' => $taxRuleId,
            'action' => $action,
            'result' => round((float) $result, 6),
        ]);
    }

    #[Route('/admin/product/calculate-raw-price', name: 'admin.product.calculate-raw-price', methods: ['GET'])]
    public function calculateRawPrice(Request $request): JsonResponse
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return new JsonResponse([], Response::HTTP_FORBIDDEN);
        }

        $price = (float) $request->query->get('price', 0);
        $taxRuleId = (int) $request->query->get('tax_rule_id', 0);

        $taxRule = \Thelia\Model\TaxRuleQuery::create()->findPk($taxRuleId);
        $country = \Thelia\Model\CountryQuery::create()->findOneByByDefault(1);

        $untaxed = $price;
        if ($taxRule !== null && $country !== null) {
            $calculator = (new \Thelia\Domain\Taxation\TaxEngine\Calculator())
                ->inCurrency(CurrencyQuery::create()->findPk((int) $request->query->get('currency_id', 0)));
            try {
                $calculator->loadTaxRuleWithoutProduct($taxRule, $country);
                $untaxed = $calculator->getUntaxedPrice($price);
            } catch (\Throwable) {
                $untaxed = $price;
            }
        }

        return new JsonResponse([
            'price' => $price,
            'tax_rule_id' => $taxRuleId,
            'result' => round((float) $untaxed, 6),
        ]);
    }

    /**
     * The price of a combination brought to its reference unit, while the merchant types:
     * the price excluding taxes of the row is taxed with the rule of the product, as the
     * shop shows it, and the core divides. Values not saved yet, so read from the query.
     * With the minimum, the step and the decimals, also the line shown under the combination.
     */
    #[Route('/admin/product/calculate-reference-price', name: 'admin.product.calculate-reference-price', methods: ['GET'])]
    public function calculateReferencePrice(Request $request): JsonResponse
    {
        if ($this->access->check(self::RESOURCE, [], AccessManager::VIEW) !== null) {
            return new JsonResponse([], Response::HTTP_FORBIDDEN);
        }

        $query = $request->query;

        try {
            $fields = [
                QuantityRuleSubmission::UNIT_QUANTITY => (string) $query->get('unit_quantity', ''),
                QuantityRuleSubmission::REFERENCE_UNIT_QUANTITY => (string) $query->get('reference_unit_quantity', ''),
                QuantityRuleSubmission::UNIT_CODE => (string) $query->get('unit_code', ''),
            ];
            foreach ([QuantityRuleSubmission::MIN_QUANTITY, QuantityRuleSubmission::QUANTITY_STEP, QuantityRuleSubmission::QUANTITY_DECIMALS] as $field) {
                if ($query->has($field)) {
                    $fields[$field] = (string) $query->get($field, '');
                }
            }
            $rule = $this->quantityRules->read($fields);
        } catch (InvalidQuantityRuleException|UnreadableQuantityException|UnknownUnitCodeException $unreadable) {
            return new JsonResponse(['result' => null, 'formatted' => null, 'error' => $unreadable->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // The price field of the row is a number field: the browser posts it with a dot.
        $price = (float) $query->get('price', 0);
        // A tax whose amount is a feature of the product needs it; the rule is the one sent, not the stored one.
        $product = ProductQuery::create()->findPk((int) $query->get('product_id', 0));
        $currency = CurrencyQuery::create()->findPk((int) $query->get('currency_id', 0));
        $referencePrice = $rule !== null && $price > 0
            ? $this->referenceUnitPrices->compute($this->taxedPrice($price, (int) $query->get('tax_rule_id', 0), $product, $currency), $rule)
            : null;

        if ($referencePrice === null) {
            return new JsonResponse(['result' => null, 'formatted' => null, 'line' => null]);
        }

        $currencyCode = $currency?->getCode();

        return new JsonResponse([
            'result' => $referencePrice->price,
            'formatted' => $this->referenceUnitPricePresenter->format($referencePrice, $request->getLocale(), $currencyCode),
            'line' => $this->referencePriceLines->write($rule, $referencePrice, $request->getLocale(), $currencyCode, $query->getBoolean('on_sale')),
        ]);
    }

    /**
     * The line under each combination sold with a unit, written as the preview writes it while the
     * merchant types (calculate-reference-price): shown at once, without a request per combination.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function withReferenceLines(Product $product, array $rows, string $locale, int $currencyId): array
    {
        $currency = CurrencyQuery::create()->findPk($currencyId);
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $saleElements = [];
        foreach ([] === $ids ? [] : ProductSaleElementsQuery::create()->filterById($ids, Criteria::IN)->find() as $saleElement) {
            $saleElements[(int) $saleElement->getId()] = $saleElement;
        }

        foreach ($rows as $index => $row) {
            $rows[$index]['reference_line'] = null;
            $saleElement = $saleElements[(int) $row['id']] ?? null;
            if (null === $saleElement) {
                continue;
            }

            $rule = QuantityRule::fromProductSaleElements($saleElement);
            $onSale = (bool) ($row['onsale'] ?? false) && (float) ($row['sale_price'] ?? 0) > 0;
            $price = (float) ($onSale ? $row['sale_price'] : ($row['price'] ?? 0));
            if (null === $rule->unitCode || $price <= 0) {
                continue;
            }

            $referencePrice = $this->referenceUnitPrices->compute($this->taxedPrice($price, (int) $product->getTaxRuleId(), $product, $currency), $rule);
            if (null !== $referencePrice) {
                $rows[$index]['reference_line'] = $this->referencePriceLines->write($rule, $referencePrice, $locale, $currency?->getCode(), $onSale);
            }
        }

        return $rows;
    }

    /**
     * The price as the shop shows it, taxed in the default country with the features of the
     * product, as the price with taxes of the grid; untaxed when the rule cannot be applied.
     */
    private function taxedPrice(float $price, int $taxRuleId, ?Product $product, ?\Thelia\Model\Currency $currency): float
    {
        $taxRule = \Thelia\Model\TaxRuleQuery::create()->findPk($taxRuleId);
        $country = \Thelia\Model\CountryQuery::create()->findOneByByDefault(1);
        if ($taxRule === null || $country === null) {
            return $price;
        }

        $calculator = (new \Thelia\Domain\Taxation\TaxEngine\Calculator())->inCurrency($currency);
        try {
            $product !== null
                ? $calculator->loadTaxRule($taxRule, $country, $product)
                : $calculator->loadTaxRuleWithoutProduct($taxRule, $country);

            return (float) $calculator->getTaxedPrice($price);
        } catch (\Throwable) {
            return $price;
        }
    }

    #[Route('/admin/product/load-converted-prices', name: 'admin.product.load-converted-prices', methods: ['GET'])]
    public function loadConvertedPrices(Request $request): JsonResponse
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return new JsonResponse([], Response::HTTP_FORBIDDEN);
        }

        $price = (float) $request->query->get('price', 0);
        $defaultCurrencyId = (int) $request->query->get('default_currency_id', 0);

        $base = CurrencyQuery::create()->findPk($defaultCurrencyId)
            ?? CurrencyQuery::create()->findOneByByDefault(1);

        $prices = [];
        foreach (CurrencyQuery::create()->find() as $currency) {
            $rate = (float) $currency->getRate();
            $baseRate = $base ? (float) $base->getRate() : 1.0;
            $converted = $baseRate > 0 ? ($price / $baseRate) * $rate : $price;
            $prices[(int) $currency->getId()] = round($converted, 6);
        }

        return new JsonResponse(['prices' => $prices]);
    }

    #[Route('/admin/product/product-sale-element-visibility', name: 'admin.product.product-sale-element-visibility', methods: ['POST'])]
    public function pseToggleVisibility(Request $request): Response
    {
        $pseId = (int) ($request->query->get('product_sale_element_id') ?? $request->request->get('product_sale_element_id', 0));

        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            request: $request,
            event: new ProductSaleElementToggleVisibilityEvent($pseId),
            eventName: TheliaEvents::PRODUCT_PRODUCT_SALE_ELEMENT_TOGGLE_VISIBILITY,
            actionLabel: 'PSE visibility',
            successRoute: self::EDIT_ROUTE,
            successParameters: ['product_id' => (int) ($request->query->get('product_id') ?? $request->request->get('product_id', 0)), 'current_tab' => 'pse'],
        );
    }

    #[Route('/admin/product/product-sale-element-position', name: 'admin.product.product-sale-element-position', methods: ['POST'])]
    public function psePosition(Request $request, CombinationPositionMover $mover): JsonResponse
    {
        if ($this->access->check(self::RESOURCE, [], AccessManager::UPDATE) !== null) {
            return new JsonResponse(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        // The order of the combinations holds for every sale unit.
        if ($this->restricted->denyIfRestricted(self::RESOURCE, AccessManager::UPDATE) !== null) {
            return new JsonResponse(['error' => 'Restricted to some sale units'], Response::HTTP_FORBIDDEN);
        }

        try {
            $this->tokens->checkToken((string) $request->request->get('_token', ''));
        } catch (TokenAuthenticationException) {
            return new JsonResponse(['error' => 'Invalid token'], Response::HTTP_FORBIDDEN);
        }

        $combination = ProductSaleElementsQuery::create()->findPk(
            (int) ($request->query->get('product_sale_element_id') ?? $request->request->get('product_sale_element_id', 0)),
        );
        if ($combination === null) {
            return new JsonResponse(['error' => 'Unknown combination'], Response::HTTP_NOT_FOUND);
        }

        $position = (int) ($request->query->get('position') ?? $request->request->get('position', 0));
        if (!$mover->move($combination, $position)) {
            return new JsonResponse(['error' => 'The combination was not moved'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['position' => $position]);
    }

    #[Route('/admin/products/attributes/tab', name: 'admin.products.attributes.tab', methods: ['GET'])]
    public function attributesTab(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $productId = (int) ($request->attributes->get('product_id') ?? $request->query->get('product_id', 0));
        $product = ProductQuery::create()->findPk($productId);
        if ($product === null) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        return new Response($this->twig->render(
            '@BackOfficeDefaultTwig/catalog/product/_attributes_tab.html.twig',
            $this->attributesTabContext($product, $request),
        ));
    }

    #[Route('/admin/product/{productId}/set-product-template', name: 'admin.products.set-product-template', methods: ['POST'], requirements: ['productId' => '\d+'])]
    public function setProductTemplate(int $productId, Request $request): Response
    {
        $product = ProductQuery::create()->findPk($productId);
        if ($product === null) {
            return new RedirectResponse($this->urls->generate('admin.products.default'));
        }

        $event = new ProductSetTemplateEvent($product, (int) ($request->query->get('template_id') ?? $request->request->get('template_id', 0)), $this->defaultCurrencyId());

        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            request: $request,
            event: $event,
            eventName: TheliaEvents::PRODUCT_SET_TEMPLATE,
            actionLabel: 'Product template set',
            successRoute: self::EDIT_ROUTE,
            successParameters: ['product_id' => $productId],
        );
    }

    #[Route('/admin/product/{productId}/update-attributes-and-features', name: 'admin.products.update-attributes-and-features', methods: ['POST'], requirements: ['productId' => '\d+'])]
    public function updateAttributesAndFeatures(int $productId, Request $request, EventDispatcherInterface $events): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::UPDATE)) {
            return $denied;
        }

        $this->tokens->checkToken((string) $request->request->get('_token', ''));

        $product = ProductQuery::create()->findPk($productId);
        if ($product !== null) {
            $waitingMessages = $this->saveConfirmation->waitingMessages();
            $this->dispatchFeatureUpdates($product, $request, $events, $this->editLocale->resolveFromRequest($request)->getLocale() ?? $request->getLocale());
            $this->saveConfirmation->confirm($waitingMessages);
        }

        return new RedirectResponse($this->urls->generate(self::EDIT_ROUTE, [
            'product_id' => $productId,
            'current_tab' => 'attributes',
        ]));
    }

    #[Route('/admin/product/{productId}/attribute-values/{attributeId}.{_format}', name: 'admin.product.attribute-values', methods: ['GET'], requirements: ['productId' => '\d+', 'attributeId' => '\d+'])]
    public function attributeValues(int $productId, int $attributeId, string $_format, Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $locale = $request->getLocale();
        $items = [];
        foreach (AttributeAvQuery::create()->filterByAttributeId($attributeId)->orderByPosition()->find() as $av) {
            $items[] = ['id' => (int) $av->getId(), 'title' => $this->lookupTitle(static fn (string $in): string => (string) $av->setLocale($in)->getTitle(), $locale, '#'.$av->getId())];
        }

        return $_format === 'json' ? new JsonResponse($items) : new Response('');
    }

    #[Route('/admin/product/{productId}/add-attribute-value-to-combination/{attributeAvId}/{combination}.{_format}', name: 'admin.product.add-attribute-value-to-combination', methods: ['GET'], requirements: ['productId' => '\d+', 'attributeAvId' => '\d+'])]
    public function addAttributeValueToCombination(int $productId, int $attributeAvId, string $combination, string $_format, Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::UPDATE)) {
            return $denied;
        }

        $combinationIds = $combination !== '' ? array_filter(array_map('intval', explode(',', $combination))) : [];
        $combinationIds[] = $attributeAvId;
        $combinationIds = array_unique($combinationIds);

        $items = [];
        foreach (AttributeAvQuery::create()->filterById($combinationIds, Criteria::IN)->find() as $av) {
            $items[] = ['id' => (int) $av->getId(), 'title' => $this->lookupTitle(static fn (string $in): string => (string) $av->setLocale($in)->getTitle(), $request->getLocale(), '#'.$av->getId())];
        }

        return $_format === 'json' ? new JsonResponse(['combination' => implode(',', $combinationIds), 'attributes' => $items]) : new Response('');
    }

    #[Route('/admin/product/combination/add', name: 'admin.product.combination.add', methods: ['POST'])]
    public function combinationAdd(Request $request): Response
    {
        // What these write holds for every sale unit.
        if ($denied = $this->restricted->denyIfRestricted(self::RESOURCE, AccessManager::UPDATE)) {
            return $denied;
        }

        $product = ProductQuery::create()->findPk((int) ($request->query->get('product_id') ?? $request->request->get('product_id', 0)));
        if ($product === null) {
            return new RedirectResponse($this->urls->generate('admin.products.default'));
        }

        $combination = (string) ($request->query->get('combination_attributes') ?? $request->request->get('combination_attributes', ''));
        $attributeAvList = $combination !== '' ? array_filter(array_map('intval', explode(',', $combination))) : [];
        $event = new ProductSaleElementCreateEvent($product, $attributeAvList, $this->defaultCurrencyId());

        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            request: $request,
            event: $event,
            eventName: TheliaEvents::PRODUCT_ADD_PRODUCT_SALE_ELEMENT,
            actionLabel: 'PSE created',
            successRoute: self::EDIT_ROUTE,
            successParameters: ['product_id' => (int) $product->getId(), 'current_tab' => 'pse'],
        );
    }

    #[Route('/admin/product/combination/toggle-visibility/{pse_id}', name: 'admin.product.combination.toggle-visibility', methods: ['POST'], requirements: ['pse_id' => '\d+'])]
    public function combinationToggleVisibility(int $pse_id, Request $request): Response
    {
        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            request: $request,
            event: new ProductSaleElementToggleVisibilityEvent($pse_id),
            eventName: TheliaEvents::PRODUCT_PRODUCT_SALE_ELEMENT_TOGGLE_VISIBILITY,
            actionLabel: 'PSE visibility toggled',
            successRoute: self::EDIT_ROUTE,
            successParameters: ['product_id' => (int) ($request->query->get('product_id') ?? $request->request->get('product_id', 0)), 'current_tab' => 'pse'],
        );
    }

    #[Route('/admin/product/combination/delete', name: 'admin.product.combination.delete', methods: ['POST'])]
    public function combinationDelete(Request $request): Response
    {
        // What these write holds for every sale unit.
        if ($denied = $this->restricted->denyIfRestricted(self::RESOURCE, AccessManager::UPDATE)) {
            return $denied;
        }

        $event = new ProductSaleElementDeleteEvent(
            (int) ($request->query->get('product_sale_element_id') ?? $request->request->get('product_sale_element_id', 0)),
            $this->defaultCurrencyId(),
        );

        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            request: $request,
            event: $event,
            eventName: TheliaEvents::PRODUCT_DELETE_PRODUCT_SALE_ELEMENT,
            actionLabel: 'PSE deleted',
            successRoute: self::EDIT_ROUTE,
            successParameters: ['product_id' => (int) ($request->query->get('product_id') ?? $request->request->get('product_id', 0)), 'current_tab' => 'pse'],
        );
    }

    #[Route('/admin/product/combinations/update', name: 'admin.product.combination.update', methods: ['POST'])]
    public function combinationUpdate(Request $request, EventDispatcherInterface $events): Response
    {
        if ($denied = $this->denyGridWrite($request)) {
            return $denied;
        }

        $product = ProductQuery::create()->findPk((int) $request->request->get('product_id', 0));
        if ($product === null) {
            return new RedirectResponse($this->urls->generate('admin.products.default'));
        }

        return $this->saveGrid($request, $events, $product);
    }

    /**
     * @deprecated since 2.0, post the fields of the grid to admin.product.combination.update
     */
    #[Route('/admin/product/default-price/update', name: 'admin.product.combination.defaut-price.update', methods: ['POST'])]
    public function combinationDefaultPriceUpdate(Request $request, EventDispatcherInterface $events): Response
    {
        if ($denied = $this->denyGridWrite($request)) {
            return $denied;
        }

        $form = $request->request;
        $product = ProductQuery::create()->findPk((int) $form->get('product_id', 0));
        if ($product === null) {
            return new RedirectResponse($this->urls->generate('admin.products.default'));
        }

        $pseId = (int) $form->get('product_sale_element_id', 0);
        if ($pseId <= 0) {
            return new RedirectResponse($this->urls->generate(self::EDIT_ROUTE, ['product_id' => $product->getId(), 'current_tab' => 'pse']));
        }

        // The flat fields of the former form become the one line of the grid, then saved like it.
        $posted = $form->all();
        $line = [
            '_token' => $posted['_token'],
            'currency' => $posted['currency'] ?? $this->defaultCurrencyId(),
            'tax_rule' => $posted['tax_rule'] ?? $product->getTaxRuleId(),
            'use_exchange_rate' => $posted['use_exchange_rate'] ?? 0,
            'default_pse' => $pseId,
            'product_sale_element_id' => [$pseId],
        ];
        foreach (['reference', 'price', 'sale_price', 'weight', 'quantity', 'ean_code', 'mpn', 'manufacturer_brand_id', 'onsale', 'isnew', 'out_of_stock_policy', 'preorder_limit', 'restock_date', 'low_stock_threshold', 'min_quantity', 'quantity_step', 'quantity_decimals', 'unit_quantity', 'reference_unit_quantity', 'unit_code'] as $field) {
            if (\array_key_exists($field, $posted)) {
                $line[$field] = [$pseId => $posted[$field]];
            }
        }

        return $this->saveGrid($request->duplicate(request: $line), $events, $product);
    }

    /**
     * @deprecated since 2.0, the bulk edit of the grid fills the quantities of the ticked combinations
     */
    #[Route('/admin/product/combinations/quantity-rules/add-to-all', name: 'admin.product.combination.quantity-rules.add-to-all', methods: ['POST'])]
    public function applyQuantityRulesToAll(Request $request, EventDispatcherInterface $events): Response
    {
        if ($denied = $this->denyGridWrite($request)) {
            return $denied;
        }

        $form = $request->request;
        $product = ProductQuery::create()->findPk((int) $form->get('product_id', 0));
        if ($product === null) {
            return new RedirectResponse($this->urls->generate('admin.products.default'));
        }

        $sourceId = (int) $form->get('quantity_rules_source', 0);
        $source = ProductSaleElementsQuery::create()->filterByProductId((int) $product->getId())->filterById($sourceId)->findOne();
        if ($source === null) {
            return new RedirectResponse($this->urls->generate(self::EDIT_ROUTE, ['product_id' => $product->getId(), 'current_tab' => 'pse']));
        }

        try {
            $rule = $this->quantityRules->fromGrid($form, $sourceId) ?? QuantityRule::fromProductSaleElements($source);
        } catch (InvalidQuantityRuleException|UnreadableQuantityException|UnknownUnitCodeException $refusal) {
            // Nothing is saved: the rules to spread are the very ones refused.
            $this->identifierNotices->refusedRow((string) $source->getRef(), $refusal);

            return new RedirectResponse($this->urls->generate(self::EDIT_ROUTE, ['product_id' => $product->getId(), 'current_tab' => 'pse']));
        }

        return $this->saveGrid($request, $events, $product, $rule);
    }

    /**
     * The grid writes what holds for every sale unit, with the right to update products,
     * and only with the token of the page, read from the body.
     */
    private function denyGridWrite(Request $request): ?Response
    {
        if ($denied = $this->restricted->denyIfRestricted(self::RESOURCE, AccessManager::UPDATE)) {
            return $denied;
        }

        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::UPDATE)) {
            return $denied;
        }

        $this->tokens->checkToken((string) $request->request->get('_token', ''));

        return null;
    }

    /**
     * @return array<int, true> the ids of the combinations of the product, read without loading them
     */
    private function combinationIdsOf(Product $product): array
    {
        $ids = [];
        foreach (ProductSaleElementsQuery::create()->filterByProductId((int) $product->getId())->select('Id')->find() as $id) {
            $ids[(int) $id] = true;
        }

        return $ids;
    }

    private function saveGrid(Request $request, EventDispatcherInterface $events, Product $product, ?QuantityRule $ruleForEveryRow = null): Response
    {
        $form = $request->request;
        $productId = (int) $product->getId();

        // A copy of the grid made before its fields were named by their combination posts them by
        // place (quantity[]): read by id, each one would be missing, and the stock, the weight and
        // the codes would be written empty. Nothing is saved, the tax rule included, and the page says why.
        if ($this->postsGridFieldsByPlace($form)) {
            $this->noticeGridPostedByPlace($request);

            return new RedirectResponse($this->urls->generate(self::EDIT_ROUTE, ['product_id' => $productId, 'current_tab' => 'pse']));
        }

        $waitingMessages = $this->saveConfirmation->waitingMessages();

        // The grid saves in the currency it displays, and sends it in a hidden field.
        $currency = (int) $form->get('currency', 0);
        if ($currency <= 0) {
            $currency = $this->defaultCurrencyId();
        }
        $taxRule = (int) $form->get('tax_rule', (int) $product->getTaxRuleId());
        // The tax rule belongs to the product, not to a row: saved here, it is kept even
        // when every row is left unpriced and the grid dispatches no update at all.
        if ($taxRule > 0 && $taxRule !== (int) $product->getTaxRuleId()) {
            $product->setTaxRuleId($taxRule)->save();
        }
        $useExchangeRate = (int) $form->get('use_exchange_rate', 0);
        $defaultPse = (int) $form->get('default_pse', 0);

        // Every field is named by its combination (price[12]): the order of the lines does not matter.
        $ids = array_values($form->all('product_sale_element_id'));
        $refs = $form->all('reference');
        $prices = $form->all('price');
        $weights = $form->all('weight');
        $quantities = $form->all('quantity');
        $salePrices = $form->all('sale_price');
        $eans = $form->all('ean_code');
        // An older copy of _combination_more_fields or _combination_stock_fields posts its fields by place (mpn[]):
        // a list, never keyed by an id. They are read by place, see onLineOf().
        $mpns = $form->all('mpn');
        $manufacturerBrands = $form->all('manufacturer_brand_id');
        $onsale = $form->all('onsale');
        $isnew = $form->all('isnew');
        // A grid copy made before the visibility boxes existed sends no marker: leave the visibility as it is.
        $visible = $form->all('visible');
        $sendsVisibility = $form->has('visible_sent');
        $outOfStockPolicies = $form->all('out_of_stock_policy');
        $preorderLimits = $form->all('preorder_limit');
        $restockDates = $form->all('restock_date');
        $lowStockThresholds = $form->all('low_stock_threshold');
        // The purchase price is written only by an administrator with the update right on the purchase prices.
        $purchasePrices = $this->access->canUpdate(MarginScreens::RESOURCE) ? $form->all('purchase_price') : [];
        $combinationIds = $this->combinationIdsOf($product);
        $saved = [];
        // The box is ticked when the page was drawn with every combination following the rate. Left as
        // it was, each combination keeps its own setting: a price typed there detaches that one only.
        $rateCurrency = $currency === $this->defaultCurrencyId() ? null : CurrencyQuery::create()->findPk($currency);
        $rateBoxUntouched = null !== $rateCurrency
            && (bool) $useExchangeRate === $this->exchangeRate->allFollow(array_keys($combinationIds), $currency);

        $unpriced = [];
        $invalidStockSettings = [];
        foreach ($ids as $place => $rawId) {
            $pseId = (int) $rawId;
            // An id the page did not render for this product is not written through it.
            if (!isset($combinationIds[$pseId])) {
                continue;
            }

            $reference = $refs[$pseId] ?? null;

            // A setting that is not valid costs its own row only, like a missing price.
            $stockSettings = StockSettingsSubmission::fromInput(
                self::onLineOf($outOfStockPolicies, $place, $pseId),
                self::onLineOf($preorderLimits, $place, $pseId),
                self::onLineOf($restockDates, $place, $pseId),
                self::onLineOf($lowStockThresholds, $place, $pseId),
                self::onLineOf($purchasePrices, $place, $pseId),
            );
            if (!$stockSettings->isValid()) {
                $invalidStockSettings[] = $this->referenceOf($reference, $pseId);
                continue;
            }

            if (!self::mayBeOrderedFromSupplier(self::onLineOf($outOfStockPolicies, $place, $pseId), $pseId)) {
                $this->identifierNotices->refusedOrderingWithoutSupplier($this->referenceOf($reference, $pseId));
                continue;
            }

            $storedPrice = $this->storedPrice($pseId, $currency);
            // A combination without any price, sent with an empty one, is left as it
            // is: the other combinations of the grid are saved, and the notice names it.
            if ($this->savesAFreePrice($prices[$pseId] ?? null, $storedPrice)) {
                $unpriced[] = $this->referenceOf($reference, $pseId);
                continue;
            }

            // Rules the core cannot accept cost their own row only, like a refused code.
            try {
                $quantityRule = $ruleForEveryRow ?? $this->quantityRules->fromGrid($form, $pseId);
            } catch (InvalidQuantityRuleException|UnreadableQuantityException|UnknownUnitCodeException $refusal) {
                $this->identifierNotices->refusedRow($this->referenceOf($reference, $pseId), $refusal);
                continue;
            }

            $mpn = self::onLineOf($mpns, $place, $pseId);
            $manufacturerBrand = self::onLineOf($manufacturerBrands, $place, $pseId);

            $event = new ProductSaleElementUpdateEvent($product, $pseId);
            $event
                ->setReference((string) ($this->postedOrStored($refs, $pseId, static fn (ProductSaleElements $stored): ?string => $stored->getRef()) ?? ''))
                ->setPrice($this->submittedOrStored($prices[$pseId] ?? null, $storedPrice?->getPrice()))
                ->setCurrencyId($currency)
                ->setWeight((float) ($this->postedOrStored($weights, $pseId, static fn (ProductSaleElements $stored): float => (float) $stored->getWeight()) ?? 0))
                ->setQuantity((float) ($this->postedOrStored($quantities, $pseId, static fn (ProductSaleElements $stored): float => (float) $stored->getQuantity()) ?? 0))
                ->setSalePrice($this->submittedOrStored($salePrices[$pseId] ?? null, $storedPrice?->getPromoPrice()))
                ->setOnsale(isset($onsale[$pseId]) ? 1 : 0)
                ->setIsnew(isset($isnew[$pseId]) ? 1 : 0)
                ->setIsdefault($defaultPse === $pseId)
                ->setEanCode((string) ($this->postedOrStored($eans, $pseId, static fn (ProductSaleElements $stored): ?string => $stored->getEanCode()) ?? ''))
                ->setMpn($mpn !== null ? (string) $mpn : null)
                ->setManufacturerBrandId($manufacturerBrand !== null ? (int) $manufacturerBrand : null)
                ->setQuantityRule($quantityRule)
                ->setTaxRuleId($taxRule)
                ->setFromDefaultCurrency($rateBoxUntouched
                    ? (int) $this->exchangeRate->kept(ProductSaleElementsQuery::create()->findPk($pseId), $rateCurrency, $prices[$pseId] ?? null, $salePrices[$pseId] ?? null)
                    : $useExchangeRate);
            $stockSettings->applyTo($event);

            // A refused code costs its own row only: the other combinations of the grid
            // are saved, and the refusal says which one and why.
            try {
                $events->dispatch($event, TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
                if ($sendsVisibility) {
                    $this->showOrHide($productId, $pseId, isset($visible[$pseId]), $events);
                }
                $saved[] = $pseId;
            } catch (InvalidGtinException|InvalidMpnException $refusal) {
                $this->identifierNotices->refused($refusal);
            } catch (QuantityRefusedException|UnreadableQuantityException $refusal) {
                // A stock with more decimals than the combination is now sold with.
                $this->identifierNotices->refusedRow($this->referenceOf($reference, $pseId), $refusal);
            } catch (\InvalidArgumentException $refusal) {
                // Any other setting the core refuses (a mode it cannot apply, a negative limit): this row only.
                $this->identifierNotices->refusedRow($this->referenceOf($reference, $pseId), $refusal);
            }
        }

        $this->identifierNotices->reportSharedCodes($saved);
        $this->noticeUnpricedCombinations($request, $unpriced);
        $this->noticePricesBelowCost($request, $saved, $currency === $this->defaultCurrencyId());
        $this->noticeInvalidStockSettings($request, $invalidStockSettings);
        $this->saveConfirmation->confirm($waitingMessages);

        // Saving the product sheet leaves a line in the administration log; so does saving its grid.
        if ([] !== $saved) {
            $this->adminLogger->log(self::RESOURCE, AccessManager::UPDATE, \sprintf('Product %s (ID %d) combinations modified', (string) $product->getRef(), $productId), $productId);
        }

        return new RedirectResponse($this->urls->generate(self::EDIT_ROUTE, ['product_id' => $productId, 'current_tab' => 'pse']));
    }

    /** The update event carries no visibility, hence the visibility event, fired only on a change. */
    private function showOrHide(int $productId, int $pseId, bool $visible, EventDispatcherInterface $events): void
    {
        $combination = ProductSaleElementsQuery::create()->filterByProductId($productId)->findPk($pseId);
        if ($combination === null || (bool) $combination->getVisible() === $visible) {
            return;
        }

        $events->dispatch(new ProductSaleElementToggleVisibilityEvent($pseId), TheliaEvents::PRODUCT_PRODUCT_SALE_ELEMENT_TOGGLE_VISIBILITY);
    }

    #[Route('/admin/products/combinations/tab', name: 'admin.product.combinations.tab', methods: ['GET'])]
    public function combinationsTab(Request $request): Response
    {
        $productId = (int) ($request->attributes->get('product_id') ?? $request->query->get('product_id', 0));
        $product = ProductQuery::create()->findPk($productId);
        if ($product === null) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $currencyId = (int) ($request->attributes->get('currency_id') ?? $request->query->get('currency_id', 0));
        $context = $this->combinationsTabContextBuilder->build($product, $currencyId > 0 ? $currencyId : null, $request->getLocale());
        $context['pse_rows'] = $this->withReferenceLines($product, $context['pse_rows'], $request->getLocale(), $context['currency']['id']);
        if (null !== $context['default_pse']) {
            $context['default_pse'] = $this->withReferenceLines($product, [$context['default_pse']], $request->getLocale(), $context['currency']['id'])[0];
        }

        // The tab is a sub-request: the sale unit picked on the product sheet is in the
        // query of the page itself.
        $saleUnitId = (int) ($request->query->get('sale_unit_id') ?? $this->requestStack->getMainRequest()?->query->get('sale_unit_id', 0));
        $context['sale_unit_values'] = $this->access->canView(AdminResources::SALE_UNIT)
            ? $this->saleUnitValuesContextBuilder->build(
                $context['pse_rows'],
                $context['currency']['id'],
                $saleUnitId > 0 ? $saleUnitId : null,
                $request->getLocale(),
            )
            : null;
        $context['group_prices'] = $this->access->canView(AdminResources::CUSTOMER_GROUP)
            ? $this->groupPricesContextBuilder->build($context['pse_rows'], $context['currency']['id'], $request->getLocale())
            : null;
        // The purchase price of each combination, in the fold of its line: shown with the right on the
        // purchase prices, written with its update right, as on the suppliers tab.
        $context['purchase_price_supported'] = $context['purchase_price_supported'] && $this->access->canView(MarginScreens::RESOURCE);
        $context['purchase_price_editable'] = $context['purchase_price_supported'] && $this->access->canUpdate(MarginScreens::RESOURCE);
        // Shown beside the prices for an administrator who may see the purchase prices, null otherwise.
        $context['combination_margins'] = $this->margins->ofCombinations(
            [...$context['pse_rows'], ...(null !== $context['default_pse'] ? [$context['default_pse']] : [])],
            $context['currency']['is_default'],
            1 === $product->getIsBundle() ? (int) $product->getId() : null,
        );
        // The grid prices every sale unit at once: it is read-only for a restricted administrator.
        $context['other_prices_tab'] = (string) ($request->query->get('other_prices_tab') ?? $this->requestStack->getMainRequest()?->query->get('other_prices_tab', ''));
        $context['group_prices_can_edit'] = !$this->restricted->isRestricted()
            && $this->access->can(AdminResources::CUSTOMER_GROUP, AccessManager::UPDATE)
            && $this->access->can(self::RESOURCE, AccessManager::UPDATE);

        return new Response($this->twig->render(
            '@BackOfficeDefaultTwig/catalog/product/_combinations_tab.html.twig',
            $context,
        ));
    }

    #[Route('/admin/product/combination/build', name: 'admin.product.combination.build', methods: ['POST'])]
    public function combinationBuild(Request $request): Response
    {
        // What these write holds for every sale unit.
        if ($denied = $this->restricted->denyIfRestricted(self::RESOURCE, AccessManager::UPDATE)) {
            return $denied;
        }

        $product = ProductQuery::create()->findPk((int) ($request->query->get('product_id') ?? $request->request->get('product_id', 0)));
        if ($product === null) {
            return new RedirectResponse($this->urls->generate('admin.products.default'));
        }

        $combinations = $this->expandCombinations((array) $request->request->all('attribute_av'));
        $reference = trim((string) $request->request->get('reference', ''));
        $event = new ProductCombinationGenerationEvent($product, $this->defaultCurrencyId(), $combinations);
        $event
            ->setReference($reference !== '' ? $reference : (string) $product->getRef())
            ->setPrice((float) $request->request->get('price', 0))
            ->setWeight((float) $request->request->get('weight', 0))
            ->setQuantity((float) $request->request->get('quantity', 0))
            ->setSalePrice((float) $request->request->get('sale_price', 0))
            ->setOnsale((bool) $request->request->get('onsale', false))
            ->setIsnew((bool) $request->request->get('isnew', false))
            ->setEanCode((string) $request->request->get('ean_code', ''));

        return $this->action->tokenAction(
            resource: self::RESOURCE,
            access: AccessManager::UPDATE,
            request: $request,
            event: $event,
            eventName: TheliaEvents::PRODUCT_COMBINATION_GENERATION,
            actionLabel: 'PSE combinations built',
            successRoute: self::EDIT_ROUTE,
            successParameters: ['product_id' => (int) $product->getId(), 'current_tab' => 'pse'],
        );
    }

    /**
     * Group `attribute_av` tokens (`attrId:avId`) by attribute, then build the cartesian
     * product so each output entry lists one AttributeAv id per chosen attribute.
     *
     * @param list<string> $tokens
     *
     * @return list<list<int>>
     */
    private function expandCombinations(array $tokens): array
    {
        $grouped = [];
        foreach ($tokens as $token) {
            if (!str_contains($token, ':')) {
                continue;
            }
            [$attributeId, $avId] = explode(':', $token, 2);
            $attributeId = (int) $attributeId;
            $avId = (int) $avId;
            if ($attributeId <= 0 || $avId <= 0) {
                continue;
            }
            $grouped[$attributeId][] = $avId;
        }

        if ($grouped === []) {
            return [];
        }

        $combinations = [[]];
        foreach ($grouped as $avIds) {
            $next = [];
            foreach ($combinations as $partial) {
                foreach ($avIds as $avId) {
                    $next[] = [...$partial, $avId];
                }
            }
            $combinations = $next;
        }

        return $combinations;
    }

    /**
     * Attaches a medium of the product to one of its combinations, or detaches it.
     *
     * Every medium is looked up inside the product of the combination: an id that
     * belongs to another product is not found here, so a crafted call cannot hang
     * the images, documents or videos of one product onto the combination of
     * another.
     */
    #[Route('/admin/product_sale_elements/{pseId}/{type}/{typeId}', name: 'admin.product_sale_elements.document_image_assoc', methods: ['POST'], requirements: ['pseId' => '\d+', 'typeId' => '\d+', 'type' => 'image|document|virtual|video'])]
    public function pseDocumentImageAssoc(int $pseId, string $type, int $typeId, Request $request): JsonResponse
    {
        if ($this->access->check(self::RESOURCE, [], AccessManager::UPDATE)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        $this->tokens->checkToken((string) $request->request->get('_token', ''));

        $pse = ProductSaleElementsQuery::create()->findPk($pseId);
        if ($pse === null) {
            return new JsonResponse(['error' => 'pse not found'], Response::HTTP_NOT_FOUND);
        }

        $productId = (int) $pse->getProductId();

        $response = [
            'product_sale_elements_id' => $pseId,
            'type' => $type,
            'type_id' => $typeId,
        ];

        if ($type === 'image') {
            if (ProductImageQuery::create()->filterByProductId($productId)->filterById($typeId)->findOne() === null) {
                return new JsonResponse(['error' => 'image not found'], Response::HTTP_NOT_FOUND);
            }

            $assoc = ProductSaleElementsProductImageQuery::create()
                ->filterByProductSaleElementsId($pseId)
                ->findOneByProductImageId($typeId);

            if ($assoc === null) {
                $assoc = new ProductSaleElementsProductImage();
                $assoc->setProductSaleElementsId($pseId)->setProductImageId($typeId)->save();
                $response['is_associated'] = 1;
            } else {
                $assoc->delete();
                $response['is_associated'] = 0;
            }
            $response['product_image_id'] = $typeId;
        } elseif ($type === 'document') {
            if (ProductDocumentQuery::create()->filterByProductId($productId)->filterById($typeId)->findOne() === null) {
                return new JsonResponse(['error' => 'document not found'], Response::HTTP_NOT_FOUND);
            }

            $assoc = ProductSaleElementsProductDocumentQuery::create()
                ->filterByProductSaleElementsId($pseId)
                ->findOneByProductDocumentId($typeId);

            if ($assoc === null) {
                $assoc = new ProductSaleElementsProductDocument();
                $assoc->setProductSaleElementsId($pseId)->setProductDocumentId($typeId)->save();
                $response['is_associated'] = 1;
            } else {
                $assoc->delete();
                $response['is_associated'] = 0;
            }
            $response['product_document_id'] = $typeId;
        } elseif ($type === 'video') {
            if (ProductVideoQuery::create()->filterByProductId($productId)->filterById($typeId)->findOne() === null) {
                return new JsonResponse(['error' => 'video not found'], Response::HTTP_NOT_FOUND);
            }

            $assoc = ProductSaleElementsProductVideoQuery::create()
                ->filterByProductSaleElementsId($pseId)
                ->findOneByProductVideoId($typeId);

            if ($assoc === null) {
                $assoc = new ProductSaleElementsProductVideo();
                $assoc->setProductSaleElementsId($pseId)->setProductVideoId($typeId)->save();
                $response['is_associated'] = 1;
            } else {
                $assoc->delete();
                $response['is_associated'] = 0;
            }
            $response['product_video_id'] = $typeId;
        } elseif ($type === 'virtual') {
            if (ProductDocumentQuery::create()->findPk($typeId) === null) {
                return new JsonResponse(['error' => 'document not found'], Response::HTTP_NOT_FOUND);
            }

            if ($pse->getVirtualDocument()?->getId() === $typeId) {
                $pse->setVirtualDocument(null);
                $response['is_associated'] = 0;
            } else {
                $pse->setVirtualDocument($typeId);
                $response['is_associated'] = 1;
            }
            $response['product_document_id'] = $typeId;
        } else {
            return new JsonResponse(['error' => 'unsupported type for this endpoint'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($response);
    }

    #[Route('/admin/product_sale_elements/ajax/{type}/{id}', name: 'admin.product_sale_elements.document_image_assoc.get_assoc', methods: ['GET'], requirements: ['id' => '\d+', 'type' => 'image|document|virtual|video'])]
    public function pseDocumentImageAssocGet(string $type, int $id): JsonResponse
    {
        if ($this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        $pse = ProductSaleElementsQuery::create()->findPk($id);
        if ($pse === null) {
            return new JsonResponse(['error' => 'pse not found'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse([
            'type' => $type,
            'pse_id' => $id,
            'items' => match ($type) {
                'image' => $this->pseImageItems($pse),
                'document' => $this->pseDocumentItems($pse),
                'virtual' => $this->pseVirtualDocumentItems($pse),
                'video' => $this->pseVideoItems($pse),
                default => [],
            },
        ]);
    }

    /**
     * @return list<array{id: int, title: string, url: string, filename: string, is_associated: bool}>
     */
    private function pseImageItems(ProductSaleElements $pse): array
    {
        $locale = $this->defaultLocale();
        $images = ProductImageQuery::create()
            ->filterByProductId((int) $pse->getProductId())
            ->orderByPosition()
            ->find();

        $assoc = ProductSaleElementsProductImageQuery::create()
            ->filterByProductSaleElementsId((int) $pse->getId())
            ->find();
        $assocIds = [];
        foreach ($assoc as $a) {
            $assocIds[(int) $a->getProductImageId()] = true;
        }

        $items = [];
        foreach ($images as $image) {
            $image->setLocale($locale);
            $items[] = [
                'id' => (int) $image->getId(),
                'title' => (string) $image->getTitle(),
                'url' => $this->processedImageUrl($image),
                'filename' => (string) $image->getFile(),
                'is_associated' => isset($assocIds[(int) $image->getId()]),
            ];
        }

        return $items;
    }

    /**
     * @return list<array{id: int, title: string, url: string, filename: string, is_associated: bool}>
     */
    private function pseVideoItems(ProductSaleElements $pse): array
    {
        $videos = ProductVideoQuery::create()
            ->filterByProductId((int) $pse->getProductId())
            ->orderByPosition()
            ->find();

        $assocIds = [];
        foreach (ProductSaleElementsProductVideoQuery::create()->filterByProductSaleElementsId((int) $pse->getId())->find() as $assoc) {
            $assocIds[(int) $assoc->getProductVideoId()] = true;
        }

        $locale = $this->defaultLocale();

        $items = [];
        foreach ($videos as $video) {
            $video->setLocale($locale);
            $items[] = [
                'id' => (int) $video->getId(),
                'title' => (string) $video->getTitle(),
                // The thumbnail is what a video shows: the address it plays from never
                // reaches this payload, and never reaches the picker.
                'url' => $this->videoPresenter->thumbnailUrl($video),
                'filename' => (string) $video->getProvider(),
                'is_associated' => isset($assocIds[(int) $video->getId()]),
            ];
        }

        return $items;
    }

    private function processedImageUrl(ProductImage $image): string
    {
        $sourcePath = $image->getUploadDir().\DIRECTORY_SEPARATOR.$image->getFile();
        $event = new ImageEvent();
        $event->setSourceFilepath($sourcePath);
        $event->setCacheSubdirectory('product');
        $event->setWidth(self::PSE_THUMBNAIL_WIDTH);
        $event->setHeight(self::PSE_THUMBNAIL_HEIGHT);
        $event->setResizeMode((string) ImageAction::EXACT_RATIO_WITH_BORDERS);

        try {
            $this->imageEvents->dispatch($event, TheliaEvents::IMAGE_PROCESS);
        } catch (\Throwable) {
            return '';
        }

        return (string) $event->getFileUrl();
    }

    /**
     * @return list<array{id: int, title: string, url: string, filename: string, is_associated: bool}>
     */
    private function pseDocumentItems(ProductSaleElements $pse): array
    {
        $documents = ProductDocumentQuery::create()
            ->filterByProductId((int) $pse->getProductId())
            ->orderByPosition()
            ->find();

        $assoc = ProductSaleElementsProductDocumentQuery::create()
            ->filterByProductSaleElementsId((int) $pse->getId())
            ->find();
        $assocIds = [];
        foreach ($assoc as $a) {
            $assocIds[(int) $a->getProductDocumentId()] = true;
        }

        $locale = $this->defaultLocale();

        $items = [];
        foreach ($documents as $document) {
            $document->setLocale($locale);
            $items[] = $this->documentItem($document, isset($assocIds[(int) $document->getId()]));
        }

        return $items;
    }

    /**
     * Downloadable file of a sale element. The association lives in
     * product_sale_elements_virtual_document, not in the product_sale_elements_product_document
     * join table the documents picker uses, and it holds a single document: the toggle endpoint
     * writes exactly that storage.
     *
     * @return list<array{id: int, title: string, url: string, filename: string, is_associated: bool}>
     */
    private function pseVirtualDocumentItems(ProductSaleElements $pse): array
    {
        // Only documents hidden from the front office can be sold: a visible one is freely downloadable.
        $documents = ProductDocumentQuery::create()
            ->filterByProductId((int) $pse->getProductId())
            ->filterByVisible(0)
            ->orderByPosition()
            ->find();

        $virtualDocumentId = $pse->getVirtualDocument()?->getId();

        $locale = $this->defaultLocale();

        $items = [];
        foreach ($documents as $document) {
            $document->setLocale($locale);
            $items[] = $this->documentItem($document, (int) $document->getId() === $virtualDocumentId);
        }

        return $items;
    }

    /**
     * @return array{id: int, title: string, url: string, filename: string, is_associated: bool}
     */
    private function documentItem(ProductDocument $document, bool $isAssociated): array
    {
        return [
            'id' => (int) $document->getId(),
            'title' => (string) $document->getTitle(),
            'url' => (string) $document->getFile(),
            'filename' => (string) $document->getFile(),
            'is_associated' => $isAssociated,
        ];
    }

    #[Route('/admin/product/virtual-documents/{productId}/{pseId}', name: 'admin.product.virtual_documents', methods: ['GET'], requirements: ['productId' => '\d+', 'pseId' => '\d+'])]
    public function virtualDocuments(int $productId, int $pseId): JsonResponse
    {
        if ($this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        $selectedId = ProductSaleElementsQuery::create()->findPk($pseId)?->getVirtualDocument()?->getId();

        $documents = ProductDocumentQuery::create()
            ->filterByProductId($productId)
            ->filterByVisible(0)
            ->orderByPosition()
            ->find();

        $results = [];
        foreach ($documents as $document) {
            $results[] = [
                'id' => (int) $document->getId(),
                'title' => (string) $document->getTitle(),
                'file' => (string) $document->getFile(),
                'selected' => ((int) $document->getId() === $selectedId),
            ];
        }

        return new JsonResponse($results);
    }

    /**
     * The title of a lookup row in the language of the interface, else in the default language of
     * the shop, else the code of the row: never an empty option.
     *
     * @param \Closure(string): string $titleIn
     */
    private function lookupTitle(\Closure $titleIn, string $locale, string $code): string
    {
        $title = trim($titleIn($locale));
        $default = $this->defaultLocale();
        if ($title === '' && $default !== $locale) {
            $title = trim($titleIn($default));
        }

        return $title !== '' ? $title : $code;
    }

    private function defaultLocale(): string
    {
        $defaultLang = LangQuery::create()->findOneByByDefault(1);

        return $defaultLang?->getLocale() ?? 'en_US';
    }

    /**
     * The edit locale of the product sheet the search comes from, so a suggestion
     * reads like the rows of the block it is added to.
     */
    private function associationSearchLocale(Request $request): string
    {
        $locale = (string) $request->query->get('locale', '');

        if ('' !== $locale && null !== LangQuery::create()->findOneByLocale($locale)) {
            return $locale;
        }

        return $this->defaultLocale();
    }

    private function defaultCurrencyId(): int
    {
        $defaultCurrency = CurrencyQuery::create()->findOneByByDefault(1);

        return (int) ($defaultCurrency?->getId() ?? 1);
    }

    private function storedPrice(int $pseId, int $currencyId): ?ProductPrice
    {
        return ProductPriceQuery::create()
            ->filterByProductSaleElementsId($pseId)
            ->filterByCurrencyId($currencyId)
            ->findOne();
    }

    /**
     * A combination with no stored price, saved with its price left empty. The
     * update of the core always writes a price row, so it would be saved at 0
     * and sold for free.
     */
    private function savesAFreePrice(mixed $submittedPrice, ?ProductPrice $storedPrice): bool
    {
        if ($storedPrice !== null) {
            return false;
        }

        return !\is_scalar($submittedPrice) || trim((string) $submittedPrice) === '';
    }

    /**
     * The value posted for a combination; a forged array in its place keeps the stored one rather
     * than writing "Array" or 1.0. Null when nothing is posted for it, as before.
     *
     * @param array<mixed>                                       $posted
     * @param \Closure(ProductSaleElements): (string|float|null) $stored
     */
    private function postedOrStored(array $posted, int $pseId, \Closure $stored): string|float|int|bool|null
    {
        $value = $posted[$pseId] ?? null;
        if (null === $value || \is_scalar($value)) {
            return $value;
        }

        $saleElement = ProductSaleElementsQuery::create()->findPk($pseId);

        return null === $saleElement ? null : $stored($saleElement);
    }

    /**
     * An amount left empty keeps the stored one: a price of 0 is saved only when
     * 0 is typed.
     */
    private function submittedOrStored(mixed $submittedAmount, mixed $storedAmount): float
    {
        if (\is_scalar($submittedAmount) && trim((string) $submittedAmount) !== '') {
            return (float) $submittedAmount;
        }

        return (float) ($storedAmount ?? 0);
    }

    private function referenceOf(mixed $submittedReference, int $pseId): string
    {
        $reference = \is_scalar($submittedReference) ? trim((string) $submittedReference) : '';

        return $reference !== '' ? $reference : '#'.$pseId;
    }

    /**
     * The fields of the fold are left out: an older copy of one of its sections is still read by place, see onLineOf().
     *
     * @param ParameterBag<string, mixed> $form
     */
    private function postsGridFieldsByPlace(ParameterBag $form): bool
    {
        foreach (['reference', 'price', 'weight', 'quantity', 'sale_price', 'ean_code'] as $field) {
            $posted = $form->all($field);
            if ($posted !== [] && array_is_list($posted)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ordering from the supplier at each sale (mode 3) needs a linked supplier, active and still
     * ordered from, unless the combination already has the mode: nothing is changed behind the
     * merchant.
     */
    private static function mayBeOrderedFromSupplier(mixed $askedPolicy, int $pseId): bool
    {
        if (!\is_scalar($askedPolicy) || OutOfStockPolicy::OrderFromSupplier->value !== (int) $askedPolicy) {
            return true;
        }

        $stored = ProductSaleElementsQuery::create()->filterById($pseId)->select('OutOfStockPolicy')->findOne();

        return OutOfStockPolicy::OrderFromSupplier->value === (int) $stored
            || null !== (new OrderingSupplierResolver())->forSaleElement($pseId);
    }

    /**
     * A field of the fold posted by place (mpn[], out_of_stock_policy[]) by an older copy of its section is a list:
     * the value of a line is at its place. Named by the combination (mpn[12]), it is at the id.
     *
     * @param array<array-key, mixed> $posted
     */
    private static function onLineOf(array $posted, int $place, int $pseId): mixed
    {
        return $posted[array_is_list($posted) ? $place : $pseId] ?? null;
    }

    private function noticeGridPostedByPlace(Request $request): void
    {
        $this->logger->warning(
            'Combination grid refused: its fields are named by their place (quantity[]), the grid reads them by combination (quantity[12]).',
            ['path' => $request->getPathInfo()],
        );

        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('danger', $this->translator->trans(
                'Nothing was saved: the page is out of date. Reload it and enter your changes again.',
            ));
        }
    }

    /**
     * @param list<string> $references
     */
    private function noticeUnpricedCombinations(Request $request, array $references): void
    {
        if ($references === [] || !$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('danger', $this->translator->trans(
                'Not saved until a price is entered: %references%.',
                ['%references%' => implode(', ', $references)],
            ));
        }
    }

    /**
     * A price or a promotion price saved under the cost of its combination: a warning, the save stands.
     *
     * @param list<int> $savedIds
     */
    private function noticePricesBelowCost(Request $request, array $savedIds, bool $defaultCurrency): void
    {
        if (!$request->hasSession()) {
            return;
        }

        $labels = [];
        foreach ($this->margins->belowCost($savedIds, $defaultCurrency) as $loss) {
            $labels[] = $loss['reference'].($loss['salePrice'] && !$loss['price'] ? ' ('.$this->translator->trans('sale price').')' : '');
        }

        if ($labels === []) {
            return;
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', $this->translator->trans(
                'Price below the cost, saved all the same: %references%. Selling at a loss is regulated by law in France.',
                ['%references%' => implode(', ', $labels)],
            ));
        }
    }

    /**
     * @param list<string> $references
     */
    private function noticeInvalidStockSettings(Request $request, array $references): void
    {
        if ($references === [] || !$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('danger', $this->translator->trans(
                'Not saved, a stock setting is not valid (quantities and thresholds are zero or more, the date is a real day): %references%.',
                ['%references%' => implode(', ', $references)],
            ));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function attributesTabContext(Product $product, Request $request): array
    {
        // Names of templates, attributes and features follow the language of the interface; the free
        // text values of the product are its content, they follow the language being edited.
        $locale = $request->getLocale();
        $editLocale = $this->editLocale->resolveFromRequest($request)->getLocale() ?? $locale;
        $templates = [];
        foreach (TemplateQuery::create()->orderById()->find() as $template) {
            \assert($template instanceof Template);
            $template->setLocale($locale);
            $templates[] = [
                'id' => (int) $template->getId(),
                'name' => $template->getName() ?? \sprintf('#%d', (int) $template->getId()),
            ];
        }

        $templateId = (int) ($product->getTemplateId() ?? 0);

        return [
            'product' => $product,
            'product_template_id' => $templateId,
            'product_templates' => $templates,
            'product_attribute_rows' => $this->attributeRowsForTemplate($templateId, $locale),
            'product_feature_rows' => $this->featureRowsForProduct($product, $templateId, $locale, $editLocale),
            'attributes_form_action' => $this->urls->generate('admin.products.update-attributes-and-features', ['productId' => (int) $product->getId()]),
            'set_template_action' => $this->urls->generate('admin.products.set-product-template', ['productId' => (int) $product->getId()]),
        ];
    }

    /**
     * @return array<int, array{id: int, title: string}>
     */
    private function attributeRowsForTemplate(int $templateId, string $locale): array
    {
        if ($templateId <= 0) {
            return [];
        }

        $rows = [];
        $attributeTemplates = AttributeTemplateQuery::create()
            ->filterByTemplateId($templateId)
            ->orderByPosition()
            ->find();
        $attributeIds = [];
        foreach ($attributeTemplates as $entry) {
            $attributeIds[] = (int) $entry->getAttributeId();
        }
        if ($attributeIds === []) {
            return [];
        }

        $attributes = AttributeQuery::create()
            ->filterById($attributeIds, Criteria::IN)
            ->find();
        $byId = [];
        foreach ($attributes as $attribute) {
            \assert($attribute instanceof Attribute);
            $attribute->setLocale($locale);
            $byId[(int) $attribute->getId()] = $attribute;
        }

        foreach ($attributeIds as $id) {
            if (!isset($byId[$id])) {
                continue;
            }
            $attribute = $byId[$id];
            $rows[] = [
                'id' => $id,
                'title' => $attribute->getTitle() ?? \sprintf('#%d', $id),
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{
     *     id: int,
     *     title: string,
     *     options: list<array{id: int, title: string, selected: bool}>,
     *     free_text: bool,
     *     free_text_value: string,
     * }>
     */
    private function featureRowsForProduct(Product $product, int $templateId, string $locale, string $editLocale): array
    {
        if ($templateId <= 0) {
            return [];
        }

        $featureTemplates = FeatureTemplateQuery::create()
            ->filterByTemplateId($templateId)
            ->orderByPosition()
            ->find();
        $featureIds = [];
        foreach ($featureTemplates as $entry) {
            $featureIds[] = (int) $entry->getFeatureId();
        }
        if ($featureIds === []) {
            return [];
        }

        $features = FeatureQuery::create()
            ->filterById($featureIds, Criteria::IN)
            ->joinWithI18n($locale)
            ->find();
        $byId = [];
        foreach ($features as $feature) {
            \assert($feature instanceof Feature);
            $feature->setLocale($locale);
            $byId[(int) $feature->getId()] = $feature;
        }

        $rows = [];
        $productId = (int) $product->getId();

        foreach ($featureIds as $featureId) {
            if (!isset($byId[$featureId])) {
                continue;
            }
            $feature = $byId[$featureId];

            // Free-text values are stored by the core as per-product FeatureAvs
            // (feature_product.is_free_text = 1): they are not selectable choices and
            // must not turn a free-text feature into a giant select.
            $featureAvs = FeatureAvQuery::create()
                ->filterByFeatureId($featureId)
                ->joinWithI18n($locale)
                ->where('feature_av.ID NOT IN (SELECT feature_av_id FROM feature_product WHERE is_free_text = 1 AND feature_av_id IS NOT NULL)')
                ->orderByPosition()
                ->find();
            $options = [];
            foreach ($featureAvs as $av) {
                \assert($av instanceof FeatureAv);
                $av->setLocale($locale);
                $options[] = [
                    'id' => (int) $av->getId(),
                    'title' => $av->getTitle() ?? \sprintf('#%d', (int) $av->getId()),
                ];
            }

            $selectedAvIds = [];
            $freeTextValue = '';
            $freeTextOnly = $options === [];

            $featureProducts = FeatureProductQuery::create()
                ->filterByProductId($productId)
                ->filterByFeatureId($featureId)
                ->find();
            foreach ($featureProducts as $fp) {
                if ($fp->getIsFreeText()) {
                    $av = $fp->getFeatureAv();
                    $av?->setLocale($editLocale);
                    $freeTextValue = $av?->getTitle() ?? '';
                    continue;
                }
                $selectedAvIds[] = (int) $fp->getFeatureAvId();
            }

            foreach ($options as &$option) {
                $option['selected'] = \in_array($option['id'], $selectedAvIds, true);
            }
            unset($option);

            $rows[] = [
                'id' => $featureId,
                'title' => $feature->getTitle() ?? \sprintf('#%d', $featureId),
                'options' => $options,
                'free_text' => $freeTextOnly,
                'free_text_value' => $freeTextValue,
            ];
        }

        return $rows;
    }

    private function dispatchFeatureUpdates(Product $product, Request $request, EventDispatcherInterface $events, string $editLocale): void
    {
        $productId = (int) $product->getId();
        $templateId = (int) ($product->getTemplateId() ?? 0);
        if ($templateId <= 0) {
            return;
        }

        $featureTemplates = FeatureTemplateQuery::create()
            ->filterByTemplateId($templateId)
            ->find();
        $allFeatureIds = [];
        foreach ($featureTemplates as $entry) {
            $allFeatureIds[] = (int) $entry->getFeatureId();
        }

        $updated = [];
        $featureValues = $request->request->all('feature_value');
        foreach ($featureValues as $featureId => $values) {
            $featureId = (int) $featureId;
            $events->dispatch(new FeatureProductDeleteEvent($productId, $featureId), TheliaEvents::PRODUCT_FEATURE_DELETE_VALUE);

            foreach ((array) $values as $value) {
                $events->dispatch(
                    new FeatureProductUpdateEvent($productId, $featureId, $value),
                    TheliaEvents::PRODUCT_FEATURE_UPDATE_VALUE,
                );
            }
            $updated[] = $featureId;
        }

        $featureTextValues = $request->request->all('feature_text_value');
        foreach ($featureTextValues as $featureId => $value) {
            $featureId = (int) $featureId;
            $value = (string) $value;
            $existing = FeatureProductQuery::create()
                ->filterByProductId($productId)
                ->filterByIsFreeText(true)
                ->findOneByFeatureId($featureId);
            if ($existing === null && $value === '') {
                continue;
            }

            $event = new FeatureProductUpdateEvent($productId, $featureId, $value, true);
            $event->setLocale($editLocale);
            $events->dispatch($event, TheliaEvents::PRODUCT_FEATURE_UPDATE_VALUE);
            $updated[] = $featureId;
        }

        foreach ($allFeatureIds as $featureId) {
            if (\in_array($featureId, $updated, true)) {
                continue;
            }
            $events->dispatch(new FeatureProductDeleteEvent($productId, $featureId), TheliaEvents::PRODUCT_FEATURE_DELETE_VALUE);
        }
    }
}
