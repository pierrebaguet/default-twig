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

namespace BackOfficeDefaultTwigBundle\Service\I18n;

/**
 * An amount as a merchant types it in a field: with the decimal separator of the language of the
 * screen, two decimals at least, and no grouping. The digits stay the ones a keyboard sends and the
 * separator is a comma or a dot, the only two the forms read back.
 */
final class DecimalField
{
    public static function format(string|float|int|null $amount, string $locale): string
    {
        if (null === $amount || '' === $amount) {
            return '';
        }

        $written = \is_string($amount) && is_numeric($amount) && !str_contains(strtolower($amount), 'e')
            ? $amount
            : number_format((float) $amount, 6, '.', '');
        [$whole, $decimals] = explode('.', $written, 2) + [1 => ''];
        $decimals = str_pad(rtrim($decimals, '0'), 2, '0');

        $separator = (new \NumberFormatter($locale, \NumberFormatter::DECIMAL))->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);

        return $whole.(',' === $separator ? ',' : '.').$decimals;
    }
}
