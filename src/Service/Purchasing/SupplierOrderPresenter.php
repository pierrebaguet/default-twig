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
use BackOfficeDefaultTwigBundle\Repository\SupplierOrderRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Listing\LinkCell;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\RowAction;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Supplier\SupplierCalendar;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Domain\Purchasing\SupplierOrder\ReceptionProgress;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\SupplierOrder;

/**
 * What the supplier order screens show: the rows of the list, and the sheet of an order with its
 * lines, its totals, its receptions and what each action may do in its state.
 */
final readonly class SupplierOrderPresenter
{
    /** AdminResources::PURCHASE_PRICE, spelled out so the theme still boots on a core without it. */
    public const PRICE_RESOURCE = 'admin.purchase-price';

    private const int STORED_DECIMALS = 6;

    public function __construct(
        private SupplierOrderRepository $orders,
        private SupplierCalendar $calendar,
        private ReferenceCostProvider $costs,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private AdminAccessChecker $access,
        private PurchasingSupport $purchasing,
        private ExpectedQuantityReader $expected,
        private ReplenishmentRepository $replenishment,
    ) {
    }

    /**
     * @return array<string, string> the label of each state, by state
     */
    public function stateLabels(): array
    {
        return [
            'draft' => $this->translator->trans('Draft'),
            'sent' => $this->translator->trans('Sent'),
            'partially_received' => $this->translator->trans('Partially received'),
            'received' => $this->translator->trans('Fully received'),
            'closed' => $this->translator->trans('Closed'),
            'cancelled' => $this->translator->trans('Cancelled'),
        ];
    }

    /**
     * What the open orders bring of a product, for its sheet.
     *
     * @param list<array{order_id: int, ref: string, state: string, product_sale_elements_ref: string, still_expected: float, expected_on: ?string}> $lines
     *
     * @return list<array<string, mixed>>
     */
    public function productLines(array $lines, string $locale): array
    {
        $states = $this->stateLabels();

        return array_map(fn (array $line): array => [
            'order_id' => $line['order_id'],
            'ref' => $line['ref'],
            'draft' => 'draft' === $line['state'],
            'state_label' => $states[$line['state']] ?? $line['state'],
            'product_sale_elements_ref' => $line['product_sale_elements_ref'],
            'still_expected' => $line['still_expected'],
            'expected_on_label' => $this->date($line['expected_on'], $locale),
        ], $lines);
    }

    /**
     * What the open orders bring of each combination, as raw numbers: the Twig formats them.
     *
     * @param list<int> $combinationIds
     *
     * @return array<int, array{ordered: float, in_draft: float, decimals: int, unit_code: string|null}> by combination id
     */
    public function productQuantities(array $combinationIds, string $locale): array
    {
        $expected = $this->expected->forSaleElements($combinationIds);
        $labels = $this->replenishment->labels($combinationIds, $locale);
        $quantities = [];

        foreach ($expected as $id => $quantity) {
            $quantities[$id] = [
                'ordered' => $quantity->ordered(),
                'in_draft' => $quantity->inDraft,
                'decimals' => $labels[$id]['quantity_decimals'] ?? 0,
                'unit_code' => $labels[$id]['unit_code'] ?? null,
            ];
        }

        return $quantities;
    }

    /**
     * @param list<array<string, mixed>> $orders the rows of SupplierOrderRepository::search()
     *
     * @return list<array<string, mixed>>
     */
    public function rows(array $orders, string $locale): array
    {
        $labels = $this->stateLabels();
        $showPrices = $this->access->canView(self::PRICE_RESOURCE);
        $rows = [];

        foreach ($orders as $order) {
            $id = (int) $order['id'];
            $state = (string) $order['state'];
            $late = 1 === (int) $order['late'];
            $rows[] = [
                'id' => $id,
                'ref' => (string) $order['ref'],
                'ref_html' => LinkCell::html($this->urls->generate('admin.supplier_order.view', ['id' => $id]), (string) $order['ref']),
                'supplier' => (string) $order['supplier_name'],
                'state' => $late ? 'late' : $state,
                'state_label' => $late ? $this->translator->trans('Late') : ($labels[$state] ?? $state),
                'lines' => (int) $order['line_count'],
                'total' => $showPrices ? $this->money((float) $order['total'], (string) $order['currency_code'], $locale) : null,
                'sent_at' => $this->date($order['sent_at'], $locale),
                'expected_on' => $this->date($order['expected_on'], $locale),
                '_actions' => [
                    new RowAction(
                        kind: 'edit',
                        label: $this->translator->trans('Open'),
                        href: $this->urls->generate('admin.supplier_order.view', ['id' => $id]),
                        grantedAttribute: AccessManager::VIEW,
                        grantedSubject: SupplierOrderWriteGate::RESOURCE,
                    ),
                ],
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function sheet(SupplierOrder $order, string $locale): array
    {
        $id = (int) $order->getId();
        $state = SupplierOrderState::from((string) $order->getState());
        $supplier = $order->getSupplier();
        $currencyCode = (string) $order->getCurrency()->getCode();
        $lines = $this->lines($order, $locale, $currencyCode);

        $total = 0.0;
        foreach ($lines as $line) {
            $total += $line['total_value'];
        }

        $minimum = null !== $supplier->getMinimumOrderAmount() ? (float) $supplier->getMinimumOrderAmount() : null;
        $freeShipping = null !== $supplier->getFreeShippingAmount() ? (float) $supplier->getFreeShippingAmount() : null;
        $nextClosure = $this->calendar->nextClosure((int) $order->getSupplierId(), new \DateTimeImmutable());
        $receptions = $this->receptions($id, $locale);
        $standing = array_values(array_filter($receptions, static fn (array $reception): bool => !$reception['cancelled']));
        $hasReception = [] !== $standing;
        $labels = $this->stateLabels();
        $late = $state->isAwaitingGoods() && $this->isLate($lines);

        return [
            'order' => $order,
            'order_id' => $id,
            'supplier' => $supplier,
            'currency_code' => $currencyCode,
            'state' => $state->value,
            'state_label' => $labels[$state->value] ?? $state->value,
            'late' => $late,
            'is_draft' => SupplierOrderState::Draft === $state,
            'is_open' => $state->isOpen(),
            'awaits_goods' => $state->isAwaitingGoods(),
            'can_cancel' => $state->canMoveTo(SupplierOrderState::Cancelled),
            'can_close' => $state->canMoveTo(SupplierOrderState::Closed),
            'can_cancel_reception' => $hasReception && \in_array($state, [SupplierOrderState::PartiallyReceived, SupplierOrderState::Received], true),
            'resend_needed' => 1 === (int) $order->getResendNeeded(),
            'updates_restock_date' => 1 === (int) $order->getUpdatesRestockDate(),
            'lines' => $lines,
            'total' => $total,
            'total_label' => $this->money($total, $currencyCode, $locale),
            'minimum' => $minimum,
            'minimum_label' => null === $minimum ? null : $this->money($minimum, $currencyCode, $locale),
            'free_shipping' => $freeShipping,
            'free_shipping_label' => null === $freeShipping ? null : $this->money($freeShipping, $currencyCode, $locale),
            'below_minimum' => null !== $minimum && $total < $minimum,
            'left_for_free_shipping' => null === $freeShipping ? null : max(0.0, $freeShipping - $total),
            'left_for_free_shipping_label' => null === $freeShipping ? null : $this->money(max(0.0, $freeShipping - $total), $currencyCode, $locale),
            'next_closure' => $nextClosure,
            'next_closure_start_label' => null === $nextClosure ? '' : $this->date($nextClosure->startsOn, $locale),
            'next_closure_end_label' => null === $nextClosure ? '' : $this->date($nextClosure->endsOn, $locale),
            'receptions' => $receptions,
            'last_reception_id' => $hasReception ? $standing[0]['id'] : null,
            'last_reception_warnings' => $hasReception ? $this->lastReceptionWarnings($lines, $receptions) : [],
            'sent_at' => $this->date($order->getSentAt(), $locale),
            'expected_on' => $order->getExpectedOn('Y-m-d'),
            'acknowledged_on' => $order->getAcknowledgedOn('Y-m-d'),
            'acknowledged_on_label' => null === $order->getAcknowledgedOn() ? '' : $this->date($order->getAcknowledgedOn(), $locale),
            'acknowledgement_ref' => (string) $order->getAcknowledgementRef(),
            'has_confirmation' => null !== $order->getAcknowledgedOn() || null !== $order->getAcknowledgementRef() || [] !== array_filter($lines, static fn (array $line): bool => null !== $line['confirmed_quantity'] || null !== $line['confirmed_on']),
            'alert' => (string) $order->getAlert(),
            'source_order' => $this->sourceOrder($order),
            'store_email' => trim((string) ConfigQuery::getStoreEmail()),
            'show_prices' => $this->access->canView(self::PRICE_RESOURCE),
            'can_edit_prices' => $this->access->canUpdate(self::PRICE_RESOURCE),
            'can_update_purchase_price' => $this->costs->hasPurchasePriceColumn() && $this->access->canUpdate(self::PRICE_RESOURCE),
            'receive_ean_map' => $this->eanMap($lines),
        ];
    }

    /**
     * The customer order of a draft on a core that still carries it on the supplier order; with
     * the links to the lines it is each line that names its customer orders, so none here.
     *
     * @return array{id: int, ref: string}|null
     */
    private function sourceOrder(SupplierOrder $order): ?array
    {
        if ($this->purchasing->hasSaleLineLinks()) {
            return null;
        }

        $id = (int) ($order->toArray()['OrderId'] ?? 0);
        if ($id <= 0) {
            return null;
        }

        return ['id' => $id, 'ref' => (string) (OrderQuery::create()->findPk($id)?->getRef() ?? $id)];
    }

    /**
     * @param int|null $maximumDecimals more decimals than the currency has, for a price agreed below the cent
     */
    public function money(float $amount, string $currencyCode, string $locale, ?int $maximumDecimals = null): string
    {
        $formatter = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);

        if ('' !== $currencyCode && null !== $maximumDecimals) {
            $formatter->setTextAttribute(\NumberFormatter::CURRENCY_CODE, $currencyCode);
            $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $maximumDecimals);
        }

        $formatted = '' === $currencyCode ? false : $formatter->formatCurrency($amount, $currencyCode);

        return false === $formatted ? number_format($amount, 2, '.', ' ').' '.$currencyCode : $formatted;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(SupplierOrder $order, string $locale, string $currencyCode): array
    {
        $lines = [];
        $rows = $this->orders->lines((int) $order->getId());
        $askedBy = $this->purchasing->hasSaleLineLinks()
            ? $this->orders->customerOrdersOfLines(array_map(static fn (array $row): int => (int) $row['line']->getId(), $rows))
            : [];

        foreach ($rows as $row) {
            $line = $row['line'];
            $quantity = (float) $line->getQuantity();
            $price = null === $line->getUnitPrice() ? null : (float) $line->getUnitPrice();
            $confirmed = null === $line->getConfirmedQuantity() ? null : (float) $line->getConfirmedQuantity();
            $stillExpected = ReceptionProgress::stillExpected($line);
            $dueOn = $line->getConfirmedOn('Y-m-d') ?? $line->getExpectedOn('Y-m-d');
            $lines[] = [
                'id' => (int) $line->getId(),
                'sale_elements_id' => $line->getProductSaleElementsId(),
                'deleted' => null === $line->getProductSaleElementsId(),
                'ref' => (string) $line->getProductSaleElementsRef(),
                'supplier_ref' => (string) $line->getSupplierRef(),
                'title' => (string) $line->getTitle(),
                'ean' => $row['ean'],
                'stock' => $row['stock'],
                'quantity' => $quantity,
                'quantity_label' => self::number($quantity),
                'unit_price' => null === $price ? '' : self::decimal((string) $line->getUnitPrice()),
                'unit_price_label' => null === $price ? '-' : $this->money($price, $currencyCode, $locale, self::STORED_DECIMALS),
                'total_value' => $quantity * ($price ?? 0.0),
                'total_label' => $this->money($quantity * ($price ?? 0.0), $currencyCode, $locale),
                'confirmed_quantity' => $confirmed,
                'confirmed_quantity_label' => null === $confirmed ? '' : self::number($confirmed),
                'confirmed_on' => $line->getConfirmedOn('Y-m-d'),
                'expected_on' => $line->getExpectedOn('Y-m-d'),
                'planned_on_label' => $this->date($line->getExpectedOn(), $locale),
                'expected_on_label' => $this->date($line->getConfirmedOn() ?? $line->getExpectedOn(), $locale),
                'gap' => (null !== $confirmed && abs($confirmed - $quantity) > ExpectedQuantityReader::NOTHING)
                    || (null !== $line->getConfirmedOn() && null !== $line->getExpectedOn() && $line->getConfirmedOn('Y-m-d') !== $line->getExpectedOn('Y-m-d')),
                'received' => (float) $line->getReceivedQuantity(),
                'still_expected' => $stillExpected,
                'surplus' => ReceptionProgress::surplus($line),
                'late' => $stillExpected > ExpectedQuantityReader::NOTHING && null !== $dueOn && $dueOn < date('Y-m-d'),
                'customer_orders' => array_map(fn (array $asked): array => [
                    'ref' => $asked['ref'],
                    'quantity_label' => self::number($asked['quantity']),
                    'url' => $this->urls->generate('admin.order.update.view', ['order_id' => $asked['id']]),
                ], $askedBy[(int) $line->getId()] ?? []),
            ];
        }

        return $lines;
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private function isLate(array $lines): bool
    {
        return [] !== array_filter($lines, static fn (array $line): bool => true === $line['late']);
    }

    /**
     * The reception ean of each line a scanner can add one to: the page keeps this table.
     *
     * @param list<array<string, mixed>> $lines
     *
     * @return array<string, int> line id by EAN code
     */
    private function eanMap(array $lines): array
    {
        $map = [];

        foreach ($lines as $line) {
            if (!$line['deleted'] && null !== $line['ean']) {
                $map[(string) $line['ean']] = (int) $line['id'];
            }
        }

        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function receptions(int $orderId, string $locale): array
    {
        $receptions = [];

        foreach ($this->orders->receptions($orderId) as $reception) {
            $receptions[] = [
                'id' => (int) $reception->getId(),
                'received_at' => $this->dateTime($reception->getReceivedAt(), $locale),
                'author' => $this->authorOf($reception->getAdmin()),
                'cancelled' => null !== $reception->getCancelledAt(),
                'cancelled_at' => $this->dateTime($reception->getCancelledAt(), $locale),
                'cancelled_by' => $this->authorOf($reception->getCancelledByAdmin()),
                'quantities' => $this->orders->receptionQuantities((int) $reception->getId()),
            ];
        }

        return $receptions;
    }

    /**
     * The articles whose stock is under what the last standing reception brought in: taking it
     * back leaves them below zero or sold.
     *
     * @param list<array<string, mixed>> $lines
     * @param list<array<string, mixed>> $receptions
     *
     * @return list<array{title: string, stock: float, received: float}>
     */
    private function lastReceptionWarnings(array $lines, array $receptions): array
    {
        $last = null;
        foreach ($receptions as $reception) {
            if (!$reception['cancelled']) {
                $last = $reception;

                break;
            }
        }

        if (null === $last) {
            return [];
        }

        $warnings = [];
        foreach ($lines as $line) {
            $received = $last['quantities'][$line['id']] ?? null;

            if (null !== $received && null !== $line['stock'] && $line['stock'] < $received) {
                $warnings[] = ['title' => $line['ref'].' '.$line['title'], 'stock' => (float) $line['stock'], 'received' => (float) $received];
            }
        }

        return $warnings;
    }

    private function authorOf(?object $admin): string
    {
        if (null === $admin) {
            return '-';
        }

        /** @var \Thelia\Model\Admin $admin */
        $name = trim($admin->getFirstname().' '.$admin->getLastname());

        return '' === $name ? (string) $admin->getLogin() : $name;
    }

    private function date(mixed $value, string $locale): string
    {
        if (null === $value || '' === $value) {
            return '-';
        }

        $date = $value instanceof \DateTimeInterface ? $value : new \DateTimeImmutable((string) $value);
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE);

        return false === $formatter->format($date) ? $date->format('Y-m-d') : (string) $formatter->format($date);
    }

    private function dateTime(?\DateTimeInterface $moment, string $locale): string
    {
        return null === $moment ? '-' : (string) (new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::SHORT))->format($moment);
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }

    private static function decimal(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
