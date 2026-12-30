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

use BackOfficeDefaultTwigBundle\Repository\OrderHistoryRepository;
use BackOfficeDefaultTwigBundle\Repository\OrderPaymentTransactionRepository;
use Thelia\Domain\Order\Enum\OrderHistoryActorType;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\EventListener\SettleOrderPaymentTransactionListener;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Domain\Payment\Service\PaymentTransactionRecorder;
use Thelia\Model\OrderHistory;
use Thelia\Model\OrderPaymentTransaction;
use Thelia\Model\OrderStatus;

/**
 * Tells the lines of a payment journal an administrator wrote from those the provider
 * answered for.
 *
 * An administrator's id alone does not say it: a capture or a refund asked from the order
 * sheet carries it too, and the provider executed those. What is written by hand is the
 * movement the core deduces from a status an administrator set, under the name of the
 * payment module, and the outcome an administrator recorded on a line left pending.
 */
final readonly class ManualPaymentLines
{
    /** How long after its line the status change that wrote it can be dated, in seconds. */
    private const STATUS_CHANGE_WINDOW = 60;

    /** The reference the core gives a movement that follows a settlement of the order. */
    private const SETTLEMENT_REFERENCE_PREFIX = 'settlement-';

    public function __construct(
        private OrderPaymentTransactionRepository $transactions,
        private OrderHistoryRepository $history,
    ) {
    }

    /**
     * @param list<OrderPaymentTransaction> $lines the journal of one order
     *
     * @return array<int, string> the administrator behind each line recorded by hand, empty when unknown
     */
    public function authorsOf(array $lines): array
    {
        $authors = [];
        $adminIds = [];
        $orphans = [];

        foreach ($lines as $line) {
            $author = $this->writtenAuthorOf($line);

            if (null !== $author) {
                $authors[(int) $line->getId()] = $author;
            } elseif (OrderHistoryActorType::MODULE->value !== $line->getActorType()) {
                continue;
            } elseif (null !== $line->getAdminId()) {
                $adminIds[(int) $line->getId()] = (int) $line->getAdminId();
            } elseif ($this->mayFollowAStatus($line)) {
                $orphans[] = $line;
            }
        }

        if ([] !== $adminIds) {
            $logins = $this->transactions->loginsOfAdministrators(array_values($adminIds));

            foreach ($adminIds as $lineId => $adminId) {
                $authors[$lineId] = $logins[$adminId] ?? '';
            }
        }

        return $authors + $this->authorsGoneSince($orphans);
    }

    private function writtenAuthorOf(OrderPaymentTransaction $line): ?string
    {
        if (SettleOrderPaymentTransactionListener::ERROR_CODE_SETTLED_BY_HAND === $line->getErrorCode()) {
            // The core names who recorded the outcome at the end of the note, and nowhere else.
            return 1 === preg_match('/\(recorded by (.+)\)\s*$/', (string) $line->getErrorMessage(), $matches) ? $matches[1] : '';
        }

        // A refund the administrator says was made outside the provider, and the capture or
        // release that follows a settlement typed in the back office.
        if (OrderHistoryActorType::ADMIN->value === $line->getActorType()
            && (PaymentRefundService::ERROR_CODE_OFFLINE === $line->getErrorCode()
                || str_starts_with((string) $line->getPspReference(), self::SETTLEMENT_REFERENCE_PREFIX))) {
            return (string) $line->getActorLabel();
        }

        return null;
    }

    private function mayFollowAStatus(OrderPaymentTransaction $line): bool
    {
        if (null !== $line->getParentId() || PaymentTransactionState::SUCCEEDED->value !== $line->getState()) {
            return false;
        }

        return match ($line->getType()) {
            PaymentTransactionType::CAPTURE->value => null === $line->getErrorCode(),
            PaymentTransactionType::REFUND->value => PaymentTransactionRecorder::REASON_REFUNDED_STATUS === $line->getErrorCode(),
            default => false,
        };
    }

    /**
     * Deleting an administrator clears their id from the journal, which would leave their
     * line reading as the provider's. The status history keeps their login: the change that
     * wrote the line is the last one before it, made by an administrator who is gone.
     *
     * @param list<OrderPaymentTransaction> $lines
     *
     * @return array<int, string>
     */
    private function authorsGoneSince(array $lines): array
    {
        if ([] === $lines) {
            return [];
        }

        $changes = $this->history->findStatusChangesOfOrder((int) $lines[0]->getOrderId());
        $authors = [];

        foreach ($lines as $line) {
            $change = $this->lastChangeBefore($changes, $line);

            if (null === $change
                || OrderHistoryActorType::ADMIN->value !== $change->getActorType()
                || null !== $change->getAdminId()) {
                continue;
            }

            $authors[(int) $line->getId()] = (string) $change->getActorLabel();
        }

        return $authors;
    }

    /**
     * @param iterable<OrderHistory> $changes oldest first
     */
    private function lastChangeBefore(iterable $changes, OrderPaymentTransaction $line): ?OrderHistory
    {
        $statuses = PaymentTransactionType::REFUND->value === $line->getType()
            ? [OrderStatus::CODE_REFUNDED]
            : [OrderStatus::CODE_PAID, OrderStatus::CODE_PROCESSING, OrderStatus::CODE_SENT];
        $writtenAt = $line->getCreatedAt()?->getTimestamp() ?? 0;
        $last = null;

        foreach ($changes as $change) {
            $elapsed = $writtenAt - ($change->getCreatedAt()?->getTimestamp() ?? 0);

            if ($elapsed >= 0 && $elapsed <= self::STATUS_CHANGE_WINDOW
                && \in_array($change->getDecodedPayload()['to'] ?? null, $statuses, true)) {
                $last = $change;
            }
        }

        return $last;
    }
}
