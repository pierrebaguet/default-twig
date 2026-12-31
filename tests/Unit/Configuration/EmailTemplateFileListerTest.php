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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Configuration;

use BackOfficeDefaultTwigBundle\Service\Configuration\EmailTemplateFileLister;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

/** The files a message can be written in, and only them. */
final class EmailTemplateFileListerTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir().'/'.uniqid('email-theme-', true);

        foreach (['order.html.twig', 'order.txt.twig', 'legacy.txt', 'default-text-layout.txt.twig', 'LICENSE.txt', 'README.md'] as $file) {
            (new Filesystem())->dumpFile($this->project.'/templates/email/default/'.$file, '');
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    public function testTheLicenceOfTheThemeIsNotOfferedAsATemplate(): void
    {
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn($this->project);

        self::assertSame([
            'layouts' => ['default-text-layout.txt'],
            'html_templates' => ['order.html'],
            'text_templates' => ['legacy.txt', 'order.txt'],
        ], (new EmailTemplateFileLister($kernel, new Filesystem()))->listForActiveTheme());
    }
}
