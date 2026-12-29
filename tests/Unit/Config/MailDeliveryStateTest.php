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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Config;

use BackOfficeDefaultTwigBundle\DependencyInjection\Compiler\MailDeliveryStateCompilerPass;
use BackOfficeDefaultTwigBundle\Service\Configuration\MailDeliveryState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class MailDeliveryStateTest extends TestCase
{
    /**
     * @param array<string, string> $transports
     */
    #[DataProvider('transports')]
    public function testTheTransportsOfTheMailerSayWhetherAMailLeaves(array $transports, bool $switchedOff): void
    {
        $container = new ContainerBuilder();
        $container->register('mailer.transports', \stdClass::class)->setArguments([$transports]);
        $container->register(MailDeliveryState::class)->setPublic(true);
        $container->addCompilerPass(new MailDeliveryStateCompilerPass());
        $container->compile();

        self::assertSame($switchedOff, $container->get(MailDeliveryState::class)->isSwitchedOff());
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function transports(): iterable
    {
        yield 'the value a shop ships with' => [['main' => 'null://null'], true];
        yield 'a mail server' => [['main' => 'smtp://mail.example.com:25'], false];
        yield 'transports of the project, the default one first' => [['shop' => 'smtp://mail.example.com:25', 'none' => 'null://null'], false];
        yield 'no transport known' => [[], false];
    }
}
