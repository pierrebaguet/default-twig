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

namespace BackOfficeDefaultTwigBundle\DependencyInjection\Compiler;

use BackOfficeDefaultTwigBundle\Service\Configuration\MailDeliveryState;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Gives MailDeliveryState the transports the mailer sends through: a project or a module may set
 * them without MAILER_DSN, which then says nothing of what happens to a mail.
 */
final readonly class MailDeliveryStateCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition(MailDeliveryState::class) && $container->hasDefinition('mailer.transports')) {
            $container->getDefinition(MailDeliveryState::class)->setArgument('$transports', $container->getDefinition('mailer.transports')->getArgument(0));
        }
    }
}
