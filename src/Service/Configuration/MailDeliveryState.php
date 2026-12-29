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

namespace BackOfficeDefaultTwigBundle\Service\Configuration;

/**
 * Whether the shop drops every mail: a null:// transport, the one of the MAILER_DSN a shop ships with,
 * takes a message and reports nothing, so a send that "succeeded" reached nobody.
 */
final readonly class MailDeliveryState
{
    /**
     * @param array<string, string> $transports the DSN of each transport of the mailer, the default one first, set by MailDeliveryStateCompilerPass
     */
    public function __construct(private array $transports = [])
    {
    }

    public function isSwitchedOff(): bool
    {
        return str_starts_with(trim((string) (array_values($this->transports)[0] ?? '')), 'null:');
    }
}
