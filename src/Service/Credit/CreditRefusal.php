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

use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Domain\Credit\Exception\CreditException;
use Thelia\Domain\Credit\Exception\InvalidCreditOverrideException;
use Thelia\Domain\Credit\Exception\InvalidSettlementException;

/**
 * Words what the credit rules of the core refuse, in the language of the administrator: the
 * messages of the core name figures and are written in English. The core names no refusal by a
 * type of its own, so the message tells them apart; one this does not know is shown as the core
 * wrote it.
 */
final readonly class CreditRefusal
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    public function messageOf(CreditException $refusal): string
    {
        $message = $refusal->getMessage();

        if ($refusal instanceof InvalidSettlementException) {
            return match (true) {
                str_contains($message, 'must be a positive amount') => $this->translator->trans('The amount of a settlement must be greater than zero.'),
                str_contains($message, 'is more precise than the currency') => $this->translator->trans('This amount has too many decimals for the currency, which holds %count%: round it, then save again.', ['%count%' => preg_match('/which has (\d+) decimals/', $message, $currency) ? $currency[1] : '2']),
                str_contains($message, 'exceeds the') => $this->translator->trans('The settlement exceeds what is left to settle on this order.'),
                str_contains($message, 'needs its method') => $this->translator->trans('A settlement needs its method.'),
                str_contains($message, 'cancellation reason') && str_contains($message, 'needs its') => $this->translator->trans('A cancellation needs its reason.'),
                str_contains($message, 'holds') && str_contains($message, 'characters at most') => $this->translator->trans('A text of the settlement is too long.'),
                str_contains($message, 'is cancelled or refunded') => $this->translator->trans('This order is cancelled or refunded: nothing is left to settle on it.'),
                str_contains($message, 'is already cancelled') => $this->translator->trans('This settlement is already cancelled.'),
                str_contains($message, 'There is no order') => $this->translator->trans('This order does not exist.'),
                str_contains($message, 'There is no settlement') => $this->translator->trans('This settlement does not exist.'),
                default => $message,
            };
        }

        if ($refusal instanceof InvalidCreditOverrideException) {
            return $this->translator->trans('A one-off overrun must end in the future.');
        }

        return $message;
    }
}
