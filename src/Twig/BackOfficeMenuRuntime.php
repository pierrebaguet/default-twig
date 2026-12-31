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

namespace BackOfficeDefaultTwigBundle\Twig;

use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationGroup;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationSection;
use BackOfficeDefaultTwigBundle\Service\Navigation\MenuVisibility;
use BackOfficeDefaultTwigBundle\Service\Navigation\NavigationBuilder;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\RuntimeExtensionInterface;

final readonly class BackOfficeMenuRuntime implements RuntimeExtensionInterface
{
    public function __construct(
        private NavigationBuilder $builder,
        private RequestStack $requestStack,
        private MenuVisibility $visibility,
    ) {
    }

    /**
     * @return list<NavigationGroup>
     */
    public function menu(): array
    {
        $request = $this->requestStack->getCurrentRequest();

        return $this->builder->groups(
            $request?->getPathInfo() ?? '',
            $request?->query->all() ?? [],
            $request?->getLocale() ?? 'en_US',
            $this->visibility->hidden(),
        );
    }

    public function section(string $key): ?NavigationSection
    {
        $request = $this->requestStack->getCurrentRequest();

        return $this->builder->section(
            $key,
            $request?->getPathInfo() ?? '',
            $request?->query->all() ?? [],
            $request?->getLocale() ?? 'en_US',
        );
    }
}
