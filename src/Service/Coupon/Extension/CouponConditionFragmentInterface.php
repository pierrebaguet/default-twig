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

namespace BackOfficeDefaultTwigBundle\Service\Coupon\Extension;

use Thelia\Condition\Implementation\ConditionInterface;

/**
 * How a module draws the fields of its own coupon condition in the coupon screen.
 *
 * A service implementing this interface is tagged `thelia.bo_twig.coupon_condition_fragment` on its
 * own. The conditions of the core keep their fields. Any other condition is asked to these fragments
 * first; without one it gets the fields of the core condition it extends, or the "not supported"
 * notice.
 *
 * Each field is posted as `<name>[operator]` and `<name>[value]` (`<name>[value][]` for a
 * list): the condition reads them back through its own validators, as for the conditions of the core.
 */
interface CouponConditionFragmentInterface
{
    public function supports(ConditionInterface $condition): bool;

    /** The Twig template of the fields, for instance `@MyModule/coupon/my-condition.html.twig`. */
    public function template(): string;

    /**
     * The variables of the template, added to `condition`, `service_id`, `name`, `tool_tip`,
     * `available_operators` and `validators` (whose `setValues` and `setOperators` hold what
     * the condition stores), which are always there.
     *
     * @return array<string, mixed>
     */
    public function parameters(ConditionInterface $condition): array;
}
