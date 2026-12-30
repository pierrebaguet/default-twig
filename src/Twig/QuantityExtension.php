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

use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Domain\Catalog\Quantity\QuantityFormatter;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Quantity\UnitCode;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `{{ quantity|format_quantity(decimals, unitCode, locale) }}`: a quantity with the decimals of its
 * combination and the symbol of its unit, in the language given or else the admin's ("1,25 kg"). The
 * core writes it; each theme only declares its own filter. The e-mail and PDF templates call it
 * with the language of their document.
 */
final class QuantityExtension extends AbstractExtension
{
    public function __construct(
        private readonly QuantityFormatter $formatter,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('format_quantity', fn (float|int|string|null $quantity, int|string|null $decimals = 0, ?string $unitCode = null, ?string $locale = null): string => $this->formatter->format((float) $quantity, (int) $decimals, UnitCode::tryFrom((string) $unitCode), $locale ?? $this->requestStack->getCurrentRequest()?->getLocale())),
            new TwigFilter('format_exact_quantity', $this->formatExact(...)),
        ];
    }

    /**
     * Like `format_quantity`, but never rounds away a decimal the quantity has (up to 3): what was
     * ordered stays exact even when the article has since been given fewer decimals.
     */
    private function formatExact(float|int|string|null $quantity, int|string|null $decimals = 0, ?string $unitCode = null): string
    {
        $quantity = (float) $quantity;
        $decimals = (int) $decimals;
        $unit = UnitCode::tryFrom((string) $unitCode);
        $locale = $this->requestStack->getCurrentRequest()?->getLocale();
        $shown = max($decimals, \strlen(substr((string) strrchr(rtrim(number_format($quantity, 3, '.', ''), '0'), '.'), 1)));

        // The unit follows the article, not the digits shown: sold by the piece, it carries none.
        return null !== $unit && QuantityScale::isSoldByMeasure($decimals)
            ? $this->formatter->formatMeasure($quantity, $shown, $unit, $locale)
            : $this->formatter->format($quantity, $shown, null, $locale);
    }
}
