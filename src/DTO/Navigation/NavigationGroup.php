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
 * A run of sections under one optional visible title.
 */
final readonly class NavigationGroup
{
    /**
     * @param list<NavigationSection|NavigationSlot> $items
     */
    public function __construct(
        public string $key,
        public ?string $title,
        public array $items,
    ) {
    }

    /**
     * A slot counts: with every section hidden, the modules still draw theirs.
     */
    public function isEmpty(): bool
    {
        return [] === $this->items;
    }
}
