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

namespace BackOfficeDefaultTwigBundle\Controller\Credit;

use BackOfficeDefaultTwigBundle\Repository\CreditSettlementRepository;
use BackOfficeDefaultTwigBundle\Service\Credit\CreditAdministrator;
use BackOfficeDefaultTwigBundle\Service\Credit\CreditRefusedException;
use BackOfficeDefaultTwigBundle\Service\Credit\CreditWriteGate;
use BackOfficeDefaultTwigBundle\Service\Order\OrderAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Credit\Service\SettlementService;
use Thelia\Model\OrderQuery;

/**
 * Enters what a customer paid on an order, cancels a settlement entered by mistake and changes one. All are
 * writes on the credit: the right to update it, a token, the message of the rules shown as it is.
 * A settlement is never edited nor deleted: changing one cancels it, with the reason, and enters the
 * new one in its place, linked to it, in a single write.
 * The screen the administrator came from (the order or the account) is one of two known values, so
 * the answer never redirects to an address the request chose.
 */
final class SettlementController
{
    public const RECORD_LABEL = 'Settlement entry';
    public const CANCEL_LABEL = 'Settlement cancellation';
    public const CHANGE_LABEL = 'Settlement change';

    public function __construct(
        private readonly CreditWriteGate $gate,
        private readonly SettlementService $settlements,
        private readonly CreditSettlementRepository $history,
        private readonly CreditAdministrator $administrator,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
        private readonly OrderAccess $orderAccess,
    ) {
    }

    #[Route('/admin/credit/orders/{order_id}/settlements', name: 'admin.credit.settlement.record', methods: ['POST'], requirements: ['order_id' => '\d+'])]
    public function record(int $order_id, Request $request): Response
    {
        $order = OrderQuery::create()->findPk($order_id);
        null === $order || $this->orderAccess->assertReaches($order);
        $back = $this->backUrl($request, $order_id, null === $order ? null : (int) $order->getCustomerId());

        return $this->gate->run($request, AccessManager::UPDATE, self::RECORD_LABEL, $back, $order_id, 'Settlement entered.', function () use ($order_id, $request): string {
            $post = $request->request;
            $amount = str_replace(',', '.', trim((string) $post->get('amount', '')));
            $paidAt = $this->day((string) $post->get('paid_at', ''));
            $reference = $this->text($post->get('reference'));
            $method = trim((string) $post->get('method', ''));

            $settlement = $this->settlements->record($order_id, $amount, $paidAt, $method, $reference, $this->text($post->get('note')), $this->administrator->current());

            return \sprintf(
                'Settlement %d of %s entered on the order %d, paid on %s by %s%s',
                $settlement->getId(),
                $settlement->getAmount(),
                $order_id,
                $paidAt->format('Y-m-d'),
                $settlement->getMethod(),
                null === $settlement->getReference() ? '' : ' (reference '.$settlement->getReference().')',
            );
        }, keepInput: true);
    }

    #[Route('/admin/credit/settlements/{settlement_id}/cancel', name: 'admin.credit.settlement.cancel', methods: ['POST'], requirements: ['settlement_id' => '\d+'])]
    public function cancel(int $settlement_id, Request $request): Response
    {
        $settlement = $this->history->find($settlement_id);
        $order = null === $settlement ? null : OrderQuery::create()->findPk($settlement->getOrderId());
        null === $order || $this->orderAccess->assertReaches($order);
        $back = $this->backUrl($request, null === $settlement ? 0 : (int) $settlement->getOrderId(), null === $order ? null : (int) $order->getCustomerId());

        return $this->gate->run($request, AccessManager::UPDATE, self::CANCEL_LABEL, $back, $settlement_id, 'Settlement cancelled.', function () use ($settlement_id, $request): string {
            $reason = (string) $request->request->get('reason', '');
            $cancelled = $this->settlements->cancel($settlement_id, $reason, $this->administrator->current());

            return \sprintf('Settlement %d of %s on the order %d cancelled: %s', $settlement_id, $cancelled->getAmount(), $cancelled->getOrderId(), $cancelled->getCancelReason());
        });
    }

    #[Route('/admin/credit/settlements/{settlement_id}/replace', name: 'admin.credit.settlement.replace', methods: ['POST'], requirements: ['settlement_id' => '\d+'])]
    public function replace(int $settlement_id, Request $request): Response
    {
        $settlement = $this->history->find($settlement_id);
        $order = null === $settlement ? null : OrderQuery::create()->findPk($settlement->getOrderId());
        null === $order || $this->orderAccess->assertReaches($order);
        $back = $this->backUrl($request, null === $settlement ? 0 : (int) $settlement->getOrderId(), null === $order ? null : (int) $order->getCustomerId());

        return $this->gate->run($request, AccessManager::UPDATE, self::CHANGE_LABEL, $back, $settlement_id, 'Settlement changed.', function () use ($settlement_id, $request): string {
            $post = $request->request;
            $amount = str_replace(',', '.', trim((string) $post->get('amount', '')));
            $paidAt = $this->day((string) $post->get('paid_at', ''));

            $replacement = $this->settlements->replace(
                $settlement_id,
                (string) $post->get('reason', ''),
                $amount,
                $paidAt,
                trim((string) $post->get('method', '')),
                $this->text($post->get('reference')),
                $this->text($post->get('note')),
                $this->administrator->current(),
            );

            return \sprintf(
                'Settlement %d changed on the order %d: replaced by settlement %d of %s, paid on %s by %s%s, reason: %s',
                $settlement_id,
                $replacement->getOrderId(),
                $replacement->getId(),
                $replacement->getAmount(),
                $paidAt->format('Y-m-d'),
                $replacement->getMethod(),
                null === $replacement->getReference() ? '' : ' (reference '.$replacement->getReference().')',
                trim(strip_tags((string) $post->get('reason', ''))),
            );
        }, keepInput: true);
    }

    private function backUrl(Request $request, int $orderId, ?int $customerId): string
    {
        if ('account' === $request->request->get('return') && null !== $customerId) {
            return $this->urls->generate('admin.customer.account.view', ['customer_id' => $customerId]);
        }

        return $orderId > 0
            ? $this->urls->generate('admin.order.update.view', ['order_id' => $orderId])
            : $this->urls->generate('admin.order.list');
    }

    /**
     * @throws CreditRefusedException
     */
    private function day(string $value): \DateTimeImmutable
    {
        $value = trim($value);
        $date = 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new CreditRefusedException($this->translator->trans('Choose the day the money was received.'));
        }
        if ($date > new \DateTimeImmutable('today')) {
            throw new CreditRefusedException($this->translator->trans('A settlement cannot be dated in the future.'));
        }

        return $date;
    }

    private function text(mixed $value): ?string
    {
        $text = trim((string) $value);

        return '' === $text ? null : $text;
    }
}
