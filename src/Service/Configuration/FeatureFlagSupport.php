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

/**
 * The theme installs on a core that may predate the feature flags: the configuration
 * then offers no screen for them, and their routes answer 404.
 */
final class FeatureFlagSupport
{
    /**
     * Whether the core carries the feature flags, read on a class shipped with them.
     */
    public static function coreHasFeatureFlags(): bool
    {
        return class_exists('Thelia\Domain\FeatureFlag\FeatureFlags');
    }
}
