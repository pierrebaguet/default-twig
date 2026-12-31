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

final readonly class NavigationEntry
{
    /**
     * @param string|null $moduleCode    the module that adds the link, null for an entry of the theme
     * @param string|null $visibilityKey what names the link in the setting that hides it (HiddenMenuEntries), null when it cannot be hidden alone
     */
    public function __construct(
        public string $label,
        public string $url,
        public NavigationMatch $match,
        public ?string $testId = null,
        public ?string $htmlId = null,
        public ?string $icon = null,
        public ?NavigationBadge $badge = null,
        public bool $separatorBefore = false,
        public bool $current = false,
        public ?string $moduleCode = null,
        public ?string $visibilityKey = null,
    ) {
    }

    public function withSeparatorBefore(): self
    {
        return new self(
            $this->label,
            $this->url,
            $this->match,
            $this->testId,
            $this->htmlId,
            $this->icon,
            $this->badge,
            true,
            $this->current,
            $this->moduleCode,
            $this->visibilityKey,
        );
    }

    public function markedCurrent(bool $current): self
    {
        return new self(
            $this->label,
            $this->url,
            $this->match,
            $this->testId,
            $this->htmlId,
            $this->icon,
            $this->badge,
            $this->separatorBefore,
            $current,
            $this->moduleCode,
            $this->visibilityKey,
        );
    }
}
