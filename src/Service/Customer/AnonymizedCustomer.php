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

namespace BackOfficeDefaultTwigBundle\Service\Customer;

use Thelia\Domain\Customer\Service\CustomerAnonymizer;
use Thelia\Model\Customer;

/**
 * An anonymized customer keeps its orders and nobody behind them: the address the core
 * gives it is the only trace of the erasure.
 */
final class AnonymizedCustomer
{
    public static function is(Customer $customer): bool
    {
        return str_ends_with((string) $customer->getEmail(), '@'.CustomerAnonymizer::ANONYMIZED_EMAIL_DOMAIN);
    }
}
