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

use BackOfficeDefaultTwigBundle\DTO\Navigation\HiddenMenuEntries;
use Thelia\Model\ConfigQuery;

/**
 * Keeps the entries of the side menu the shop chose not to show, for all its administrators.
 */
final readonly class MenuVisibility
{
    public const string CONFIG_KEY = 'back_office_hidden_menu_entries';

    public function hidden(): HiddenMenuEntries
    {
        $stored = json_decode((string) ConfigQuery::read(self::CONFIG_KEY, ''), true);

        // An unreadable setting hides nothing: a menu too long is better than a menu lost.
        return new HiddenMenuEntries(\is_array($stored) ? array_values(array_filter($stored, is_string(...))) : []);
    }

    public function store(HiddenMenuEntries $hidden): void
    {
        // Kept out of the system variables: it is set from its own screen.
        ConfigQuery::write(self::CONFIG_KEY, json_encode($hidden->keys(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), false, true);
    }
}
