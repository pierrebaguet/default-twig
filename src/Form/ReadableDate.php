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

namespace BackOfficeDefaultTwigBundle\Form;

use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The rule of a date typed in a text field: a day of the calendar that can be read, said in
 * words that tell how to write it.
 */
final class ReadableDate
{
    public const string MESSAGE = 'This date cannot be read: write it as YYYY-MM-DD, followed by HH:MM if the time matters.';

    public static function constraint(TranslatorInterface $translator): Callback
    {
        return new Callback(static function (mixed $value, ExecutionContextInterface $context) use ($translator): void {
            $typed = trim((string) $value);

            if ('' !== $typed && !self::isReadable($typed)) {
                $context->addViolation($translator->trans(self::MESSAGE));
            }
        });
    }

    private static function isReadable(string $typed): bool
    {
        try {
            new \DateTimeImmutable($typed);
        } catch (\Exception) {
            return false;
        }

        // 31 February is read as a day of March, with a warning.
        $errors = \DateTimeImmutable::getLastErrors();

        return false === $errors || 0 === $errors['warning_count'] + $errors['error_count'];
    }
}
