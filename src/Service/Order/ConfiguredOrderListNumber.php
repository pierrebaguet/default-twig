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

use Thelia\Model\ConfigQuery;
use Thelia\Model\Order;

/**
 * The reference of the order, or its id when the configuration variable says the shop
 * reads its orders by id.
 */
final readonly class ConfiguredOrderListNumber implements OrderListNumber
{
    /** Configuration variable: 1 shows the order id in the list instead of its reference. */
    public const SHOWS_ORDER_ID = 'order_list_shows_order_id';

    public function of(Order $order): string
    {
        return (bool) ConfigQuery::read(self::SHOWS_ORDER_ID, false)
            ? (string) $order->getId()
            : (string) $order->getRef();
    }
}
