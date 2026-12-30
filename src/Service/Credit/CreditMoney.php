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

namespace BackOfficeDefaultTwigBundle\Service\Credit;

use Thelia\Domain\Credit\Service\CreditAmount;
use Thelia\Domain\Payment\Service\CurrencyMinorUnit;
use Thelia\Model\Currency;

/**
 * Formats the amounts of the credit screens, read as DECIMAL strings, the way the admin reads
 * them: the currency code and the locale of the interface. The amounts are added and compared as
 * strings by the core and rounded here once, to the decimals of their currency, at the moment they are
 * displayed, never before: an outstanding shown is the one that was computed.
 */
final readonly class CreditMoney
{
    private const SCALE = 1_000_000;

    /**
     * @param string      $decimal      a DECIMAL(16,6), as the core and the columns give it
     * @param string|null $currencyCode ISO 4217 code; the default currency of the shop when null
     */
    public function format(string $decimal, string $locale, ?string $currencyCode = null): string
    {
        $code = $currencyCode ?? (string) Currency::getDefaultCurrency()->getCode();

        return (new \NumberFormatter($locale, \NumberFormatter::CURRENCY))->formatCurrency((float) CreditAmount::round($decimal, CurrencyMinorUnit::decimalsOf($code)), $code);
    }

    /**
     * The amount proposed in a field: rounded to the decimals of its currency, what a settlement accepts.
     */
    public static function field(string $decimal, string $currencyCode): string
    {
        $decimals = CurrencyMinorUnit::decimalsOf($currencyCode);

        return number_format((float) CreditAmount::round($decimal, $decimals), $decimals, '.', '');
    }

    /**
     * The amount as an administrator types it back into a field: exact, without the zeros of the column.
     */
    public static function plain(?string $decimal): string
    {
        if (null === $decimal || '' === $decimal) {
            return '';
        }

        $normalized = CreditAmount::normalize($decimal);

        return str_contains($normalized, '.') ? rtrim(rtrim($normalized, '0'), '.') : $normalized;
    }

    /**
     * The amount in cents, rounded half away from zero, computed on integers.
     */
    public static function cents(string $decimal): int
    {
        $negative = str_starts_with($decimal, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($decimal, '-'), 2), 2, '');
        $millionths = (int) $whole * self::SCALE + (int) str_pad(substr($fraction, 0, 6), 6, '0');
        $cents = intdiv($millionths + 5000, 10000);

        return $negative ? -$cents : $cents;
    }
}
