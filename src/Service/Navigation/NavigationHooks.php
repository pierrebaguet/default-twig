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

/**
 * The links the modules add to a section of the menu through its `main.top-menu-*` hook.
 */
interface NavigationHooks
{
    /**
     * @return list<array{url: string, title: string, id: string|null, module: string|null}> `module` is the code of the module that adds the link
     */
    public function fragments(string $hookName): array;

    /**
     * The modules that draw a section of their own in a hook of the menu, by code, with the name the
     * menu shows for it: null when the module draws nothing for the administrator asking.
     *
     * @return array<string, string|null>
     */
    public function moduleSections(string $hookName): array;
}
