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

namespace BackOfficeDefaultTwigBundle\Service\Listing;

/**
 * The name or the reference of a row, linked to its sheet: a target easier to reach than the
 * action button at the end of the row. A long name breaks over several lines.
 */
final readonly class LinkCell
{
    public static function html(string $url, string $text): string
    {
        return \sprintf(
            '<div class="bo-datatable__wrap"><a href="%s" class="text-decoration-none fw-semibold">%s</a></div>',
            htmlspecialchars($url),
            htmlspecialchars($text),
        );
    }
}
