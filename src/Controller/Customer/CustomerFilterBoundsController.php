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

namespace BackOfficeDefaultTwigBundle\Controller\Customer;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Customer\CustomerFilterCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;

/**
 * The bounds of the range sliders of the customer list, read when its filter panel opens: they
 * walk every order of the shop. Same access check as the list itself.
 */
final readonly class CustomerFilterBoundsController
{
    public function __construct(
        private AdminAccessChecker $access,
        private CustomerFilterCatalog $catalog,
    ) {
    }

    #[Route('/admin/customers/filter-bounds', name: 'admin.customers.filter_bounds', methods: ['GET'])]
    public function __invoke(): Response
    {
        if ($denied = $this->access->check(AdminResources::CUSTOMER, [], AccessManager::VIEW)) {
            return $denied;
        }

        // Let go of the lock of the session: the figures may take seconds to read, and the
        // administrator who applies a filter or leaves meanwhile would wait for them. Not by
        // Session::save(): the next read of the administrator would open it, and lock it, again.
        session_write_close();

        // The figures come from the orders: without the right on them, the bounds of a shop with none.
        if (!$this->access->canView(AdminResources::ORDER)) {
            return new JsonResponse([
                'total' => ['min' => 0.0, 'max' => 100.0, 'step' => 10],
                'orders' => ['min' => 0, 'max' => 5, 'step' => 1],
            ]);
        }

        return new JsonResponse([
            'total' => $this->catalog->totalSpentBounds(),
            'orders' => $this->catalog->orderCountBounds(),
        ]);
    }
}
