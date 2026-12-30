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

namespace BackOfficeDefaultTwigBundle\EventListener;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Catalog\ProductFilters;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierWriteGate;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\HttpFoundation\RequestPath;
use Thelia\Core\Security\AccessManager;

/**
 * Drops the supplier filter of the back-office lists for an administrator who may not see the
 * suppliers: which products a supplier supplies is the suppliers' data. Every reader of the
 * filters (ProductFilters::fromRequest()) then sees no such filter, whatever the address says.
 * Runs once the session and the administrator are known, before the controller.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 0)]
final readonly class SupplierFilterGuardListener
{
    public function __construct(private AdminAccessChecker $access)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$request->query->has(ProductFilters::KEY_SUPPLIER) || !RequestPath::isBackOffice($request)) {
            return;
        }

        if (!$this->access->can(SupplierWriteGate::RESOURCE, AccessManager::VIEW)) {
            $request->query->remove(ProductFilters::KEY_SUPPLIER);
        }
    }
}
