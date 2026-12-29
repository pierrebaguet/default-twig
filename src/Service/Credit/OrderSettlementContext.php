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

namespace BackOfficeDefaultTwigBundle\Service\Credit;

use BackOfficeDefaultTwigBundle\Repository\CreditSettlementRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Credit\Service\CreditAmount;
use Thelia\Domain\Credit\Service\OutstandingCalculator;
use Thelia\Model\Order;
use Thelia\Model\OrderStatusQuery;

/**
 * The settlements block of the sheet of an order: what the order costs, what was settled, what is
 * left, and the settlements entered on it. Only an order counted in an outstanding has it, and only
 * an administrator who may view the credit sees it. The amounts are in the currency of the order.
 */
final readonly class OrderSettlementContext
{
    public function __construct(
        private AdminAccessChecker $access,
        private OutstandingCalculator $calculator,
        private CreditSettlementRepository $settlements,
        private CreditMoney $money,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function forOrder(Order $order, string $locale): ?array
    {
        $orderId = (int) $order->getId();
        if (1 !== (int) $order->getOutstanding() || !$this->access->canView(CreditWriteGate::RESOURCE)) {
            return null;
        }

        $code = (string) $order->getCurrency()->getCode();
        $total = $this->calculator->totalOfOrder($orderId);
        $settled = $this->calculator->settledOnOrder($orderId);
        // A cancelled or refunded order owes nothing: the core refuses any settlement on it.
        $closed = \in_array((int) $order->getStatusId(), [...OrderStatusQuery::getCanceledStatusIdList(), ...OrderStatusQuery::getRefundedStatusIdList()], true);
        $balance = $closed ? '0' : CreditAmount::subtract($total, $settled);

        return [
            'order_id' => $orderId,
            'total' => $this->money->format($total, $locale, $code),
            'settled' => $this->money->format($settled, $locale, $code),
            'balance' => $this->money->format($balance, $locale, $code),
            'balance_raw' => CreditAmount::compare($balance, '0') > 0 ? CreditMoney::field($balance, $code) : '',
            'is_settled' => CreditAmount::compare($balance, '0') <= 0,
            'can_update' => $this->access->can(CreditWriteGate::RESOURCE, AccessManager::UPDATE),
            'is_closed' => $closed,
            'settlements' => array_map(fn (array $row): array => $row + [
                'amountText' => $this->money->format($row['amount'], $locale, $code),
                'amountPlain' => CreditMoney::plain($row['amount']),
                'replacesAmountText' => null === $row['replacesAmount'] ? null : $this->money->format($row['replacesAmount'], $locale, $code),
                'replacedByAmountText' => null === $row['replacedByAmount'] ? null : $this->money->format($row['replacedByAmount'], $locale, $code),
                'orderUrl' => $this->urls->generate('admin.order.update.view', ['order_id' => $orderId]),
            ], $this->settlements->ofOrder($orderId)),
            'today' => new \DateTimeImmutable('today'),
        ];
    }
}
