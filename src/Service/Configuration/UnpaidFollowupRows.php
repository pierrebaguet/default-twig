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

namespace BackOfficeDefaultTwigBundle\Service\Configuration;

use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupStepKind;

/**
 * The follow-up as the screen shows it, reminders apart from the cancellation: read from the
 * stored setting, checked, and written back in hours. A reminder without a delay stands for no step.
 *
 * @phpstan-type Reminder array{message: ?string, delay: ?string, unit: ?string}
 * @phpstan-type Cancellation array{enabled: bool, delay: ?string, unit: ?string}
 */
final readonly class UnpaidFollowupRows
{
    public const DAYS = 'days';
    public const HOURS = 'hours';

    private const HOURS_PER_DAY = 24;
    private const MAXIMUM_DELAY_HOURS = 8760;
    private const DEFAULT_CANCELLATION_DAYS = '7';
    /** Stands for a stored delay that cannot be shown: refused until it is corrected. */
    private const UNREADABLE_DELAY = '?';

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Reads as much of the stored value as can be. What the screen cannot show becomes a reminder
     * that errors() refuses, so that saving never drops it.
     *
     * @return array{reminders: list<Reminder>, cancellation: Cancellation}
     */
    public function fromStored(string $json): array
    {
        $reminders = [];
        $cancellation = ['enabled' => false, 'delay' => self::DEFAULT_CANCELLATION_DAYS, 'unit' => self::DAYS];

        if ('' === trim($json)) {
            return ['reminders' => $reminders, 'cancellation' => $cancellation];
        }

        $decoded = json_decode($json, true);

        if (!\is_array($decoded) || !array_is_list($decoded)) {
            $reminders[] = ['message' => null, 'delay' => self::UNREADABLE_DELAY, 'unit' => self::HOURS];

            return ['reminders' => $reminders, 'cancellation' => $cancellation];
        }

        foreach ($decoded as $step) {
            $step = \is_array($step) ? $step : [];
            $delay = $step['delay_hours'] ?? null;
            $delay = (\is_int($delay) || \is_float($delay) || \is_string($delay)) && '' !== trim((string) $delay) ? (string) $delay : null;
            $type = \is_string($step['type'] ?? null) ? UnpaidFollowupStepKind::tryFrom($step['type']) : null;
            $message = $step['message'] ?? null;
            [$shown, $unit] = $this->toScreen($delay);

            if (UnpaidFollowupStepKind::CANCEL === $type && null !== $delay && !$cancellation['enabled']) {
                $cancellation = ['enabled' => true, 'delay' => $shown, 'unit' => $unit];

                continue;
            }

            $reminders[] = [
                'message' => UnpaidFollowupStepKind::REMINDER === $type && \is_string($message) && '' !== $message ? $message : null,
                'delay' => $shown,
                'unit' => $unit,
            ];
        }

        return ['reminders' => $reminders, 'cancellation' => $cancellation];
    }

    /**
     * @param array<Reminder> $reminders
     * @param Cancellation    $cancellation
     * @param list<string>    $messageCodes the e-mails of the shop
     *
     * @return list<string> what is refused, each naming its reminder or the cancellation
     */
    public function errors(array $reminders, array $cancellation, array $messageCodes): array
    {
        return array_column($this->refusals($reminders, $cancellation, $messageCodes), 'message');
    }

    /**
     * @param array<Reminder> $reminders
     * @param Cancellation    $cancellation
     * @param list<string>    $messageCodes the e-mails of the shop
     *
     * @return list<array{reminder: ?int, field: 'delay'|'unit'|'message', message: string}> the position of the reminder, null for the cancellation
     */
    public function refusals(array $reminders, array $cancellation, array $messageCodes): array
    {
        $errors = [];
        $delays = [];

        foreach (array_values($reminders) as $index => $reminder) {
            // The spare line of the page, left as it came.
            if (null === $reminder['message'] && '' === trim((string) $reminder['delay'])) {
                continue;
            }

            $line = ['%number%' => $index + 1];

            if (!\in_array($reminder['unit'], [self::DAYS, self::HOURS], true)) {
                $errors[] = ['reminder' => $index, 'field' => 'unit', 'message' => $this->translator->trans('Reminder %number%: choose days or hours.', $line)];
            } elseif (null === $hours = $this->toHours($reminder['delay'], $reminder['unit'])) {
                $errors[] = ['reminder' => $index, 'field' => 'delay', 'message' => $this->translator->trans('Reminder %number%: the delay is a whole number, from 1 hour to %max% hours (365 days).', $line + ['%max%' => self::MAXIMUM_DELAY_HOURS])];
            } else {
                if (\in_array($hours, $delays, true)) {
                    $errors[] = ['reminder' => $index, 'field' => 'delay', 'message' => $this->translator->trans('Reminder %number%: another reminder already has this delay.', $line)];
                }

                $delays[] = $hours;
            }

            if (!\in_array($reminder['message'], $messageCodes, true)) {
                $errors[] = ['reminder' => $index, 'field' => 'message', 'message' => $this->translator->trans('Reminder %number%: choose an existing e-mail.', $line)];
            }
        }

        if (!$cancellation['enabled']) {
            return $errors;
        }

        if (!\in_array($cancellation['unit'], [self::DAYS, self::HOURS], true)) {
            $errors[] = ['reminder' => null, 'field' => 'unit', 'message' => $this->translator->trans('Cancellation: choose days or hours.')];
        } elseif (null === $hours = $this->toHours($cancellation['delay'], $cancellation['unit'])) {
            $errors[] = ['reminder' => null, 'field' => 'delay', 'message' => $this->translator->trans('Cancellation: the delay is a whole number, from 1 hour to %max% hours (365 days).', ['%max%' => self::MAXIMUM_DELAY_HOURS])];
        } elseif ([] !== $delays && $hours <= max($delays)) {
            $errors[] = ['reminder' => null, 'field' => 'delay', 'message' => $this->translator->trans('Cancellation: it comes after the last reminder, not before it nor at the same time.')];
        }

        return $errors;
    }

    /**
     * @param array<Reminder> $reminders    accepted by errors()
     * @param Cancellation    $cancellation
     */
    public function toJson(array $reminders, array $cancellation): string
    {
        $steps = [];

        foreach ($this->timeline($reminders, $cancellation) as $step) {
            $steps[] = $step['cancellation']
                ? ['delay_hours' => $step['hours'], 'type' => UnpaidFollowupStepKind::CANCEL->value]
                : ['delay_hours' => $step['hours'], 'type' => UnpaidFollowupStepKind::REMINDER->value, 'message' => (string) $step['message']];
        }

        return [] === $steps ? '' : json_encode($steps, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<Reminder> $reminders
     * @param Cancellation    $cancellation
     *
     * @return list<array{hours: int, cancellation: bool, message: ?string}> the steps with a readable delay, soonest first
     */
    public function timeline(array $reminders, array $cancellation): array
    {
        $steps = [];

        foreach ($reminders as $reminder) {
            // A field of an added line that failed to transform is missing from its data.
            if (null !== $hours = $this->toHours($reminder['delay'] ?? null, $reminder['unit'] ?? null)) {
                $steps[] = ['hours' => $hours, 'cancellation' => false, 'message' => $reminder['message'] ?? null];
            }
        }

        if ($cancellation['enabled'] && null !== $hours = $this->toHours($cancellation['delay'], $cancellation['unit'])) {
            $steps[] = ['hours' => $hours, 'cancellation' => true, 'message' => null];
        }

        usort($steps, static fn (array $first, array $second): int => $first['hours'] <=> $second['hours']);

        return $steps;
    }

    private function toHours(?string $delay, ?string $unit): ?int
    {
        $factor = self::DAYS === $unit ? self::HOURS_PER_DAY : 1;
        $value = filter_var(trim((string) $delay), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => intdiv(self::MAXIMUM_DELAY_HOURS, $factor)]]);

        return false === $value ? null : $value * $factor;
    }

    /**
     * @return array{string, string} the delay and its unit, days when the stored hours make whole ones
     */
    private function toScreen(?string $storedHours): array
    {
        if (null === $storedHours) {
            return [self::UNREADABLE_DELAY, self::HOURS];
        }

        $hours = filter_var($storedHours, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return false !== $hours && 0 === $hours % self::HOURS_PER_DAY
            ? [(string) intdiv($hours, self::HOURS_PER_DAY), self::DAYS]
            : [$storedHours, self::HOURS];
    }
}
