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

use Thelia\Domain\Promotion\Coupon\Type\CouponInterface;

/**
 * How a module draws the fields of its own coupon type in the coupon screen.
 *
 * A service implementing this interface is tagged `thelia.bo_twig.coupon_type_fragment` on its own.
 * The screen asks the fragments of the core first, then these ones, and falls back on the
 * fixed amount field only when none of them supports the service id of the type.
 *
 * The fields are posted as `coupon_specific[<name>]`: the coupon type reads them back through
 * its own `getEffects()` and `setFieldsValue()`, as for the types of the core.
 */
interface CouponTypeFragmentInterface
{
    /** Whether this fragment draws the fields of the coupon type declared under this service id. */
    public function supports(string $serviceId): bool;

    /** The Twig template of the fields, for instance `@MyModule/coupon/my-type.html.twig`. */
    public function template(): string;

    /**
     * The variables of the template, added to `service_id`, `currency_symbol`, `amount_value` and
     * `percentage_value`, which are always there.
     *
     * @param CouponInterface|null $manager       the type, filled with the stored effects of the coupon, or with the
     *                                            ones just posted when a save was refused; null on a new coupon
     * @param array<string, mixed> $postedEffects the raw `coupon_specific` payload of a refused save, empty otherwise
     *
     * @return array<string, mixed>
     */
    public function parameters(?CouponInterface $manager, array $postedEffects): array;
}
