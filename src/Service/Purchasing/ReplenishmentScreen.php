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

namespace BackOfficeDefaultTwigBundle\Service\Purchasing;

use BackOfficeDefaultTwigBundle\Repository\ReplenishmentRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Purchasing\Replenishment\LateSupplierOrderCounter;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentGroup;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentItem;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentPlan;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentPlanCache;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Model\CurrencyQuery;

/**
 * Builds the "To order" screen and the purchasing card of the dashboard from the replenishment
 * the core computes when asked: the same plan for both, so the figures agree.
 */
final readonly class ReplenishmentScreen
{
    /** AdminResources::SUPPLIER_ORDER, spelled out so the theme still boots on a core without it. */
    public const RESOURCE = 'admin.supplier-order';

    /** AdminResources::PURCHASE_PRICE: the prices, totals and free shipping amounts need it. */
    public const PRICE_RESOURCE = 'admin.purchase-price';

    /** AdminResources::SUPPLIER: the link to attach a supplier from the group without one. */
    public const SUPPLIER_RESOURCE = 'admin.supplier';

    /** Past this many lines, the screen shows one supplier at a time. */
    public const LINES_PER_SCREEN = 300;

    public const WITHOUT_SUPPLIER = 'none';

    /** The list of the supplier orders, once the theme carries it. */
    public const SUPPLIER_ORDER_LIST_ROUTE = 'admin.supplier_order.list';

    public function __construct(
        private ReplenishmentPlanCache $plans,
        private LateSupplierOrderCounter $lateOrders,
        private ReplenishmentSettings $settings,
        private ReplenishmentRepository $repository,
        private AdminAccessChecker $access,
        private RouterInterface $router,
    ) {
    }

    /** The plan computed now; kept a few minutes for the dashboard. */
    public function plan(): ReplenishmentPlan
    {
        return $this->plans->refresh(new \DateTimeImmutable('today'));
    }

    /**
     * @param string|null $shown the group asked: a supplier id, WITHOUT_SUPPLIER, or null for all of them
     *
     * @return array<string, mixed>
     */
    public function view(ReplenishmentPlan $plan, ?string $shown, string $locale): array
    {
        $groups = [];
        $choices = [];

        foreach ($plan->groups as $group) {
            $key = null === $group->supplierId ? self::WITHOUT_SUPPLIER : (string) $group->supplierId;
            $choices[] = ['key' => $key, 'name' => $group->supplierName, 'count' => \count($group->items)];
        }

        $paged = $plan->itemCount() > self::LINES_PER_SCREEN;

        if (null === $shown && $paged && [] !== $choices) {
            $shown = $choices[0]['key'];
        }

        $showPrices = $this->access->canView(self::PRICE_RESOURCE);
        $currencies = $this->currencyCodes();
        $shownGroups = array_values(array_filter($plan->groups, static fn (ReplenishmentGroup $group): bool => null === $shown
            || $shown === (null === $group->supplierId ? self::WITHOUT_SUPPLIER : (string) $group->supplierId)));

        $ids = [];

        foreach ($shownGroups as $group) {
            foreach ($group->items as $item) {
                $ids[] = $item->productSaleElementsId;
            }
        }

        $labels = $this->repository->labels($ids, $locale);
        $terms = $this->repository->linkTerms($ids);
        $defaultLeadTimeDays = $this->defaultLeadTimeDays();

        foreach ($shownGroups as $group) {
            $groups[] = $this->group($group, $labels, $terms, $currencies, $showPrices, null !== $defaultLeadTimeDays && $defaultLeadTimeDays > 0 ? $defaultLeadTimeDays : null);
        }

        return [
            'groups' => $groups,
            'choices' => $choices,
            'shown' => $shown,
            'paged' => $paged,
            'item_count' => $plan->itemCount(),
            'to_order_count' => self::toOrderCount($plan),
            'show_prices' => $showPrices,
            'can_create' => $this->access->can(self::RESOURCE, AccessManager::CREATE),
            'can_update' => $this->access->canUpdate(self::RESOURCE),
            'can_link' => $this->access->canUpdate(self::SUPPLIER_RESOURCE),
            'forecast_days' => $plan->forecastDays,
            'coverage_days' => $plan->coverageDays,
            'forecast_mode' => $plan->forecastMode->value,
            'default_lead_time_days' => $defaultLeadTimeDays,
            'today' => $plan->today,
        ];
    }

    /**
     * The figures of the purchasing card of the dashboard: the articles the screen proposes to
     * order, and the sent supplier orders expected before today. The count comes from the plan
     * kept a few minutes, not computed at each visit.
     *
     * @return array{to_order: int, late_orders: int, to_order_url: string, late_orders_url: string|null}
     */
    public function dashboard(): array
    {
        return [
            'to_order' => self::toOrderCount($this->plans->plan(new \DateTimeImmutable('today'))),
            'late_orders' => $this->lateOrders->count(new \DateTimeImmutable('today')),
            'to_order_url' => $this->router->generate('admin.replenishment.list'),
            'late_orders_url' => $this->supplierOrderListUrl(['late' => '1']),
        ];
    }

    /**
     * The list of the supplier orders, or null on a theme that does not carry it yet.
     *
     * @param array<string, string> $filters the filters of the list, such as late => 1
     */
    public function supplierOrderListUrl(array $filters = []): ?string
    {
        return null === $this->router->getRouteCollection()->get(self::SUPPLIER_ORDER_LIST_ROUTE)
            ? null
            : $this->router->generate(self::SUPPLIER_ORDER_LIST_ROUTE, $filters);
    }

    public function settings(): ReplenishmentSettings
    {
        return $this->settings;
    }

    /**
     * The lead time the core counts when neither the link nor the supplier has one; null with a core
     * that has no such setting yet, the field is then not offered.
     */
    public function defaultLeadTimeDays(): ?int
    {
        // Read from the methods of the object, not through method_exists(): the analysis of a theme
        // checked against the published core would call it always false, then always true.
        return \in_array('defaultLeadTimeDays', get_class_methods($this->settings), true) ? $this->settings->defaultLeadTimeDays() : null;
    }

    /**
     * @param int|null $defaultLeadTimeDays null: left as it is
     *
     * @throws \Thelia\Domain\Purchasing\Exception\InvalidReplenishmentSettingException a value out of its bounds; nothing is written then
     */
    public function saveSettings(int $forecastDays, int $coverageDays, ?int $defaultLeadTimeDays): void
    {
        if (null !== $defaultLeadTimeDays && null !== $this->defaultLeadTimeDays()) {
            $this->settings->save($forecastDays, $coverageDays, $defaultLeadTimeDays);

            return;
        }

        $this->settings->save($forecastDays, $coverageDays);
    }

    /**
     * The lines checked on the screen, by the supplier chosen for each, then by combination.
     *
     * @return array<int, array<int, float>>
     */
    public static function quantitiesFrom(Request $request): array
    {
        $lines = $request->request->all('lines');
        $quantities = [];

        foreach ($lines as $combinationId => $line) {
            if (!\is_array($line) || '1' !== (string) ($line['selected'] ?? '')) {
                continue;
            }

            $supplierId = filter_var($line['supplier'] ?? null, \FILTER_VALIDATE_INT);
            $quantity = filter_var(str_replace(',', '.', (string) ($line['quantity'] ?? '')), \FILTER_VALIDATE_FLOAT);

            if (false === $supplierId || $supplierId < 1 || false === $quantity || $quantity <= 0 || (int) $combinationId < 1) {
                continue;
            }

            $quantities[$supplierId][(int) $combinationId] = $quantity;
        }

        return $quantities;
    }

    /** The articles with a quantity to order: the ones the drafts already hold are listed, not counted. */
    private static function toOrderCount(ReplenishmentPlan $plan): int
    {
        $count = 0;

        foreach ($plan->groups as $group) {
            foreach ($group->items as $item) {
                if ($item->proposedQuantity > 0) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    /**
     * @param array<int, array{product_title: string, label: string, quantity_decimals: int, unit_code: string|null}> $labels
     * @param array<int, array<int, array{price: float|null, minimum: float|null, pack: float|null, supplier_ref: string|null, lead_days: int|null}>> $terms
     * @param array<int, string>                                                                                      $currencies
     * @param int|null                                                                                                $estimatedLeadDays the default lead time of the shop when it counts days, else null
     *
     * @return array<string, mixed>
     */
    private function group(ReplenishmentGroup $group, array $labels, array $terms, array $currencies, bool $showPrices, ?int $estimatedLeadDays): array
    {
        $lines = [];

        foreach ($group->items as $item) {
            $lines[] = $this->line($item, $labels[$item->productSaleElementsId] ?? null, $terms[$item->productSaleElementsId] ?? [], $group->supplierId, $showPrices, $estimatedLeadDays);
        }

        return [
            'key' => null === $group->supplierId ? self::WITHOUT_SUPPLIER : (string) $group->supplierId,
            'supplier_id' => $group->supplierId,
            'name' => $group->supplierName,
            'currency_code' => null === $group->currencyId ? null : ($currencies[$group->currencyId] ?? null),
            'closure' => $group->closure,
            'order_before' => $group->orderBefore,
            'total' => $showPrices ? (float) $group->total() : null,
            'free_shipping' => $showPrices && null !== $group->freeShippingAmount ? (float) $group->freeShippingAmount : null,
            'remaining' => $showPrices && null !== $group->remainingForFreeShipping() ? (float) $group->remainingForFreeShipping() : null,
            'lines' => $lines,
        ];
    }

    /**
     * @param array{product_title: string, label: string, quantity_decimals: int, unit_code: string|null}|null $label
     * @param array<int, array{price: float|null, minimum: float|null, pack: float|null, supplier_ref: string|null, lead_days: int|null}> $terms the terms of each supplier it may be ordered from
     * @param int|null $estimatedLeadDays the default lead time of the shop when it counts days, else null
     *
     * @return array<string, mixed>
     */
    private function line(ReplenishmentItem $item, ?array $label, array $terms, ?int $supplierId, bool $showPrices, ?int $estimatedLeadDays): array
    {
        $decimals = $label['quantity_decimals'] ?? 0;
        $linked = [];
        // The days come from the default of the shop: shown as an estimate, with a way to the supplier.
        // As LeadTime::isEstimated() tells it; a core without the default never counts days unknown.
        $estimated = !$item->leadTime->known && $item->leadTime->days > 0;

        foreach ($item->linkedSuppliers as $id => $name) {
            $linked[] = ['id' => $id, 'name' => $name];
        }

        return [
            'id' => $item->productSaleElementsId,
            'product_id' => $item->productId,
            'title' => $label['product_title'] ?? $item->ref,
            'label' => $label['label'] ?? '',
            'ref' => $item->ref,
            'supplier_ref' => $item->supplierRef,
            'decimals' => $decimals,
            'unit_code' => $label['unit_code'] ?? null,
            'step' => $decimals > 0 ? 10 ** -$decimals : 1,
            'stock' => $item->stock,
            'threshold' => $item->threshold,
            'expected' => $item->expected->ordered(),
            'in_draft' => $item->expected->inDraft,
            'per_day' => $item->forecast->perDay,
            'forecast_method' => $item->forecast->method->value,
            'forecast_fallback' => $item->forecast->fallbackReason,
            'lead_days' => $item->leadTime->known || $estimated ? $item->leadTime->days : null,
            'lead_estimated' => $estimated,
            'arrival_on' => $item->arrivalOn,
            'quantity' => $item->proposedQuantity,
            'minimum' => $item->minimumQuantity,
            'pack' => $item->packQuantity,
            'unit_price' => $showPrices && null !== $item->unitPrice ? (float) $item->unitPrice : null,
            'supplier_id' => $supplierId,
            'linked' => $linked,
            'terms' => $this->termsOf($terms, $showPrices, $estimatedLeadDays),
            'needed_quantity' => self::neededQuantity($item, $decimals),
            'checked' => null !== $supplierId && $item->proposedQuantity > 0,
        ];
    }

    /**
     * The terms of each supplier a line may be ordered from, by supplier id, as the screen script
     * reads them when the supplier of the line changes.
     *
     * @param array<int, array{price: float|null, minimum: float|null, pack: float|null, supplier_ref: string|null, lead_days: int|null}> $terms
     * @param int|null $estimatedLeadDays the default lead time of the shop when it counts days, else null
     *
     * @return array<int, array<string, mixed>>
     */
    private function termsOf(array $terms, bool $showPrices, ?int $estimatedLeadDays): array
    {
        $shown = [];

        foreach ($terms as $supplierId => $term) {
            $shown[$supplierId] = [
                'price' => $showPrices ? $term['price'] : null,
                'minimum' => $term['minimum'],
                'pack' => $term['pack'],
                'supplierRef' => $term['supplier_ref'],
                'leadDays' => $term['lead_days'] ?? $estimatedLeadDays,
                'leadEstimated' => null === $term['lead_days'] && null !== $estimatedLeadDays,
                'supplierUrl' => $this->router->generate('admin.supplier.view', ['id' => $supplierId]),
            ];
        }

        return $shown;
    }

    /**
     * What the line needs before the minimum and the pack of a supplier apply, as the core reckons it:
     * the screen raises it to the terms of the supplier chosen on the line, without a request.
     */
    private static function neededQuantity(ReplenishmentItem $item, int $decimals): float
    {
        $available = $item->stock + $item->expected->total;
        $quantity = max($item->need - $available, $item->threshold - $available + 10 ** -$decimals);

        return $quantity <= ExpectedQuantityReader::NOTHING ? 0.0 : round($quantity, 6);
    }

    /**
     * @return array<int, string>
     */
    private function currencyCodes(): array
    {
        $codes = [];

        foreach (CurrencyQuery::create()->find() as $currency) {
            $codes[(int) $currency->getId()] = (string) $currency->getCode();
        }

        return $codes;
    }
}
