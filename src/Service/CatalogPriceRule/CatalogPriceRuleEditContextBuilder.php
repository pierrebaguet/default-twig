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

namespace BackOfficeDefaultTwigBundle\Service\CatalogPriceRule;

use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAudience;
use BackOfficeDefaultTwigBundle\Repository\CustomerGroupRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\RefusedSubmission;
use BackOfficeDefaultTwigBundle\Service\Customer\CustomerChoiceProvider;
use BackOfficeDefaultTwigBundle\Service\CustomerGroup\PostedCustomerGroupIds;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Pricing\Rule\Overview\CatalogPriceRuleOverviewQuery;
use Thelia\Model\AttributeQuery;
use Thelia\Model\BrandQuery;
use Thelia\Model\CatalogPriceRule;
use Thelia\Model\CatalogPriceRuleCustomer;
use Thelia\Model\CategoryQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\FeatureQuery;
use Thelia\Model\Lang;
use Thelia\Model\ProductQuery;
use Thelia\Model\TemplateQuery;

/**
 * Everything the edit screen of a rule shows: the form data, the choices of every
 * criterion type with what the rule names, the per-currency values, the audience,
 * and what the rule covers today.
 */
final readonly class CatalogPriceRuleEditContextBuilder
{
    public function __construct(
        private UrlGeneratorInterface $urls,
        private CustomerChoiceProvider $customerChoices,
        private AdminAccessChecker $access,
        private CatalogPriceRuleOverviewQuery $overview,
        private CustomerGroupRepository $customerGroups,
        private ?RequestStack $requestStack = null,
        private ?CatalogPriceRuleRequestReader $requestReader = null,
        private ?PostedCustomerGroupIds $postedGroupIds = null,
        private ?PortfolioAudience $portfolioAudience = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(CatalogPriceRule $rule, string $locale, string $interfaceLocale): array
    {
        $refused = $this->refusedRequest($rule);
        $canTargetCustomers = $this->canTargetCustomers();
        // The audience of an administrator who may not view customers is not on the form: it stays the stored one.
        $refusedAudience = $canTargetCustomers ? $refused : null;

        $criteria = null === $refused ? $rule->getCriteriaByType() : $this->requestReader->criteriaFromRequest($refused);
        $selectedCustomerIds = null === $refusedAudience ? $this->customerIds($rule) : $this->requestReader->customerIdsFromRequest($refusedAudience);
        $selectedGroupIds = null === $refusedAudience ? $rule->getCustomerGroupIds() : $this->postedGroupIds->fromRequest($refusedAudience, CatalogPriceRuleRequestReader::CUSTOMER_GROUPS_FIELD);
        $effectValues = null === $refused ? $rule->getEffectValuesByCurrency() : $this->requestReader->effectValuesFromRequest($refused);
        $overview = $this->overview->forRule((int) $rule->getId());

        return [
            'form_data' => [
                'id' => (int) $rule->getId(),
                'locale' => $locale,
                'title' => (string) $rule->getTitle(),
                'description' => (string) $rule->getDescription(),
                'active' => (bool) $rule->getActive(),
                'priority' => (int) $rule->getPriority(),
                'stop_processing' => (bool) $rule->getStopProcessing(),
                'start_date' => $rule->getStartDate('Y-m-d H:i:s'),
                'end_date' => $rule->getEndDate('Y-m-d H:i:s'),
                'effect_type' => (int) $rule->getEffectType(),
                'percentage_value' => null === $rule->getPercentageValue() ? null : (float) $rule->getPercentageValue(),
                'display_initial_price' => (bool) $rule->getDisplayInitialPrice(),
                'include_subcategories' => (bool) $rule->getIncludeSubcategories(),
                'audience_mode' => (int) $rule->getAudienceMode(),
            ],
            'criteria' => [
                'category' => ['choices' => $this->categoryChoices($interfaceLocale), 'selected' => $criteria[CatalogPriceRule::CRITERION_CATEGORY] ?? []],
                'brand' => ['choices' => $this->brandChoices($interfaceLocale), 'selected' => $criteria[CatalogPriceRule::CRITERION_BRAND] ?? []],
                'template' => ['choices' => $this->templateChoices($interfaceLocale), 'selected' => $criteria[CatalogPriceRule::CRITERION_TEMPLATE] ?? []],
                'feature_av' => ['groups' => $this->featureValueGroups($interfaceLocale), 'selected' => $criteria[CatalogPriceRule::CRITERION_FEATURE_AV] ?? []],
                'attribute_av' => ['groups' => $this->attributeValueGroups($interfaceLocale), 'selected' => $criteria[CatalogPriceRule::CRITERION_ATTRIBUTE_AV] ?? []],
            ],
            'unknown_criterion_types' => null === $overview ? [] : $overview->unknownCriterionTypes,
            'selected_products' => $this->products($criteria[CatalogPriceRule::CRITERION_PRODUCT] ?? [], $interfaceLocale),
            'currencies' => $this->currencyValues($effectValues),
            'products_url' => $this->urls->generate('admin.catalog-price-rule.products-by-categories'),
            'preview_url' => $this->urls->generate('admin.catalog-price-rule.preview', ['rule_id' => (int) $rule->getId()]),
            'can_target_customers' => $canTargetCustomers,
            'rule_is_reserved' => $rule->isReserved(),
            'customer_choices' => $canTargetCustomers ? $this->customerChoices->choices($selectedCustomerIds) : [],
            'selected_customer_ids' => $selectedCustomerIds,
            'out_of_reach_customers_count' => $canTargetCustomers ? \count($this->portfolioAudience?->outOfReach($this->customerIds($rule)) ?? []) : 0,
            'customer_group_choices' => $canTargetCustomers ? $this->customerGroups->findChoices($interfaceLocale) : [],
            'selected_customer_group_ids' => $selectedGroupIds,
            'reserved_for_groups' => CatalogPriceRule::AUDIENCE_MODE_CUSTOMER_GROUPS === (int) $rule->getAudienceMode(),
            'latest_customers_limit' => CustomerChoiceProvider::LATEST_LIMIT,
            'coverage' => [
                'products' => null === $overview ? 0 : $overview->productCount,
                'sale_elements' => null === $overview ? 0 : $overview->saleElementCount,
                'state' => null === $overview ? CatalogPriceRule::STATE_INACTIVE : $overview->state,
                'dirty' => (bool) $rule->getDirty(),
                'computed_at' => $rule->getComputedAt('Y-m-d H:i'),
            ],
        ];
    }

    public function canTargetCustomers(): bool
    {
        return $this->access->canView(AdminResources::CUSTOMER);
    }

    /**
     * The save of this rule that was just refused, when the screen is shown again after it: the
     * lists posted next to the form are then the ones to show, not the stored ones.
     */
    private function refusedRequest(CatalogPriceRule $rule): ?Request
    {
        if (null === $this->requestStack || null === $this->requestReader || null === $this->postedGroupIds) {
            return null;
        }

        $request = $this->requestStack->getMainRequest();
        $action = $this->urls->generate('admin.catalog-price-rule.save', ['rule_id' => (int) $rule->getId()]);

        return null === RefusedSubmission::inputOf($request, $action) ? null : $request;
    }

    /**
     * @return list<int>
     */
    private function customerIds(CatalogPriceRule $rule): array
    {
        $ids = [];

        foreach ($rule->getCatalogPriceRuleCustomers() as $ruleCustomer) {
            \assert($ruleCustomer instanceof CatalogPriceRuleCustomer);
            $ids[] = (int) $ruleCustomer->getCustomerId();
        }

        return $ids;
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    private function categoryChoices(string $locale): array
    {
        $items = [];

        foreach (CategoryQuery::create()->orderByPosition()->find() as $category) {
            $items[] = ['id' => (int) $category->getId(), 'title' => $this->title(static fn (string $in): string => (string) $category->setLocale($in)->getTitle(), $locale, '#'.$category->getId())];
        }

        return $this->sorted($items);
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    private function brandChoices(string $locale): array
    {
        $items = [];

        foreach (BrandQuery::create()->orderByPosition()->find() as $brand) {
            $items[] = ['id' => (int) $brand->getId(), 'title' => $this->title(static fn (string $in): string => (string) $brand->setLocale($in)->getTitle(), $locale, '#'.$brand->getId())];
        }

        return $this->sorted($items);
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    private function templateChoices(string $locale): array
    {
        $items = [];

        foreach (TemplateQuery::create()->find() as $template) {
            $items[] = ['id' => (int) $template->getId(), 'title' => $this->title(static fn (string $in): string => (string) $template->setLocale($in)->getName(), $locale, '#'.$template->getId())];
        }

        return $this->sorted($items);
    }

    /**
     * @return list<array{title: string, values: list<array{id: int, title: string}>}>
     */
    private function featureValueGroups(string $locale): array
    {
        $groups = [];

        foreach (FeatureQuery::create()->orderByPosition()->find() as $feature) {
            $values = [];

            foreach ($feature->getFeatureAvs() as $featureAv) {
                $values[] = ['id' => (int) $featureAv->getId(), 'title' => $this->title(static fn (string $in): string => (string) $featureAv->setLocale($in)->getTitle(), $locale, '#'.$featureAv->getId())];
            }

            if ([] !== $values) {
                $groups[] = ['title' => $this->title(static fn (string $in): string => (string) $feature->setLocale($in)->getTitle(), $locale, '#'.$feature->getId()), 'values' => $this->sorted($values)];
            }
        }

        return $groups;
    }

    /**
     * @return list<array{title: string, values: list<array{id: int, title: string}>}>
     */
    private function attributeValueGroups(string $locale): array
    {
        $groups = [];

        foreach (AttributeQuery::create()->orderByPosition()->find() as $attribute) {
            $values = [];

            foreach ($attribute->getAttributeAvs() as $attributeAv) {
                $values[] = ['id' => (int) $attributeAv->getId(), 'title' => $this->title(static fn (string $in): string => (string) $attributeAv->setLocale($in)->getTitle(), $locale, '#'.$attributeAv->getId())];
            }

            if ([] !== $values) {
                $groups[] = ['title' => $this->title(static fn (string $in): string => (string) $attribute->setLocale($in)->getTitle(), $locale, '#'.$attribute->getId()), 'values' => $this->sorted($values)];
            }
        }

        return $groups;
    }

    /**
     * @param list<int> $productIds
     *
     * @return list<array{id: int, ref: string, title: string}>
     */
    private function products(array $productIds, string $locale): array
    {
        if ([] === $productIds) {
            return [];
        }

        $items = [];

        foreach (ProductQuery::create()->filterById($productIds, Criteria::IN)->orderByRef()->find() as $product) {
            $items[] = ['id' => (int) $product->getId(), 'ref' => (string) $product->getRef(), 'title' => $this->title(static fn (string $in): string => (string) $product->setLocale($in)->getTitle(), $locale, (string) $product->getRef())];
        }

        return $items;
    }

    /**
     * The title of a lookup row in the language of the interface, else in the default language of
     * the shop, else the code of the row: never an empty option.
     *
     * @param \Closure(string): string $titleIn
     */
    private function title(\Closure $titleIn, string $locale, string $code): string
    {
        $title = trim($titleIn($locale));
        $default = Lang::getDefaultLanguage()->getLocale() ?? 'en_US';
        if ($title === '' && $default !== $locale) {
            $title = trim($titleIn($default));
        }

        return $title !== '' ? $title : $code;
    }

    /**
     * @param array<int, float> $values
     *
     * @return list<array{id: int, code: string, symbol: string, value: string}>
     */
    private function currencyValues(array $values): array
    {
        $items = [];

        foreach (CurrencyQuery::create()->filterByVisible(1)->orderByPosition()->find() as $currency) {
            $id = (int) $currency->getId();
            $items[] = [
                'id' => $id,
                'code' => (string) $currency->getCode(),
                'symbol' => (string) $currency->getSymbol(),
                'value' => isset($values[$id]) ? rtrim(rtrim(number_format($values[$id], 6, '.', ''), '0'), '.') : '',
            ];
        }

        return $items;
    }

    /**
     * @param list<array{id: int, title: string}> $items
     *
     * @return list<array{id: int, title: string}>
     */
    private function sorted(array $items): array
    {
        usort($items, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));

        return $items;
    }
}
