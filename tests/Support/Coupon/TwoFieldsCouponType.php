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

use Thelia\Domain\Promotion\Coupon\Type\CouponAbstract;

final class TwoFieldsCouponType extends CouponAbstract
{
    public const string SERVICE_ID = 'module.coupon.two_fields';

    protected string $serviceId = self::SERVICE_ID;

    public function getName(): string
    {
        return 'Two fields of a module';
    }

    public function getToolTip(): string
    {
        return '';
    }

    public function storedEffect(string $field): string
    {
        return (string) ($this->effects[$field] ?? '');
    }

    protected function getFieldList(): array
    {
        return ['label', 'bonus'];
    }
}
