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

use Psr\Log\AbstractLogger;

/**
 * Stops the first statement that names a refused table, before its rows are read.
 */
final class MessageDataWatcher extends AbstractLogger
{
    private ?MessageDataRefused $refusal = null;

    /**
     * @param list<string> $refusedTables
     */
    public function __construct(private readonly array $refusedTables)
    {
    }

    public function refusal(): ?MessageDataRefused
    {
        return $this->refusal;
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        // A statement cannot read a table without naming it. What follows a dot is a column.
        $statement = str_replace('`', '', strtolower((string) $message));
        $statement = (string) preg_replace('/\border\s+by\b/', '', $statement);
        preg_match_all('/(?<![\w.])\w+/', $statement, $names);
        $refused = array_intersect($names[0], $this->refusedTables);

        if ([] !== $refused) {
            $this->refusal ??= new MessageDataRefused(\sprintf('The message reads data out of the rights of the administrator: %s', implode(', ', array_unique($refused))));

            throw $this->refusal;
        }
    }
}
