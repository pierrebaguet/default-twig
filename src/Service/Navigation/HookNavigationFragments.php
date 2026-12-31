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

use BackOfficeDefaultTwigBundle\Twig\HookExtension;
use Symfony\Component\DomCrawler\Crawler;

final readonly class HookNavigationFragments implements NavigationHooks
{
    public function __construct(private HookExtension $hooks)
    {
    }

    public function fragments(string $hookName): array
    {
        $fragments = [];

        foreach ($this->hooks->hookBlockByModule($hookName, ['fields' => 'id,class,url,title']) as ['module' => $module, 'fragment' => $fragment]) {
            $url = (string) $fragment->get('url');
            $title = (string) $fragment->get('title');

            if ('' === $url || '' === $title) {
                continue;
            }

            $id = (string) $fragment->get('id');
            $fragments[] = ['url' => $url, 'title' => $title, 'id' => '' === $id ? null : $id, 'module' => $module];
        }

        return $fragments;
    }

    public function moduleSections(string $hookName): array
    {
        return array_map($this->firstLinkText(...), $this->hooks->hookByModule($hookName));
    }

    /**
     * A module draws its section as the theme does, its name in the first `nav-link`.
     */
    private function firstLinkText(string $html): ?string
    {
        if ('' === trim($html)) {
            return null;
        }

        $link = (new Crawler($html))->filterXPath('//*[contains(concat(" ", normalize-space(@class), " "), " nav-link ")]');
        $text = 0 === $link->count() ? '' : $link->first()->text();

        return '' === $text ? null : $text;
    }
}
