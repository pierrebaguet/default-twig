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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Template;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A write without its token is refused: a form that forgets it shows a button that never works.
 */
final class PostFormsCarryATokenTest extends TestCase
{
    /** Forms that write nothing, or whose script sends the token. */
    private const WITHOUT_TOKEN = [
        'configuration/admin-logs/list.html.twig',
        'file/_form.html.twig',
        'two-factor-verify.html.twig',
    ];

    public function testEveryPostFormOfTheThemeCarriesTheToken(): void
    {
        $theme = \dirname(__DIR__, 3);
        $forgotten = [];

        foreach ((new Finder())->files()->in($theme)->exclude(['tests', 'vendor', 'node_modules', 'var'])->name('*.html.twig')->sortByName() as $file) {
            preg_match_all('#<form\b[^>]*method="post".*?</form>#is', $file->getContents(), $forms);

            foreach ($forms[0] as $form) {
                if (1 !== preg_match('/_token|form_end|form_rest|\btoken\(\)/', $form)) {
                    $forgotten[$file->getRelativePathname()] = true;
                }
            }
        }

        self::assertSame(self::WITHOUT_TOKEN, array_keys($forgotten));
    }
}
