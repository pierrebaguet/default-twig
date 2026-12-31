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
use BackOfficeDefaultTwigBundle\DTO\Navigation\MenuEntryChoice;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationEntry;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationSection;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationSlot;

/**
 * The entries of the side menu one may show or hide, in the order of the menu: its sections, the
 * sections the modules draw and the links they add. An entry the theme puts in a section of its
 * own follows that section.
 */
final readonly class MenuEntryChoices
{
    public function __construct(
        private NavigationBuilder $navigation,
        private NavigationHooks $hooks,
        private MenuVisibility $visibility,
    ) {
    }

    /**
     * @return list<MenuEntryChoice>
     */
    public function all(string $locale): array
    {
        $hidden = $this->visibility->hidden();
        $choices = [];

        foreach ($this->navigation->completeGroups($locale) as $group) {
            foreach ($group->items as $item) {
                $choices = $item instanceof NavigationSlot
                    ? [...$choices, ...$this->sectionsOfModules($item, $hidden)]
                    : [...$choices, $this->section($item, $hidden)];
            }
        }

        return $choices;
    }

    /**
     * Shows or hides the entries given by key. A key the menu does not hold is left out.
     *
     * @param array<string, bool> $shown
     *
     * @return array{shown: list<string>, hidden: list<string>} the labels of the entries that changed
     */
    public function save(array $shown, string $locale): array
    {
        $changes = ['shown' => [], 'hidden' => []];
        $accepted = [];

        foreach ($this->all($locale) as $choice) {
            foreach ([$choice, ...$choice->links] as $entry) {
                if ($entry->locked || !isset($shown[$entry->key]) || $shown[$entry->key] === $entry->shown) {
                    continue;
                }

                $accepted[$entry->key] = $shown[$entry->key];
                $changes[$shown[$entry->key] ? 'shown' : 'hidden'][] = $entry->label;
            }
        }

        if ([] !== $accepted) {
            $this->visibility->store($this->visibility->hidden()->with($accepted));
        }

        return $changes;
    }

    private function section(NavigationSection $section, HiddenMenuEntries $hidden): MenuEntryChoice
    {
        $key = HiddenMenuEntries::sectionKey($section->key);
        $links = [];

        foreach ($section->entries as $entry) {
            if (null !== $entry->visibilityKey) {
                $links[] = $this->link($entry, $entry->visibilityKey, $hidden);
            }
        }

        return new MenuEntryChoice($key, $section->label, $section->icon, !$hidden->hides($key), HiddenMenuEntries::isLocked($key), links: $links);
    }

    private function link(NavigationEntry $entry, string $key, HiddenMenuEntries $hidden): MenuEntryChoice
    {
        return new MenuEntryChoice($key, $entry->label, $entry->icon ?? 'bi-puzzle', !$hidden->hides($key), moduleCode: $entry->moduleCode);
    }

    /**
     * @return list<MenuEntryChoice>
     */
    private function sectionsOfModules(NavigationSlot $slot, HiddenMenuEntries $hidden): array
    {
        $choices = [];

        foreach ($this->hooks->moduleSections($slot->hookName) as $code => $label) {
            $key = HiddenMenuEntries::moduleSectionKey($code);
            $choices[] = new MenuEntryChoice($key, $label ?? $code, 'bi-puzzle', !$hidden->hides($key), moduleCode: $code);
        }

        return $choices;
    }
}
