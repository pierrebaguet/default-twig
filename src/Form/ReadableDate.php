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

            if ('' !== $typed && null === self::read($typed)) {
                $context->addViolation($translator->trans(self::MESSAGE));
            }
        });
    }

    /**
     * The date typed, null when it is not written as the message asks: "05/01/2027" is the fifth
     * of January for some and the first of May for PHP, it is never guessed.
     */
    public static function read(string $typed): ?\DateTimeImmutable
    {
        if (1 !== preg_match('/^\d{4}-\d{1,2}-\d{1,2}(?:(?:T|\s+)\d{1,2}:\d{2}(?::\d{2})?)?$/D', $typed)) {
            return null;
        }

        try {
            $date = new \DateTimeImmutable($typed);
        } catch (\Exception) {
            return null;
        }

        // 31 February is read as a day of March, with a warning.
        $errors = \DateTimeImmutable::getLastErrors();

        return false === $errors || 0 === $errors['warning_count'] + $errors['error_count'] ? $date : null;
    }
}
