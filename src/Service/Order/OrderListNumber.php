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

namespace BackOfficeDefaultTwigBundle\Service\Order;

use Thelia\Model\Order;

/**
 * The number an order is listed under in the order list. A module that numbers its
 * orders its own way decorates this service; the full reference stays over the link
 * whenever the number differs from it.
 */
interface OrderListNumber
{
    public function of(Order $order): string;
}
