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

use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupSettings;

/**
 * The age from which the back office points at an unpaid order: the first step of the
 * follow-up of the shop, two days when it has none. The orders of a payment module the
 * follow-up leaves alone wait two days whatever the schedule.
 */
final readonly class UnpaidFollowupThreshold
{
    private const DEFAULT_HOURS = 48;

    public function __construct(
        private UnpaidFollowupSettings $settings,
    ) {
    }

    /**
     * Reads the settings: once per page is enough.
     */
    public function current(): UnpaidOrderAge
    {
        return new UnpaidOrderAge(
            $this->settings->schedule()->firstDelayHours() ?? self::DEFAULT_HOURS,
            self::DEFAULT_HOURS,
            $this->settings->excludedPaymentModuleIds(),
        );
    }
}
