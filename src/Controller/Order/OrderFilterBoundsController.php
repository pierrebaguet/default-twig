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

namespace BackOfficeDefaultTwigBundle\Controller\Order;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Order\OrderFilterCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;

/**
 * The bounds of the range sliders of the order list, read when its filter panel opens: they
 * walk every order of the shop. Same access check as the list itself.
 */
final readonly class OrderFilterBoundsController
{
    public function __construct(
        private AdminAccessChecker $access,
        private OrderFilterCatalog $catalog,
    ) {
    }

    #[Route('/admin/orders/filter-bounds', name: 'admin.order.filter_bounds', methods: ['GET'])]
    public function __invoke(): Response
    {
        if ($denied = $this->access->check(AdminResources::ORDER, [], AccessManager::VIEW)) {
            return $denied;
        }

        // Let go of the lock of the session: the figures may take seconds to read, and the
        // administrator who applies a filter or leaves meanwhile would wait for them. Not by
        // Session::save(): the next read of the administrator would open it, and lock it, again.
        session_write_close();

        return new JsonResponse([
            'amount' => $this->catalog->amountBounds(),
            'items' => $this->catalog->itemsBounds(),
        ]);
    }
}
