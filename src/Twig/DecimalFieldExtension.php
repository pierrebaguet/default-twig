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

use BackOfficeDefaultTwigBundle\Service\I18n\DecimalField;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `{{ amount|decimal_field }}`: the value of an amount field in the language of the screen, "212,50"
 * in French, as the amounts shown next to it are written.
 */
final class DecimalFieldExtension extends AbstractExtension
{
    public function __construct(
        private readonly RequestStack $requestStack,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('decimal_field', fn (string|float|int|null $amount): string => DecimalField::format($amount, $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en_US')),
        ];
    }
}
