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

namespace BackOfficeDefaultTwigBundle\Tests\Support\Coupon;

use Thelia\Condition\Implementation\MatchForTotalAmount;

final class PlainAmountCondition extends MatchForTotalAmount
{
    public const string SERVICE_ID = 'module.condition.amount_without_fragment';

    public function getServiceId(): string
    {
        return self::SERVICE_ID;
    }
}
