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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\DTO\Navigation;

use BackOfficeDefaultTwigBundle\DTO\Navigation\HiddenMenuEntries;
use PHPUnit\Framework\TestCase;

final class HiddenMenuEntriesTest extends TestCase
{
    public function testAnEntryNobodyHidIsShown(): void
    {
        $hidden = new HiddenMenuEntries(['section.order']);

        self::assertTrue($hidden->hides('section.order'));
        self::assertFalse($hidden->hides('section.customer'));
        self::assertFalse($hidden->hides('module.JustInstalled'));
        self::assertFalse($hidden->hides(null), 'An entry with no key follows its section.');
    }

    public function testTheConfigurationIsNeverHiddenWhateverIsStored(): void
    {
        self::assertFalse((new HiddenMenuEntries(['section.configuration']))->hides('section.configuration'));
        self::assertSame([], (new HiddenMenuEntries())->with(['section.configuration' => false])->keys());
    }

    public function testAChangeLeavesTheEntriesItDoesNotNameAsTheyWere(): void
    {
        $hidden = (new HiddenMenuEntries(['section.order', 'module.SwitchedOff']))->with(['section.order' => true, 'section.customer' => false]);

        self::assertSame(['module.SwitchedOff', 'section.customer'], $hidden->keys());
        self::assertSame(['SwitchedOff'], $hidden->moduleCodes());
    }

    public function testALinkIsNamedByItsIdOrElseByItsPathAndNeverByItsTitle(): void
    {
        self::assertSame('link.Comment.tools_menu_comment', HiddenMenuEntries::moduleLinkKey('Comment', 'tools_menu_comment', 'https://shop.test/admin/module/comments'));
        self::assertSame('link.Comment./admin/module/comments', HiddenMenuEntries::moduleLinkKey('Comment', null, 'https://shop.test/admin/module/comments?page=2'));
        self::assertNull(HiddenMenuEntries::moduleLinkKey(null, 'an-id', '/admin/module/comments'));
    }
}
