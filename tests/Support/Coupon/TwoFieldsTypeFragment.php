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

use BackOfficeDefaultTwigBundle\Service\Coupon\Extension\CouponTypeFragmentInterface;
use Thelia\Domain\Promotion\Coupon\Type\CouponInterface;

final class TwoFieldsTypeFragment implements CouponTypeFragmentInterface
{
    public function supports(string $serviceId): bool
    {
        return $serviceId === TwoFieldsCouponType::SERVICE_ID;
    }

    public function template(): string
    {
        return '@CouponTestModule/two-fields-type.html.twig';
    }

    public function parameters(?CouponInterface $manager, array $postedEffects): array
    {
        $type = $manager instanceof TwoFieldsCouponType ? $manager : null;

        return [
            'label_value' => (string) ($postedEffects['label'] ?? $type?->storedEffect('label') ?? ''),
            'bonus_value' => (string) ($postedEffects['bonus'] ?? $type?->storedEffect('bonus') ?? ''),
        ];
    }
}
