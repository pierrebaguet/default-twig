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

namespace BackOfficeDefaultTwigBundle\Service\Navigation;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Grants everything: for the settings of the menu, which list the entries of every administrator
 * and not only those the one reading them may open. It guards nothing.
 */
#[Exclude]
final readonly class EveryRight implements AuthorizationCheckerInterface
{
    public function isGranted(mixed $attribute, mixed $subject = null): bool
    {
        return true;
    }
}
