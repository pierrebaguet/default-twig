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
use BackOfficeDefaultTwigBundle\Service\Customer\CustomerChoiceProvider;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;

/**
 * The search box of the shared customer picker (coupon conditions, reserved sales and price
 * rules), over every customer and not only the ones the page listed.
 */
final readonly class CustomerPickerController
{
    public function __construct(
        private AdminAccessChecker $access,
        private CustomerChoiceProvider $choices,
    ) {
    }

    #[Route('/admin/customers/picker', name: 'admin.customers.picker', methods: ['GET'])]
    public function search(Request $request): Response
    {
        // The coupon screen names customers on the coupon right alone: the same right searches
        // them, without their e-mail address (CustomerChoiceProvider).
        if (!$this->access->canView(AdminResources::CUSTOMER)
            && ($denied = $this->access->check(AdminResources::COUPON, [], AccessManager::VIEW))) {
            return $denied;
        }

        return new JsonResponse($this->choices->search((string) $request->query->get('q', '')));
    }
}
