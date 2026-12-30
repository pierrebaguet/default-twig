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

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Domain\Order\Enum\OrderHistoryActorType;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\EventListener\SettleOrderPaymentTransactionListener;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Domain\Payment\Service\PaymentTransactionRecorder;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderPaymentTransaction;

/**
 * Turns one line of the payment journal into the row the merchant reads: the movement
 * and its outcome in the interface language, the amount, the provider reference, the
 * author in clear and the provider's message when it failed.
 *
 * The type and the state are plain strings in the database so a module can write a
 * movement the core does not know; such a row shows its own code rather than failing.
 */
final readonly class OrderPaymentLinePresenter
{
    /** @var array<string, string> */
    private const TYPE_LABELS = [
        'authorization' => 'Authorization',
        'capture' => 'Capture',
        'refund' => 'Refund',
        'void' => 'Void',
    ];

    /** @var array<string, string> */
    private const STATE_LABELS = [
        'pending' => 'Pending',
        'succeeded' => 'Succeeded',
        'failed' => 'Failed',
    ];

    /** @var array<string, string> */
    private const STATE_BADGES = [
        'pending' => 'text-bg-warning',
        'succeeded' => 'text-bg-success',
        'failed' => 'text-bg-danger',
    ];

    /** A void the provider made itself when the authorization lapsed: not an error. */
    public const EXPIRED_LABEL = 'Authorization expired';

    public const OFFLINE_REFUND_LABEL = 'Refund made outside the provider';

    public const RECORDED_BY_HAND_LABEL = 'Recorded by hand';

    /** The note the core writes on an outcome recorded by hand when none was given. */
    private const CORE_SETTLED_NOTE = 'Outcome recorded by hand from the provider\'s back office.';

    /** The note the core writes on a refund made outside the provider when none was given. */
    private const CORE_OFFLINE_NOTE = 'Refunded outside the payment provider.';

    private const FALLBACK_BADGE = 'text-bg-secondary';

    private const DOMAIN = 'messages';

    public function __construct(
        // The catalogue the back-office templates read is registered on the Symfony
        // translator, not on the one the core aliases.
        #[Autowire(service: 'translator')]
        private TranslatorInterface $translator,
        private ManualPaymentLines $manualLines,
    ) {
    }

    /**
     * @param iterable<OrderPaymentTransaction> $lines
     *
     * @return list<array<string, mixed>>
     */
    public function presentAll(iterable $lines, string $locale): array
    {
        $lines = array_values([...$lines]);
        $authors = $this->manualLines->authorsOf($lines);
        $rows = [];

        foreach ($lines as $line) {
            $rows[] = $this->present($line, $locale, $authors[(int) $line->getId()] ?? null);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(OrderPaymentTransaction $line, string $locale, ?string $manualAuthor): array
    {
        $type = (string) $line->getType();
        $state = (string) $line->getState();
        // Only a void that went through is a lapse: a provider may answer a refusal with
        // the word Thelia uses for one.
        $expired = PaymentTransactionType::VOID->value === $type
            && PaymentTransactionState::SUCCEEDED->value === $state
            && PaymentTransactionRecorder::REASON_EXPIRED === $line->getErrorCode();
        // A refund the journal deduced from the refunded status alone carries a marker, not
        // an answer of the provider: nothing failed, nothing to show in red.
        $deducedFromStatus = PaymentTransactionType::REFUND->value === $type
            && PaymentTransactionState::SUCCEEDED->value === $state
            && \defined(PaymentTransactionRecorder::class.'::REASON_REFUNDED_STATUS')
            && PaymentTransactionRecorder::REASON_REFUNDED_STATUS === $line->getErrorCode();
        // Money given back outside the provider, recorded by hand: the merchant's note, not an
        // error. Only a refund that went through, as for the lapse above.
        $offline = PaymentTransactionType::REFUND->value === $type
            && PaymentTransactionState::SUCCEEDED->value === $state
            && PaymentRefundService::ERROR_CODE_OFFLINE === $line->getErrorCode();
        $byHand = null !== $manualAuthor;
        $settledByHand = SettleOrderPaymentTransactionListener::ERROR_CODE_SETTLED_BY_HAND === $line->getErrorCode();
        $noError = $expired || $deducedFromStatus || $offline || $settledByHand;
        // A success nobody but an administrator vouches for does not read as the provider's.
        $vouchedByHand = $byHand && PaymentTransactionState::SUCCEEDED->value === $state;

        return [
            'id' => (int) $line->getId(),
            'type' => $type,
            'type_label' => match (true) {
                $expired => $this->trans(self::EXPIRED_LABEL, $locale),
                $offline => $this->trans(self::OFFLINE_REFUND_LABEL, $locale),
                isset(self::TYPE_LABELS[$type]) => $this->trans(self::TYPE_LABELS[$type], $locale),
                default => $type,
            },
            'state' => $state,
            'state_label' => match (true) {
                $vouchedByHand => $this->trans(self::RECORDED_BY_HAND_LABEL, $locale),
                isset(self::STATE_LABELS[$state]) => $this->trans(self::STATE_LABELS[$state], $locale),
                default => $state,
            },
            'state_badge' => $vouchedByHand ? 'text-bg-warning' : self::STATE_BADGES[$state] ?? self::FALLBACK_BADGE,
            'by_hand' => $byHand,
            'by_hand_notice' => $byHand ? $this->noticeOf($manualAuthor, $locale) : null,
            'amount' => $line->getAmountAsFloat(),
            'psp_reference' => $line->getPspReference(),
            'parent_id' => $line->getParentId(),
            'actor' => $this->actorOf($line, $locale),
            'actor_type' => (string) $line->getActorType(),
            // The lapse is said by the label, the deduced refund by its type, the offline refund by its note:
            // none is a failure to show in red.
            'error_code' => $noError ? null : $line->getErrorCode(),
            'error_message' => $noError ? null : $line->getErrorMessage(),
            'note' => match (true) {
                $settledByHand => $this->noteOfSettlement($line),
                $offline && self::CORE_OFFLINE_NOTE === $line->getErrorMessage() => $this->trans(self::CORE_OFFLINE_NOTE, $locale),
                $offline => $line->getErrorMessage(),
                default => null,
            },
            'created_at' => $line->getCreatedAt(),
        ];
    }

    private function noticeOf(string $author, string $locale): string
    {
        return '' === $author
            ? $this->trans('Recorded by an administrator, not confirmed by the payment provider.', $locale)
            : $this->translator->trans('Recorded by %name%, not confirmed by the payment provider.', ['%name%' => $author], self::DOMAIN, $locale);
    }

    /** What the merchant typed with the outcome, without what the line already says. */
    private function noteOfSettlement(OrderPaymentTransaction $line): ?string
    {
        $note = trim((string) preg_replace('/\s*\(recorded by .+\)\s*$/', '', (string) $line->getErrorMessage()));

        return '' === $note || self::CORE_SETTLED_NOTE === $note ? null : $note;
    }

    private function actorOf(OrderPaymentTransaction $line, string $locale): string
    {
        $label = (string) $line->getActorLabel();

        if ('' !== $label) {
            // The core stores the code of the module that wrote the line: the title is what an admin reads.
            return OrderHistoryActorType::MODULE->value === $line->getActorType()
                ? $this->moduleTitleOf($label, $locale) ?? $label
                : $label;
        }

        return OrderHistoryActorType::SYSTEM->value === $line->getActorType()
            ? $this->trans('System', $locale)
            : (string) $line->getActorType();
    }

    private function moduleTitleOf(string $code, string $locale): ?string
    {
        $module = ModuleQuery::create()->findOneByCode($code);
        if (null === $module) {
            return null;
        }

        $title = trim((string) $module->setLocale($locale)->getTitle());

        return '' === $title ? null : $title;
    }

    private function trans(string $message, string $locale): string
    {
        return $this->translator->trans($message, [], self::DOMAIN, $locale);
    }
}
