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

namespace BackOfficeDefaultTwigBundle\Service\Order;

use BackOfficeDefaultTwigBundle\Repository\ModuleRepository;
use BackOfficeDefaultTwigBundle\Repository\OrderRepository;
use BackOfficeDefaultTwigBundle\Service\Customer\CustomerCell;
use BackOfficeDefaultTwigBundle\Service\I18n\CountryStateProvider;
use BackOfficeDefaultTwigBundle\Service\I18n\LocalizedDate;
use BackOfficeDefaultTwigBundle\Service\I18n\MoneyFormatter;
use BackOfficeDefaultTwigBundle\Service\Pdf\OrderPickingSlipRenderer;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\RowAction;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Order\Service\OrderStatusTransitionGuard;
use Thelia\Model\Module;
use Thelia\Model\Order;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;

/**
 * Maps an Order model to the DataTable row shape used by `order/list.html.twig`.
 * Keeps the controller thin and the formatting logic (status colour, total
 * with currency symbol, customer block, date display) in a single place.
 */
final readonly class OrderListRowPresenter
{
    private const RESOURCE = 'admin.order';
    private const DETAIL_ROUTE = 'admin.order.update.view';
    private const CUSTOMER_ROUTE = 'admin.customer.update.view';
    private const INVOICE_PDF_ROUTE = 'admin.order.pdf.invoice';
    private const DELIVERY_PDF_ROUTE = 'admin.order.pdf.delivery';
    private const PICKING_SLIP_PDF_ROUTE = 'admin.order.pdf.preparation';
    private const CANCEL_FROM_LIST_ROUTE = 'admin.order.list.cancel';
    private const FALLBACK_STATUS_COLOR = '#6c757d';
    private const TOOLTIP_MAX_LINES = 10;

    /** Configuration variable: 1 shows the order id in the list instead of its reference. */
    public const SHOWS_ORDER_ID = ConfiguredOrderListNumber::SHOWS_ORDER_ID;

    public function __construct(
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private OrderRepository $orderRepository,
        private ModuleRepository $moduleRepository,
        private OrderStatusTransitionGuard $transitionGuard,
        private OrderSaleUnits $saleUnits,
        private MoneyFormatter $money,
        private SecurityContext $securityContext,
        private CountryStateProvider $countries,
        private OrderPickingSlipRenderer $pickingSlip,
        private UnpaidFollowupThreshold $unpaidThreshold,
        private OrderListNumber $orderListNumber,
    ) {
    }

    /**
     * A whole page of order rows, reading per-page figures once instead of once per
     * row: the number of lines, the amount, and the module titles. A list of 25
     * orders used to spend 25 count queries, 25 total queries and a title query per
     * distinct module on top of the page itself.
     *
     * @param iterable<Order> $orders
     * @param bool            $linkCustomers false when the administrator may not open the customer sheets
     *
     * @return list<array<string, mixed>>
     */
    public function presentAll(iterable $orders, string $locale, bool $linkCustomers = true): array
    {
        $page = [];
        $orderIds = [];
        foreach ($orders as $order) {
            $page[] = $order;
            $orderIds[] = (int) $order->getId();
        }

        if ($page === []) {
            return [];
        }

        $itemCounts = $this->orderRepository->countItemsByOrder($orderIds);
        // An order without lines still gets its entry, so it is not read again on its own.
        $itemLines = $this->orderRepository->findLinesByOrder($orderIds) + array_fill_keys($orderIds, []);
        $totals = $this->orderRepository->findTotalAmountByOrder($orderIds);
        $moduleTitles = $this->moduleRepository->findLocalizedTitles($locale);
        $saleUnitTitles = $this->saleUnits->titlesById($locale);
        $preorderOrderIds = $this->orderRepository->findPreorderOrderIds($orderIds);

        $unpaidAge = $this->unpaidThreshold->current();

        $rows = [];
        foreach ($page as $order) {
            $rows[] = $this->present($order, $locale, $itemCounts, $totals, $moduleTitles, $saleUnitTitles, $preorderOrderIds, $itemLines, $linkCustomers, $unpaidAge);
        }

        return $rows;
    }

    /**
     * @param array<int, int>                                                                                                $itemCounts       number of lines per order id, when the caller has them
     * @param array<int, float>                                                                                              $totals           amount per order id, when the caller has them
     * @param array<int, ?string>                                                                                            $moduleTitles     module titles per module id, when the caller has them
     * @param array<int, string>                                                                                             $saleUnitTitles   sale unit titles per sale unit id, when the caller has them
     * @param list<int>                                                                                                      $preorderOrderIds the orders of the page that hold a preorder line
     * @param array<int, list<array{ref: string, title: string, attributes: list<array{attribute: string, value: string}>}>> $itemLines        lines per order id, when the caller has them
     * @param bool                                                                                                           $linkCustomer     false when the administrator may not open the customer sheet
     * @param ?UnpaidOrderAge                                                                                                $unpaidAge        age from which an unpaid order is urgent, when the caller has it
     *
     * @return array<string, mixed>
     */
    public function present(Order $order, string $locale, array $itemCounts = [], array $totals = [], array $moduleTitles = [], array $saleUnitTitles = [], array $preorderOrderIds = [], array $itemLines = [], bool $linkCustomer = true, ?UnpaidOrderAge $unpaidAge = null): array
    {
        $orderId = (int) $order->getId();
        $status = OrderStatusQuery::create()->findPk((int) $order->getStatusId());
        $status?->setLocale($locale);

        // The module is gone once it has been deleted; the order then names it with the title
        // it froze at that moment.
        $paymentTitle = $this->moduleTitle(
            $order->getPaymentModuleId(),
            $moduleTitles,
            $locale,
            $order->getModuleRelatedByPaymentModuleId(...),
        ) ?? $order->getPaymentModuleTitle();
        $deliveryTitle = $this->moduleTitle(
            $order->getDeliveryModuleId(),
            $moduleTitles,
            $locale,
            $order->getModuleRelatedByDeliveryModuleId(...),
        ) ?? $order->getDeliveryModuleTitle();

        $urgentAfterHours = ($unpaidAge ?? $this->unpaidThreshold->current())->hoursFor($order->getPaymentModuleId());
        $isUrgent = $this->isUrgent($order, $status, $urgentAfterHours);
        $cancelStatus = OrderStatusQuery::getCancelledStatus();
        $cancelStatusId = $cancelStatus !== null ? (int) $cancelStatus->getId() : 0;
        $isCanceled = $cancelStatusId > 0 && (int) $order->getStatusId() === $cancelStatusId;
        // The graph decides whether canceling is offered at all; it is memoized for the request.
        // An order on hold for capture is cancelled only with the capture right, which the core
        // asks to release its authorization; the status stands for the journal here, read once
        // per order on the sheet rather than once per row.
        $canCancel = $cancelStatusId > 0 && !$isCanceled && $this->transitionGuard->isAllowed((int) $order->getStatusId(), $cancelStatusId)
            && (OrderStatus::CODE_AWAITING_CAPTURE !== $status?->getCode()
                || $this->securityContext->isGranted(['ADMIN'], [AdminResources::ORDER_PAYMENT_CAPTURE], [], [AccessManager::CREATE]));

        $items = $this->renderItems($orderId, $itemCounts, $preorderOrderIds, $itemLines);
        $amount = $this->formatAmount($order, $totals, $locale);

        return [
            'id' => $orderId,
            'ref' => (string) $order->getRef(),
            'order_html' => $this->renderOrder(
                $order,
                $isUrgent ? $urgentAfterHours : null,
                $this->urls->generate(self::DETAIL_ROUTE, ['order_id' => $orderId]),
                $locale,
            ),
            'status' => (string) ($status?->getTitle() ?? '-'),
            // Carried by the selection checkbox, so the bulk toolbar can narrow its
            // targets to what the graph allows from every ticked order.
            'status_id' => (int) $order->getStatusId(),
            'status_code' => (string) ($status?->getCode() ?? ''),
            'status_color' => (string) ($status?->getColor() ?: self::FALLBACK_STATUS_COLOR),
            'customer_html' => $this->renderCustomer($order, $locale, $linkCustomer),
            'items_html' => $items,
            'payment_delivery_html' => $this->renderModule($paymentTitle, 'bi-credit-card')
                .'<div class="mt-1">'.$this->renderDelivery($order, $deliveryTitle).'</div>',
            'amount' => $amount,
            'total_html' => $this->renderTotal($amount, $items),
            'sale_unit' => $this->saleUnitTitle($order, $saleUnitTitles, $locale),
            'is_urgent' => $isUrgent,
            '_row_class' => $isUrgent ? 'bo-order-row--urgent' : '',
            '_actions' => $this->buildActions($orderId, $canCancel, (string) $order->getRef(), $this->hasInvoice($order)),
        ];
    }

    /**
     * Empty for a national order, and on a single shop.
     *
     * @param array<int, string> $saleUnitTitles
     */
    private function saleUnitTitle(Order $order, array $saleUnitTitles, string $locale): string
    {
        $saleUnitId = $order->getSaleUnitId();
        if (null === $saleUnitId) {
            return '';
        }

        return $saleUnitTitles[$saleUnitId] ?? (string) $this->saleUnits->titleOf($order, $locale);
    }

    /**
     * The number of the order, linked to its sheet, with the date it was placed underneath.
     * The number is the reference unless the shop lists its orders otherwise (OrderListNumber):
     * the reference then stays over the link.
     */
    private function renderOrder(Order $order, ?int $urgentAfterHours, string $href, string $locale): string
    {
        $date = '<div class="text-muted small">'.$this->renderDate($order, $locale).'</div>';
        $ref = (string) $order->getRef();
        $number = $this->orderListNumber->of($order);
        $link = $number !== $ref
            ? \sprintf(
                '<a href="%s" class="fw-semibold text-decoration-none" data-testid="bo-order-ref-link" title="%s">%s</a>',
                htmlspecialchars($href),
                htmlspecialchars($ref),
                htmlspecialchars($number),
            )
            : \sprintf(
                '<a href="%s" class="fw-semibold text-decoration-none" data-testid="bo-order-ref-link">%s</a>',
                htmlspecialchars($href),
                htmlspecialchars($ref),
            );

        if (null === $urgentAfterHours) {
            return $link.$date;
        }

        $tooltip = $this->translator->trans('Unpaid for more than %hours% hours - follow up needed', ['%hours%' => $urgentAfterHours]);

        return \sprintf(
            '<span class="bo-order-urgent" data-bs-toggle="tooltip" data-bs-placement="right" title="%s"><i class="bi bi-exclamation-triangle-fill text-danger me-1" aria-hidden="true"></i>%s</span>',
            htmlspecialchars($tooltip),
            $link,
        ).$date;
    }

    private function renderCustomer(Order $order, string $locale, bool $linkCustomer): string
    {
        $customer = $order->getCustomer();
        if ($customer === null) {
            return '<span class="text-muted fst-italic">'.htmlspecialchars($this->translator->trans('Anonymous')).'</span>';
        }

        // The countries are read once per request, titles included, instead of once per row.
        $country = $this->countries->countriesById($locale)[(int) $order->getOrderAddressRelatedByDeliveryOrderAddressId()?->getCountryId()] ?? null;

        // The name opens the customer sheet, as in the Smarty list, for an administrator allowed to read it:
        // the controller checks the right once, a check per row would read the permissions of a profile on each one.
        return CustomerCell::html(
            $linkCustomer ? $this->urls->generate(self::CUSTOMER_ROUTE, ['customer_id' => (int) $customer->getId()]) : null,
            (string) $customer->getFirstname(),
            (string) $customer->getLastname(),
            (string) $customer->getEmail(),
            $country['iso'] ?? null,
            $country['title'] ?? '',
            compact: true,
        );
    }

    /**
     * The amount of the order, with its number of lines underneath: the figure the list
     * is read for comes first, the lines no longer take a column of their own.
     */
    private function renderTotal(string $amount, string $items): string
    {
        return \sprintf(
            '<div class="fw-semibold"><span dir="ltr">%s</span></div><div class="small">%s</div>',
            htmlspecialchars($amount),
            $items,
        );
    }

    /**
     * The number of lines, with the lines themselves in a tooltip: reference, title
     * and the combination chosen, one per line.
     *
     * @param array<int, int>                                                                                                $itemCounts
     * @param list<int>                                                                                                      $preorderOrderIds
     * @param array<int, list<array{ref: string, title: string, attributes: list<array{attribute: string, value: string}>}>> $itemLines
     */
    private function renderItems(int $orderId, array $itemCounts, array $preorderOrderIds, array $itemLines): string
    {
        $count = \array_key_exists($orderId, $itemCounts)
            ? $itemCounts[$orderId]
            : $this->orderRepository->countItemsForOrder($orderId);
        $label = $this->translator->trans(
            $count === 1 ? '%count% article' : '%count% articles',
            ['%count%' => $count],
        );

        $content = htmlspecialchars($label);

        $lines = \array_key_exists($orderId, $itemLines)
            ? $itemLines[$orderId]
            : ($this->orderRepository->findLinesByOrder([$orderId])[$orderId] ?? []);
        // Plain text, one line each: the tooltip keeps the line breaks without HTML.
        $items = $lines === []
            ? '<span class="text-body-secondary bo-order-items">'.$content.'</span>'
            : \sprintf(
                '<span class="text-body-secondary bo-order-items" tabindex="0" data-bs-toggle="tooltip" data-bs-custom-class="bo-order-items-tooltip" title="%s">%s</span>',
                htmlspecialchars($this->describeLines($lines)),
                $content,
            );

        if (!\in_array($orderId, $preorderOrderIds, true)) {
            return $items;
        }

        return $items.\sprintf(
            '<div class="mt-1"><span class="badge text-bg-warning bo-order-preorder" data-testid="bo-order-preorder-badge"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>%s</span>',
            htmlspecialchars($this->translator->trans('Preorder')),
        ).'</div>';
    }

    /**
     * @param non-empty-list<array{ref: string, title: string, attributes: list<array{attribute: string, value: string}>}> $lines
     */
    private function describeLines(array $lines): string
    {
        $descriptions = [];
        foreach (\array_slice($lines, 0, self::TOOLTIP_MAX_LINES) as $line) {
            $description = $this->translator->trans('Ref.: %ref% - %title%', ['%ref%' => $line['ref'], '%title%' => $line['title']]);
            foreach ($line['attributes'] as $attribute) {
                $description .= ' - '.$this->translator->trans('%attribute%: %value%', ['%attribute%' => $attribute['attribute'], '%value%' => $attribute['value']]);
            }
            $descriptions[] = $description;
        }

        $hidden = \count($lines) - self::TOOLTIP_MAX_LINES;
        if ($hidden > 0) {
            $descriptions[] = $this->translator->trans('and %count% more', ['%count%' => $hidden]);
        }

        return implode("\n", $descriptions);
    }

    private function renderModule(?string $title, string $icon): string
    {
        $trimmed = trim((string) $title);
        if ($trimmed === '') {
            return '<span class="text-muted">-</span>';
        }

        return \sprintf(
            '<span class="bo-order-module"><i class="bi %s me-1" aria-hidden="true"></i>%s</span>',
            htmlspecialchars($icon),
            htmlspecialchars($trimmed),
        );
    }

    private function renderDelivery(Order $order, ?string $deliveryTitle): string
    {
        $base = $this->renderModule($deliveryTitle, 'bi-truck');
        $tracking = trim((string) $order->getDeliveryRef());
        if ($tracking === '') {
            return $base;
        }

        return $base.\sprintf(
            '<div class="text-muted small mt-1"><i class="bi bi-upc-scan me-1" aria-hidden="true"></i>%s</div>',
            htmlspecialchars($tracking),
        );
    }

    private function renderDate(Order $order, string $locale): string
    {
        $createdAt = $order->getCreatedAt();
        if ($createdAt === null) {
            return '<span class="text-muted">-</span>';
        }

        return \sprintf(
            '<time datetime="%s">%s</time>',
            htmlspecialchars($createdAt->format(\DateTimeInterface::ATOM)),
            htmlspecialchars(LocalizedDate::minute($createdAt, $locale)),
        );
    }

    /**
     * @param array<int, float> $totals
     */
    private function formatAmount(Order $order, array $totals, string $locale): string
    {
        $amount = $totals[(int) $order->getId()] ?? (float) $order->getTotalAmount();

        return $this->money->format($amount, $locale, $order->getCurrency()->getCode());
    }

    /**
     * The title the module carries today, or null when the module is gone or has no
     * title in this locale. A caller presenting a whole page hands over the titles
     * it read in one query; a caller presenting a single order lets the order walk
     * to its module, which the list query has already joined in.
     *
     * @param array<int, ?string> $moduleTitles
     * @param callable(): ?Module $readModule
     */
    private function moduleTitle(?int $moduleId, array $moduleTitles, string $locale, callable $readModule): ?string
    {
        if ($moduleId !== null && \array_key_exists($moduleId, $moduleTitles)) {
            return $moduleTitles[$moduleId];
        }

        $module = $readModule();
        $module?->setLocale($locale);

        return $module?->getTitle();
    }

    private function isUrgent(Order $order, ?OrderStatus $status, int $afterHours): bool
    {
        // An authorized payment waits for the merchant to capture it: the customer owes nothing.
        if (OrderStatus::CODE_NOT_PAID !== $status?->getEffectiveCode() || OrderStatus::CODE_AWAITING_CAPTURE === $status->getCode()) {
            return false;
        }
        $createdAt = $order->getCreatedAt();
        if ($createdAt === null) {
            return false;
        }
        $hoursOld = (time() - $createdAt->getTimestamp()) / 3600;

        return $hoursOld >= $afterHours;
    }

    /**
     * Same rule as the order sheet: the invoice date is set when the order is paid, before that
     * the PDF has neither date nor number.
     */
    private function hasInvoice(Order $order): bool
    {
        return $order->isPaid(false) || null !== $order->getInvoiceDate();
    }

    /**
     * Behind a single button at the end of the row. The reference opens the order too; the
     * menu keeps that entry for whoever looked for it among the actions.
     *
     * @return list<RowAction>
     */
    private function buildActions(int $orderId, bool $canCancel, string $orderRef, bool $hasInvoice): array
    {
        $actions = [
            new RowAction(
                kind: 'view',
                label: $this->translator->trans('View order'),
                href: $this->urls->generate(self::DETAIL_ROUTE, ['order_id' => $orderId]),
                grantedAttribute: AccessManager::VIEW,
                grantedSubject: self::RESOURCE,
                inMenu: true,
            ),
            new RowAction(
                kind: 'delivery-slip',
                label: $this->translator->trans('Download delivery slip PDF'),
                href: $this->urls->generate(self::DELIVERY_PDF_ROUTE, ['order_id' => $orderId, 'browser' => 1]),
                grantedAttribute: AccessManager::VIEW,
                grantedSubject: self::RESOURCE,
                inMenu: true,
            ),
        ];

        // A PDF theme without a preparation document has no slip to give: the action would only fail.
        if ($this->pickingSlip->isAvailable()) {
            $actions[] = new RowAction(
                kind: 'picking-slip',
                label: $this->translator->trans('Picking slip'),
                href: $this->urls->generate(self::PICKING_SLIP_PDF_ROUTE, ['order_id' => $orderId, 'browser' => 1]),
                grantedAttribute: AccessManager::VIEW,
                grantedSubject: self::RESOURCE,
                inMenu: true,
            );
        }

        if ($hasInvoice) {
            array_splice($actions, 1, 0, [new RowAction(
                kind: 'invoice',
                label: $this->translator->trans('Download invoice PDF'),
                href: $this->urls->generate(self::INVOICE_PDF_ROUTE, ['order_id' => $orderId, 'browser' => 1]),
                grantedAttribute: AccessManager::VIEW,
                grantedSubject: self::RESOURCE,
                inMenu: true,
            )]);
        }

        if ($canCancel) {
            $actions[] = new RowAction(
                kind: 'cancel',
                label: $this->translator->trans('Cancel order'),
                modalTarget: '#order-cancel-modal',
                grantedAttribute: AccessManager::UPDATE,
                grantedSubject: self::RESOURCE,
                dataAttributes: [
                    'order-id' => $orderId,
                    'order-ref' => $orderRef,
                    'order-cancel-url' => $this->urls->generate(self::CANCEL_FROM_LIST_ROUTE, ['order_id' => $orderId]),
                ],
                inMenu: true,
            );
        }

        return $actions;
    }
}
