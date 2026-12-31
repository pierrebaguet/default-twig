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
 * A section of the menu: either a direct link (`url`) or a group of entries that opens and closes.
 */
final readonly class NavigationSection
{
    public const KIND = 'section';

    /**
     * @param list<NavigationEntry> $entries
     * @param NavigationMatch|null  $match   the pages that stand for the section itself: the link of a
     *                                       direct section, or a landing page of a group that has no entry of its own
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $icon,
        public array $entries = [],
        public ?string $url = null,
        public ?NavigationMatch $match = null,
        public ?string $testId = null,
        public bool $current = false,
        public bool $expanded = false,
        public string $kind = self::KIND,
    ) {
    }

    public function isDirectLink(): bool
    {
        return null !== $this->url;
    }

    /**
     * The section without the links the shop hides, null when nothing is left of it.
     */
    public function without(HiddenMenuEntries $hidden): ?self
    {
        if ($hidden->hides(HiddenMenuEntries::sectionKey($this->key))) {
            return null;
        }

        if ($this->isDirectLink()) {
            return $this;
        }

        $entries = array_values(array_filter($this->entries, static fn (NavigationEntry $entry): bool => !$hidden->hides($entry->visibilityKey)));

        return [] === $entries ? null : $this->resolved($entries, $this->current, $this->expanded);
    }

    /**
     * @param list<NavigationEntry> $entries
     */
    public function resolved(array $entries, bool $current, bool $expanded): self
    {
        return new self($this->key, $this->label, $this->icon, $entries, $this->url, $this->match, $this->testId, $current, $expanded);
    }
}
