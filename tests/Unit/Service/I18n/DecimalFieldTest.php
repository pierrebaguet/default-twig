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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Service\I18n;

use BackOfficeDefaultTwigBundle\Service\I18n\DecimalField;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecimalFieldTest extends TestCase
{
    #[DataProvider('amounts')]
    public function testAnAmountIsWrittenAsItIsTyped(string|float|null $amount, string $locale, string $expected): void
    {
        self::assertSame($expected, DecimalField::format($amount, $locale));
    }

    /**
     * @return iterable<string, array{string|float|null, string, string}>
     */
    public static function amounts(): iterable
    {
        yield 'two decimals in French' => ['212.5', 'fr_FR', '212,50'];
        yield 'two decimals in English' => ['212.500000', 'en_US', '212.50'];
        yield 'the decimals it has are kept' => ['0.123400', 'fr_FR', '0,1234'];
        yield 'no grouping' => ['1500.000000', 'fr_FR', '1500,00'];
        yield 'a whole number' => ['12', 'de_DE', '12,00'];
        yield 'a number' => [2.5, 'fr_FR', '2,50'];
        yield 'Latin digits and a dot in Arabic' => ['212.5', 'ar_EG', '212.50'];
        yield 'nothing' => [null, 'fr_FR', ''];
        yield 'an empty text' => ['', 'fr_FR', ''];
    }
}
