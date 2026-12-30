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

namespace BackOfficeDefaultTwigBundle\Service\Purchasing;

/**
 * What an administrator sent to a supplier order screen cannot be used: a reception that is no
 * longer the one the page showed, a date or a number that is not one. The reason is a stable code
 * the write gate translates; nothing was written.
 */
final class InvalidSupplierOrderInputException extends \DomainException
{
    public const string RECEPTION_NOT_LAST = 'reception_not_last';
    public const string INVALID_DATE = 'invalid_date';
    public const string INVALID_NUMBER = 'invalid_number';
    public const string EXPECTED_DATE_REMOVAL = 'expected_date_removal';

    private function __construct(private readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function receptionNotLast(int $shown): self
    {
        return new self(self::RECEPTION_NOT_LAST, \sprintf('Reception %d is not the last standing reception of the order.', $shown));
    }

    public static function invalidDate(string $value): self
    {
        return new self(self::INVALID_DATE, \sprintf('"%s" is not a date of the form Y-m-d.', $value));
    }

    public static function invalidNumber(string $value): self
    {
        return new self(self::INVALID_NUMBER, \sprintf('"%s" is not a number.', $value));
    }

    public static function expectedDateRemoval(int $id): self
    {
        return new self(self::EXPECTED_DATE_REMOVAL, \sprintf('The expected date of the supplier order %d cannot be removed.', $id));
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
