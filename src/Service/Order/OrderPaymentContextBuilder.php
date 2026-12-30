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

use BackOfficeDefaultTwigBundle\Repository\OrderPaymentTransactionRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\Enum\RefundReason;
use Thelia\Domain\Payment\Service\CurrencyMinorUnit;
use Thelia\Domain\Payment\Service\PaymentAmount;
use Thelia\Domain\Payment\Service\PaymentCaptureService;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Domain\Payment\Service\PaymentTransactionTotalsReader;
use Thelia\Model\Order;

/**
 * Composes the payment journal part of the order sheet: the movements, what they add
 * up to, and whether this administrator may capture what the authorization still holds.
 *
 * Everything it returns is empty while the admin lacks the orders permission, the
 * same shape the history and returns blocks use, so the sheet shows no block rather
 * than failing.
 */
final readonly class OrderPaymentContextBuilder
{
    private const ADMIN_ROLE = 'ADMIN';

    public function __construct(
        private OrderPaymentTransactionRepository $transactions,
        private OrderPaymentLinePresenter $presenter,
        private PaymentTransactionTotalsReader $totalsReader,
        private PaymentCaptureService $captureService,
        private PaymentRefundService $refundService,
        #[Autowire(service: 'translator')]
        private TranslatorInterface $translator,
        private AdminAccessChecker $access,
        private SecurityContext $securityContext,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Order $order, string $locale): array
    {
        if (!$this->access->canView(AdminResources::ORDER)) {
            return [
                'payment_journal_enabled' => false,
                'payment_journal' => [],
                'payment_paid_by_hand' => false,
                'payment_totals' => null,
                'payment_hold_notice' => false,
                'payment_supports_capture' => false,
                'payment_can_capture' => false,
                'payment_captures_once' => false,
                'payment_can_settle' => [],
                'payment_can_refund' => false,
                'payment_refund_mode' => 'offline',
                'payment_refund_in_full' => false,
                'payment_refund_reasons' => [],
                'payment_decimals' => 2,
                'payment_step' => '0.01',
            ];
        }

        $orderId = (int) $order->getId();
        $totals = $this->totalsReader->forOrder($orderId);
        $supportsCapture = $this->captureService->supportsCapture($order);

        // Taking money is a right of its own: an administrator who edits orders all day
        // does not thereby capture payments.
        $mayCapture = $this->securityContext->isGranted(
            [self::ADMIN_ROLE],
            [AdminResources::ORDER_PAYMENT_CAPTURE],
            [],
            [AccessManager::CREATE],
        );

        $mayRefund = $this->securityContext->isGranted(
            [self::ADMIN_ROLE],
            [AdminResources::ORDER_PAYMENT_REFUND],
            [],
            [AccessManager::CREATE],
        );

        $currencyCode = $order->getCurrency()->getCode();
        // What is left as the module takes it: nothing more once a single capture was asked.
        $leftToCapture = $this->captureService->leftToCapture($order);
        // What the dialog offers to give back: collected and not refunded yet, rounded down to
        // the smallest coin.
        $refundable = CurrencyMinorUnit::floor($totals->refundable(), $currencyCode);
        // Amounts read and typed in the smallest coin of the order currency: none for the
        // yen, three for the Kuwaiti dinar.
        $decimals = CurrencyMinorUnit::decimalsOf($currencyCode);

        $journal = $this->presenter->presentAll($this->transactions->findJournalOfOrder($orderId), $locale);

        return [
            'payment_journal_enabled' => true,
            'payment_journal' => $journal,
            'payment_paid_by_hand' => $this->isPaidByHandOnly($journal),
            'payment_totals' => [
                'has_authorization' => $totals->hasAuthorization(),
                'authorized' => PaymentAmount::toFloat($totals->authorized),
                'captured' => PaymentAmount::toFloat($totals->captured),
                'pending_capture' => PaymentAmount::toFloat($totals->pendingCapture),
                'voided' => PaymentAmount::toFloat($totals->voided),
                'refunded' => PaymentAmount::toFloat($totals->refunded),
                'remaining' => PaymentAmount::toFloat($leftToCapture),
                // Rounded down to the smallest coin: what the dialog offers never goes past
                // what the authorization holds, which the core would refuse.
                'capturable' => PaymentAmount::toFloat(CurrencyMinorUnit::floor($leftToCapture, $currencyCode)),
                'refundable' => PaymentAmount::toFloat($refundable),
            ],
            // Marking such an order paid by hand takes nothing from the buyer: the money
            // is taken by a capture, at the provider.
            'payment_hold_notice' => PaymentAmount::isPositive($leftToCapture) && !$order->isPaid(false),
            'payment_supports_capture' => $supportsCapture,
            // A provider taking a single capture lets the rest go with it: the dialog says so.
            'payment_captures_once' => $supportsCapture && $this->captureService->capturesOnce($order),
            'payment_can_capture' => $supportsCapture && $mayCapture && PaymentAmount::isPositive(CurrencyMinorUnit::floor($leftToCapture, $currencyCode)),
            // Recording by hand the outcome of a line the provider never confirmed is a
            // decision on the money too: the right that made the movement, by type of line.
            'payment_can_settle' => $this->settleableTypes([
                AdminResources::ORDER_PAYMENT_CAPTURE => $mayCapture,
                AdminResources::ORDER_PAYMENT_REFUND => $mayRefund,
            ]),
            'payment_decimals' => $decimals,
            'payment_step' => $decimals === 0 ? '1' : '0.'.str_repeat('0', $decimals - 1).'1',
            // Giving money back is a right of its own; the module decides whether it goes
            // through the provider or is recorded as made outside it.
            'payment_can_refund' => $mayRefund && PaymentAmount::isPositive($refundable),
            'payment_refund_mode' => $this->refundService->supportsRefund($order) ? 'online' : 'offline',
            // The provider gives this payment back whole or not at all, for now: the dialog offers that.
            'payment_refund_in_full' => $this->refundService->refundsOnlyInFull($order),
            'payment_refund_reasons' => array_map(
                fn (RefundReason $reason): array => ['value' => $reason->value, 'label' => $this->translator->trans($reason->label(), [], null, $locale)],
                RefundReason::cases(),
            ),
        ];
    }

    /**
     * @param array<string, bool> $granted whether the administrator holds each payment right
     *
     * @return array<string, bool> per type of journal line
     */
    private function settleableTypes(array $granted): array
    {
        $settleable = [];

        foreach (PaymentTransactionType::cases() as $type) {
            $settleable[$type->value] = $granted[PaymentSettlementRight::of($type->value)] ?? false;
        }

        return $settleable;
    }

    /**
     * Whether every amount the journal counts as taken was recorded by an administrator.
     *
     * @param list<array<string, mixed>> $journal
     */
    private function isPaidByHandOnly(array $journal): bool
    {
        $captures = array_filter(
            $journal,
            static fn (array $line): bool => PaymentTransactionType::CAPTURE->value === $line['type']
                && PaymentTransactionState::SUCCEEDED->value === $line['state'],
        );

        return [] !== $captures && [] === array_filter($captures, static fn (array $line): bool => !$line['by_hand']);
    }
}
