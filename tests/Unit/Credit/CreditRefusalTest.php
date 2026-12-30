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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Credit;

use BackOfficeDefaultTwigBundle\Service\Credit\CreditRefusal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;
use Thelia\Domain\Credit\Exception\InvalidSettlementException;

final class CreditRefusalTest extends TestCase
{
    public function testAnAmountMorePreciseThanTheCurrencySaysToRoundIt(): void
    {
        $refusal = new InvalidSettlementException('The amount 10.555 is more precise than the currency EUR, which has 2 decimals.');

        self::assertSame(
            'This amount has too many decimals for the currency, which holds 2: round it, then save again.',
            (new CreditRefusal(new IdentityTranslator()))->messageOf($refusal),
        );
    }
}
