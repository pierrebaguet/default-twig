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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Shipping;

use PHPUnit\Framework\TestCase;

/** The filter of the countries to add to a shipping zone runs in the browser: its source is all there is to read here. */
final class AreaCountryFilterTest extends TestCase
{
    public function testTheFilterReadsTheNameOfACountryThatHasStates(): void
    {
        $script = (string) file_get_contents(\dirname(__DIR__, 3).'/assets/controllers/bo-area-edit_controller.js');

        self::assertMatchesRegularExpression('/\n    filter\(\) \{.*?closest\(\'optgroup\'\)\?\.label.*?\n    \}/s', $script, 'Such a country is a group of options: its name is the label of the group.');
    }
}
