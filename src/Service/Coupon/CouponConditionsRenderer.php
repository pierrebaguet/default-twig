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

namespace BackOfficeDefaultTwigBundle\Service\Coupon;

use BackOfficeDefaultTwigBundle\Repository\CustomerGroupRepository;
use BackOfficeDefaultTwigBundle\Service\Coupon\Extension\CouponConditionFragmentInterface;
use BackOfficeDefaultTwigBundle\Service\Customer\CustomerChoiceProvider;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAudience;
use BackOfficeDefaultTwigBundle\Service\I18n\CountryStateProvider;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Exception\InvalidConditionOperatorException;
use Thelia\Condition\Exception\InvalidConditionValueException;
use Thelia\Condition\Implementation\AbstractMatchCountries;
use Thelia\Condition\Implementation\CartContainsCategories;
use Thelia\Condition\Implementation\CartContainsProducts;
use Thelia\Condition\Implementation\ConditionInterface;
use Thelia\Condition\Implementation\ForSomeCustomerGroups;
use Thelia\Condition\Implementation\ForSomeCustomers;
use Thelia\Condition\Implementation\MatchDeliveryModules;
use Thelia\Condition\Implementation\MatchForEveryone;
use Thelia\Condition\Implementation\MatchForTotalAmount;
use Thelia\Condition\Implementation\MatchForXArticles;
use Thelia\Condition\Implementation\StartDate;
use Thelia\Model\CategoryQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProductQuery;
use Thelia\Module\BaseModule;
use Twig\Environment;

/**
 * Renders the BO Twig fragments for coupon conditions and rebuilds a condition from request data.
 *
 * Native conditions get a dedicated Twig partial that mirrors the legacy Smarty fragment markup.
 * Unknown condition service ids fall back to a generic placeholder so the editor still loads.
 */
final readonly class CouponConditionsRenderer
{
    private const CORE_SERVICE_IDS = [
        'thelia.condition.cart_contains_categories',
        'thelia.condition.cart_contains_products',
        'thelia.condition.for_some_customer_groups',
        'thelia.condition.for_some_customers',
        'thelia.condition.match_billing_countries',
        'thelia.condition.match_delivery_countries',
        'thelia.condition.match_delivery_modules',
        'thelia.condition.match_for_everyone',
        'thelia.condition.match_for_total_amount',
        'thelia.condition.match_for_x_articles',
        'thelia.condition.match_for_x_articles_include_quantity',
        'thelia.condition.start_date',
    ];

    public function __construct(
        private Environment $twig,
        private TranslatorInterface $translator,
        private CountryStateProvider $countryStates,
        private CustomerChoiceProvider $customerChoiceProvider,
        private CustomerGroupRepository $customerGroups,
        #[Autowire(service: 'thelia.condition.factory')]
        private ConditionFactory $conditionFactory,
        #[Autowire(service: 'service_container')]
        private ContainerInterface $container,
        private RequestStack $requestStack,
        /** @var iterable<CouponConditionFragmentInterface> the fragments of the modules, asked for every condition that is not one of the core */
        #[AutowireIterator('thelia.bo_twig.coupon_condition_fragment')]
        private iterable $moduleFragments = [],
        private ?PortfolioAudience $portfolioAudience = null,
    ) {
    }

    public function renderEmptyInputs(string $conditionId): string
    {
        if ($conditionId === '' || $conditionId === '0') {
            return $this->twig->render('@BackOfficeDefaultTwig/coupon/condition-input-ajax.html.twig', [
                'inputs_drawn' => '',
                'condition_service_id' => '',
                'condition_index' => '',
            ]);
        }

        if (!$this->container->has($conditionId)) {
            return $this->twig->render('@BackOfficeDefaultTwig/coupon/condition-input-ajax.html.twig', [
                'inputs_drawn' => '',
                'condition_service_id' => '',
                'condition_index' => '',
            ]);
        }

        $condition = $this->container->get($conditionId);
        if (!$condition instanceof ConditionInterface) {
            return $this->twig->render('@BackOfficeDefaultTwig/coupon/condition-input-ajax.html.twig', [
                'inputs_drawn' => '',
                'condition_service_id' => '',
                'condition_index' => '',
            ]);
        }

        $params = $this->renderInputs($condition);

        return $this->twig->render('@BackOfficeDefaultTwig/coupon/condition-input-ajax.html.twig', [
            'inputs_drawn' => $params,
            'condition_service_id' => $condition->getServiceId(),
            'condition_index' => '',
        ]);
    }

    public function renderExistingInputs(ConditionInterface $condition, int $index): string
    {
        return $this->twig->render('@BackOfficeDefaultTwig/coupon/condition-input-ajax.html.twig', [
            'inputs_drawn' => $this->renderInputs($condition),
            'condition_service_id' => $condition->getServiceId(),
            'condition_index' => $index,
        ]);
    }

    /**
     * @param ConditionInterface|null $replaced the condition the posted one takes the place of, if any
     *
     * @throws InvalidConditionOperatorException if an operator submitted for this condition is not allowed
     * @throws InvalidConditionValueException    if a value submitted for this condition is missing or invalid
     */
    public function buildConditionFromRequest(Request $request, ?ConditionInterface $replaced = null): ?ConditionInterface
    {
        $serviceId = urldecode((string) $request->request->get('categoryCondition'));
        if (!$this->container->has($serviceId)) {
            return null;
        }

        $operators = [];
        $values = [];
        $posted = $this->keepCustomersOutOfReach($serviceId, $request->request->all(), $replaced);

        foreach ($posted as $key => $input) {
            // A list left without any choice is not sent: the condition would
            // otherwise reach the factory without that value. Every other field of
            // a condition fragment posts its value, even empty.
            if (\is_array($input) && isset($input['operator']) && !isset($input['value'])) {
                throw new InvalidConditionValueException($serviceId, (string) $key);
            }
            if (\is_array($input) && isset($input['operator'], $input['value'])) {
                $operators[$key] = $input['operator'];
                $values[$key] = $input['value'];
            }
        }

        return $this->conditionFactory->build($serviceId, $operators, $values);
    }

    /**
     * The customers a representative does not reach stay in the condition they edit: the picker
     * offers their portfolio only.
     *
     * @param array<mixed> $posted
     *
     * @return array<mixed>
     */
    private function keepCustomersOutOfReach(string $serviceId, array $posted, ?ConditionInterface $replaced): array
    {
        $field = ForSomeCustomers::CUSTOMERS_LIST;

        if (null === $this->portfolioAudience || 'thelia.condition.for_some_customers' !== $serviceId || !isset($posted[$field]['operator'])) {
            return $posted;
        }

        $stored = $replaced instanceof ForSomeCustomers ? $this->normalizeIdList($replaced->getValidators()['setValues'][$field] ?? []) : [];
        $ids = $this->portfolioAudience->written($this->normalizeIdList($posted[$field]['value'] ?? []), $stored);

        if ([] !== $ids) {
            $posted[$field]['value'] = $ids;
        } else {
            unset($posted[$field]['value']);
        }

        return $posted;
    }

    private function renderInputs(ConditionInterface $condition): string
    {
        $moduleFragment = \in_array($condition->getServiceId(), self::CORE_SERVICE_IDS, true) ? null : $this->moduleFragmentFor($condition);
        $template = $moduleFragment?->template() ?? $this->resolveTemplate($condition);
        if ($template === null) {
            return $this->twig->render('@BackOfficeDefaultTwig/coupon/condition-fragments/_unsupported.html.twig', [
                'name' => $condition->getName(),
                'service_id' => $condition->getServiceId(),
            ]);
        }

        $params = $this->buildParams($condition);
        if ($moduleFragment !== null) {
            $params = array_merge($params, $moduleFragment->parameters($condition));
        }

        return $this->twig->render($template, $params);
    }

    private function moduleFragmentFor(ConditionInterface $condition): ?CouponConditionFragmentInterface
    {
        foreach ($this->moduleFragments as $fragment) {
            if ($fragment->supports($condition)) {
                return $fragment;
            }
        }

        return null;
    }

    private function resolveTemplate(ConditionInterface $condition): ?string
    {
        return match (true) {
            $condition instanceof MatchForEveryone => '@BackOfficeDefaultTwig/coupon/condition-fragments/match-for-everyone-condition.html.twig',
            $condition instanceof StartDate => '@BackOfficeDefaultTwig/coupon/condition-fragments/start-date-condition.html.twig',
            $condition instanceof MatchForTotalAmount => '@BackOfficeDefaultTwig/coupon/condition-fragments/cart-total-amount-condition.html.twig',
            $condition instanceof MatchForXArticles => '@BackOfficeDefaultTwig/coupon/condition-fragments/cart-item-count-condition.html.twig',
            $condition instanceof ForSomeCustomers => '@BackOfficeDefaultTwig/coupon/condition-fragments/customers-condition.html.twig',
            $condition instanceof ForSomeCustomerGroups => '@BackOfficeDefaultTwig/coupon/condition-fragments/customer-groups-condition.html.twig',
            $condition instanceof MatchDeliveryModules => '@BackOfficeDefaultTwig/coupon/condition-fragments/delivery-modules-condition.html.twig',
            $condition instanceof AbstractMatchCountries => '@BackOfficeDefaultTwig/coupon/condition-fragments/countries-condition.html.twig',
            $condition instanceof CartContainsCategories => '@BackOfficeDefaultTwig/coupon/condition-fragments/cart-contains-categories-condition.html.twig',
            $condition instanceof CartContainsProducts => '@BackOfficeDefaultTwig/coupon/condition-fragments/cart-contains-products-condition.html.twig',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function buildParams(ConditionInterface $condition): array
    {
        $dateFormat = $this->resolveDateFormat();
        $locale = $this->interfaceLocale();
        $validators = $condition->getValidators();
        $setValues = $validators['setValues'] ?? [];

        $params = [
            'condition' => $condition,
            'service_id' => $condition->getServiceId(),
            'name' => $condition->getName(),
            'tool_tip' => $condition->getToolTip(),
            'date_format' => $dateFormat,
            'currency_symbol' => $this->currencySymbol(),
            'available_operators' => $this->operatorsFromValidators($validators),
            'validators' => $validators,
        ];

        return match (true) {
            $condition instanceof MatchForTotalAmount => array_merge($params, [
                'currencies' => $this->currencyChoices(),
                'selected_currency' => (string) ($setValues[MatchForTotalAmount::CART_CURRENCY] ?? $this->defaultCurrencyCode()),
            ]),
            $condition instanceof StartDate => array_merge($params, [
                'start_date_value' => $this->formatStartDate($setValues[StartDate::START_DATE] ?? null, $dateFormat),
            ]),
            $condition instanceof CartContainsProducts => array_merge($params, [
                'field_name' => CartContainsProducts::PRODUCTS_LIST,
                'selected_values' => $this->normalizeIdList($setValues[CartContainsProducts::PRODUCTS_LIST] ?? []),
                'products_choices' => $this->productChoices($locale),
            ]),
            $condition instanceof CartContainsCategories => array_merge($params, [
                'field_name' => CartContainsCategories::CATEGORIES_LIST,
                'selected_values' => $this->normalizeIdList($setValues[CartContainsCategories::CATEGORIES_LIST] ?? []),
                'categories_choices' => $this->categoryTreeChoices($locale),
            ]),
            $condition instanceof AbstractMatchCountries => array_merge($params, [
                'field_name' => AbstractMatchCountries::COUNTRIES_LIST,
                'selected_values' => $this->normalizeIdList($setValues[AbstractMatchCountries::COUNTRIES_LIST] ?? []),
                'countries_choices' => $this->countryChoices($locale, $this->normalizeIdList($setValues[AbstractMatchCountries::COUNTRIES_LIST] ?? [])),
                'country_label' => $this->countryLabelFor($condition),
            ]),
            $condition instanceof MatchDeliveryModules => array_merge($params, [
                'field_name' => MatchDeliveryModules::MODULES_LIST,
                'selected_values' => $this->normalizeIdList($setValues[MatchDeliveryModules::MODULES_LIST] ?? []),
                'delivery_modules_choices' => $this->deliveryModuleChoices($locale, $this->normalizeIdList($setValues[MatchDeliveryModules::MODULES_LIST] ?? [])),
            ]),
            $condition instanceof ForSomeCustomers => array_merge($params, [
                'field_name' => ForSomeCustomers::CUSTOMERS_LIST,
                'selected_values' => $this->normalizeIdList($setValues[ForSomeCustomers::CUSTOMERS_LIST] ?? []),
                'customers_choices' => $this->customerChoices($setValues[ForSomeCustomers::CUSTOMERS_LIST] ?? []),
                'customers_choices_show_email' => $this->customerChoiceProvider->labelsIncludeEmail(),
                'out_of_reach_customers_count' => \count($this->portfolioAudience?->outOfReach($this->normalizeIdList($setValues[ForSomeCustomers::CUSTOMERS_LIST] ?? [])) ?? []),
            ]),
            $condition instanceof ForSomeCustomerGroups => array_merge($params, [
                'field_name' => ForSomeCustomerGroups::CUSTOMER_GROUPS_LIST,
                'selected_values' => $this->normalizeIdList($setValues[ForSomeCustomerGroups::CUSTOMER_GROUPS_LIST] ?? []),
                'customer_groups_choices' => $this->customerGroups->findChoices($locale),
            ]),
            default => $params,
        };
    }

    /**
     * @return list<int>
     */
    private function normalizeIdList(mixed $values): array
    {
        if (!\is_array($values)) {
            return [];
        }

        return array_values(array_map(static fn ($value): int => (int) $value, $values));
    }

    /** @return list<array{id: int, label: string}> */
    private function productChoices(string $locale): array
    {
        $rows = ProductQuery::create()->orderByPosition()->find();
        $default = $this->defaultLocale();
        $choices = [];
        foreach ($rows as $product) {
            // No title in the language of the interface: the one of the shop, then the reference.
            $label = trim((string) $product->setLocale($locale)->getTitle());
            if ($label === '' && $default !== $locale) {
                $label = trim((string) $product->setLocale($default)->getTitle());
            }
            $choices[] = ['id' => (int) $product->getId(), 'label' => $label !== '' ? $label : (string) $product->getRef()];
        }

        usort($choices, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $choices;
    }

    /** @return list<array{id: int, label: string, level: int, indent: string}> */
    private function categoryTreeChoices(string $locale): array
    {
        $tree = [];
        $this->walkCategoryTree(0, 0, $locale, $tree);

        return $tree;
    }

    /**
     * @param list<array{id: int, label: string, level: int, indent: string}> $tree
     */
    private function walkCategoryTree(int $parentId, int $level, string $locale, array &$tree): void
    {
        $children = CategoryQuery::create()
            ->filterByParent($parentId)
            ->orderByPosition()
            ->find();

        $default = $this->defaultLocale();
        foreach ($children as $category) {
            // No title in the language of the interface: the one of the shop, then the id.
            $label = trim((string) $category->setLocale($locale)->getTitle());
            if ($label === '' && $default !== $locale) {
                $label = trim((string) $category->setLocale($default)->getTitle());
            }
            $tree[] = [
                'id' => (int) $category->getId(),
                'label' => $label !== '' ? $label : '#'.$category->getId(),
                'level' => $level,
                'indent' => str_repeat('- ', $level),
            ];
            $this->walkCategoryTree((int) $category->getId(), $level + 1, $locale, $tree);
        }
    }

    /** @return list<array{id: int, label: string}> */
    private function deliveryModuleChoices(string $locale, array $selectedIds = []): array
    {
        $choices = [];
        $default = $this->defaultLocale();
        foreach (ModuleQuery::create()->filterByType(BaseModule::DELIVERY_MODULE_TYPE)->find() as $module) {
            // A module the condition already names is offered even while turned off, so a save keeps it.
            $isActive = BaseModule::IS_ACTIVATED === (int) $module->getActivate();
            if (!$isActive && !\in_array((int) $module->getId(), array_map('intval', $selectedIds), true)) {
                continue;
            }

            // No title in the language of the interface: the one of the shop, then the code.
            $label = trim((string) $module->setLocale($locale)->getTitle());
            if ($label === '' && $default !== $locale) {
                $label = trim((string) $module->setLocale($default)->getTitle());
            }
            $label = $label !== '' ? $label : (string) $module->getCode();
            $choices[] = ['id' => (int) $module->getId(), 'label' => $isActive ? $label : \sprintf('%s (%s)', $label, $this->translator->trans('Inactive'))];
        }

        usort($choices, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $choices;
    }

    /**
     * @param list<int|string> $selectedIds offered even while hidden from the buyers
     *
     * @return list<array{id: int, label: string}>
     */
    private function countryChoices(string $locale, array $selectedIds = []): array
    {
        $choices = array_map(
            static fn (array $country): array => ['id' => $country['id'], 'label' => $country['title']],
            $this->countryStates->labelledCountries($locale, visibleOnly: true),
        );
        $missing = array_diff(array_map('intval', $selectedIds), array_column($choices, 'id'));

        foreach ([] === $missing ? [] : $this->countryStates->labelledCountries($locale) as $country) {
            if (\in_array($country['id'], $missing, true)) {
                $choices[] = ['id' => $country['id'], 'label' => \sprintf('%s (%s)', $country['title'], $this->translator->trans('Hidden'))];
            }
        }

        usort($choices, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $choices;
    }

    /**
     * @param list<int|string>|mixed $alreadySelected
     *
     * @return list<array{id: int, label: string}>
     */
    private function customerChoices(mixed $alreadySelected): array
    {
        return $this->customerChoiceProvider->choices($this->normalizeIdList($alreadySelected));
    }

    private function countryLabelFor(ConditionInterface $condition): string
    {
        $serviceId = $condition->getServiceId();
        if (str_contains($serviceId, 'billing')) {
            return $this->translator->trans('Billing country is :');
        }
        if (str_contains($serviceId, 'delivery')) {
            return $this->translator->trans('Delivery country is :');
        }

        return $this->translator->trans('Country is :');
    }

    private function interfaceLocale(): string
    {
        return $this->requestStack->getCurrentRequest()?->getLocale() ?? $this->defaultLocale();
    }

    private function defaultLocale(): string
    {
        $defaultLang = LangQuery::create()->findOneByByDefault(1);

        return $defaultLang?->getLocale() ?? 'en_US';
    }

    /**
     * @param array{inputs?: array<string, array{availableOperators: array<string, string>}>, setOperators?: array<string, string>, setValues?: array<string, mixed>} $validators
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    private function operatorsFromValidators(array $validators): array
    {
        $inputs = $validators['inputs'] ?? [];
        $labels = [
            '<' => $this->translator->trans('Less than'),
            '<=' => $this->translator->trans('Less than or equal'),
            '==' => $this->translator->trans('Strictly equal to'),
            '!=' => $this->translator->trans('Different from'),
            '>=' => $this->translator->trans('Greater than or equal'),
            '>' => $this->translator->trans('Greater than'),
            'in' => $this->translator->trans('In'),
            'out' => $this->translator->trans('Not in'),
        ];

        $result = [];
        foreach ($inputs as $field => $config) {
            $items = [];
            foreach (array_keys($config['availableOperators']) as $op) {
                $items[] = ['value' => (string) $op, 'label' => $labels[(string) $op] ?? (string) $op];
            }
            $result[$field] = $items;
        }

        return $result;
    }

    private function resolveDateFormat(): string
    {
        $defaultLang = LangQuery::create()->findOneByByDefault(1);

        return $defaultLang?->getDatetimeFormat() ?? 'Y-m-d H:i:s';
    }

    private function currencySymbol(): string
    {
        $currency = CurrencyQuery::create()->findOneByByDefault(1);

        return $currency === null ? '$' : (string) $currency->getSymbol();
    }

    private function formatStartDate(mixed $value, string $dateFormat): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if (\is_int($value) || ctype_digit((string) $value)) {
            return (new \DateTime())->setTimestamp((int) $value)->format($dateFormat);
        }

        return (string) $value;
    }

    private function defaultCurrencyCode(): string
    {
        $currency = CurrencyQuery::create()->findOneByByDefault(1);

        return $currency === null ? 'USD' : (string) $currency->getCode();
    }

    /** @return list<array{code: string, symbol: string}> */
    private function currencyChoices(): array
    {
        $choices = [];
        foreach (CurrencyQuery::create()->find() as $currency) {
            $choices[] = ['code' => (string) $currency->getCode(), 'symbol' => (string) $currency->getSymbol()];
        }

        return $choices;
    }
}
