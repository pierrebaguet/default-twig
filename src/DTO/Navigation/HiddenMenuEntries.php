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
 * The entries of the side menu the shop chose not to show, by key. Whatever is not listed is
 * shown: an entry the list has never heard of, from a module just installed, is in the menu.
 *
 * Three kinds of keys: a section of the theme, the section a module draws itself, and a link a
 * module adds to a section of the theme.
 */
final readonly class HiddenMenuEntries
{
    /** Never hidden, whatever is stored: the way back to the setting. */
    public const string LOCKED_SECTION = 'configuration';

    private const string SECTION = 'section.';
    private const string MODULE_SECTION = 'module.';
    private const string MODULE_LINK = 'link.';

    /**
     * @param list<string> $keys
     */
    public function __construct(private array $keys = [])
    {
    }

    public static function sectionKey(string $section): string
    {
        return self::SECTION.$section;
    }

    public static function moduleSectionKey(string $moduleCode): string
    {
        return self::MODULE_SECTION.$moduleCode;
    }

    /**
     * The id a module gives its link stays the same from one language to the other, unlike its
     * title; the path stands for it when there is none. A link whose module is not known has no key.
     */
    public static function moduleLinkKey(?string $moduleCode, ?string $id, string $url): ?string
    {
        if (null === $moduleCode) {
            return null;
        }

        return self::MODULE_LINK.$moduleCode.'.'.($id ?? (string) parse_url($url, \PHP_URL_PATH));
    }

    public static function isLocked(string $key): bool
    {
        return self::sectionKey(self::LOCKED_SECTION) === $key;
    }

    public function hides(?string $key): bool
    {
        return null !== $key && !self::isLocked($key) && \in_array($key, $this->keys, true);
    }

    /**
     * The modules whose own section is hidden.
     *
     * @return list<string>
     */
    public function moduleCodes(): array
    {
        $codes = [];

        foreach ($this->keys as $key) {
            if (str_starts_with($key, self::MODULE_SECTION)) {
                $codes[] = substr($key, \strlen(self::MODULE_SECTION));
            }
        }

        return $codes;
    }

    /**
     * The same list once the given entries are shown or hidden. The others keep their state: the
     * entry of a module switched off is still hidden the day the module comes back.
     *
     * @param array<string, bool> $shown
     */
    public function with(array $shown): self
    {
        $keys = array_fill_keys($this->keys, true);

        foreach ($shown as $key => $isShown) {
            if ($isShown || self::isLocked($key)) {
                unset($keys[$key]);
            } else {
                $keys[$key] = true;
            }
        }

        return new self(array_map(strval(...), array_keys($keys)));
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return $this->keys;
    }
}
