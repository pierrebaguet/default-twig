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
 * An entry of the side menu as its settings screen offers it: shown or hidden, with the links the
 * modules add under it.
 */
final readonly class MenuEntryChoice
{
    /**
     * @param string|null           $moduleCode the module that adds the entry, null for an entry of the theme
     * @param list<MenuEntryChoice> $links
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $icon,
        public bool $shown,
        public bool $locked = false,
        public ?string $moduleCode = null,
        public array $links = [],
    ) {
    }
}
