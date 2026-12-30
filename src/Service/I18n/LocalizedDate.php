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
 * The dates the presenters write, the way the language of the administrator does.
 */
final class LocalizedDate
{
    public static function day(\DateTimeInterface $date, string $locale): string
    {
        return self::format($date, $locale, \IntlDateFormatter::NONE);
    }

    public static function minute(\DateTimeInterface $date, string $locale): string
    {
        return self::format($date, $locale, \IntlDateFormatter::SHORT);
    }

    private static function format(\DateTimeInterface $date, string $locale, int $time): string
    {
        return (string) (new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, $time, $date->getTimezone()))->format($date);
    }
}
