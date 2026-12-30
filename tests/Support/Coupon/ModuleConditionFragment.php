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

use BackOfficeDefaultTwigBundle\Service\Coupon\Extension\CouponConditionFragmentInterface;
use Thelia\Condition\Implementation\ConditionInterface;

final class ModuleConditionFragment implements CouponConditionFragmentInterface
{
    public function supports(ConditionInterface $condition): bool
    {
        return \in_array($condition->getServiceId(), [NoteCondition::SERVICE_ID, ModuleAmountCondition::SERVICE_ID], true);
    }

    public function template(): string
    {
        return '@CouponTestModule/condition.html.twig';
    }

    public function parameters(ConditionInterface $condition): array
    {
        return ['stored_note' => (string) ($condition->getValidators()['setValues'][NoteCondition::FIELD] ?? '')];
    }
}
