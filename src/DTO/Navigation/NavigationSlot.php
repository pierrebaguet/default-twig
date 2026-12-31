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

namespace BackOfficeDefaultTwigBundle\DTO\Navigation;

/**
 * A place in the menu where a module may draw its own markup through a hook.
 */
final readonly class NavigationSlot
{
    public const KIND = 'hook';

    /**
     * @param array<string, mixed> $parameters
     * @param list<string>         $hiddenModules the modules whose markup the shop leaves out of the menu
     */
    public function __construct(
        public string $hookName,
        public array $parameters = [],
        public string $kind = self::KIND,
        public array $hiddenModules = [],
    ) {
    }
}
