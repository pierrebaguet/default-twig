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

/**
 * The hours after which an unpaid order is pointed at, by the payment module it was placed with.
 */
final readonly class UnpaidOrderAge
{
    /**
     * @param list<int> $excludedModuleIds the payment modules the follow-up leaves alone
     */
    public function __construct(
        public int $hours,
        public int $excludedModuleHours,
        public array $excludedModuleIds,
    ) {
    }

    public function hoursFor(?int $paymentModuleId): int
    {
        return \in_array($paymentModuleId, $this->excludedModuleIds, true) ? $this->excludedModuleHours : $this->hours;
    }

    /**
     * The age every order pointed at has reached, whatever its payment module.
     */
    public function shortestHours(): int
    {
        return [] === $this->excludedModuleIds ? $this->hours : min($this->hours, $this->excludedModuleHours);
    }
}
