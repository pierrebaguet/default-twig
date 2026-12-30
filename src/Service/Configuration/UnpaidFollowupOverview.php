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
use Thelia\Domain\Order\UnpaidFollowup\InvalidUnpaidFollowupScheduleException;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupSettings;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidOrderFollowup;

/**
 * Where the stored follow-up stands: running, off or stopped, and what its next run will do.
 */
final readonly class UnpaidFollowupOverview
{
    public const ACTIVE = 'active';
    public const OFF = 'off';
    public const STOPPED = 'stopped';

    public function __construct(
        private UnpaidFollowupSettings $settings,
        private UnpaidOrderFollowup $followup,
        private UnpaidFollowupRows $rows,
        private UnpaidFollowupChoices $choices,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array{
     *     state: string,
     *     errors: list<string>,
     *     next_run: ?array{reminded: int, cancelled: int, runs: int, per_run: int},
     *     unpaid: int,
     * } where reminded and cancelled count every order due now, and unpaid is read only while the follow-up is off
     */
    public function of(string $stored): array
    {
        try {
            $schedule = $this->settings->parse($stored);
        } catch (InvalidUnpaidFollowupScheduleException $exception) {
            return ['state' => self::STOPPED, 'errors' => $this->reasons($stored, $exception), 'next_run' => null, 'unpaid' => 0];
        }

        if ($schedule->isEmpty()) {
            return ['state' => self::OFF, 'errors' => [], 'next_run' => null, 'unpaid' => $this->followup->countUnpaid(new \DateTimeImmutable())];
        }

        $forecast = $this->followup->forecast(new \DateTimeImmutable());

        return ['state' => self::ACTIVE, 'errors' => [], 'next_run' => [
            'reminded' => $forecast->reminders,
            'cancelled' => $forecast->cancellations,
            'runs' => $forecast->runsNeeded(),
            'per_run' => UnpaidOrderFollowup::ORDERS_PER_RUN,
        ], 'unpaid' => 0];
    }

    /**
     * @return list<string> why the follow-up does not run on the stored value
     */
    private function reasons(string $stored, InvalidUnpaidFollowupScheduleException $exception): array
    {
        $decoded = json_decode($stored, true);

        if (!\is_array($decoded) || !array_is_list($decoded)) {
            return [$this->translator->trans($exception->getMessage())];
        }

        $read = $this->rows->fromStored($stored);
        $errors = $this->rows->errors($read['reminders'], $read['cancellation'], $this->choices->messageCodes());

        return [] !== $errors ? $errors : [$this->translator->trans('A step is not written as expected. Check the lines below, then save.')];
    }
}
