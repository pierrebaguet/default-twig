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

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Model\Order;
use Thelia\Model\SupplierOrderQuery;

/**
 * The supplier orders a customer order asked for when it was paid, for its sheet: only for an
 * administrator allowed to read the supplier orders, and only on a core that has them.
 */
final readonly class OrderSupplierOrdersContext
{
    public function __construct(
        private PurchasingSupport $purchasing,
        private AdminAccessChecker $access,
        private SupplierOrderPresenter $presenter,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @return array{supplier_orders: list<array{id: int, ref: string, supplier: string, state: string, state_label: string, alert: string, url: string}>|null}
     *                                null when the block is not shown
     */
    public function build(Order $order): array
    {
        if (!$this->purchasing->isAvailable() || !$this->access->canView(SupplierOrderWriteGate::RESOURCE)) {
            return ['supplier_orders' => null];
        }

        $labels = $this->presenter->stateLabels();
        $rows = [];
        $query = SupplierOrderQuery::create();

        if ($this->purchasing->hasSaleLineLinks()) {
            // The drafts the sales gather in: those with a line this customer order asked for, in one query.
            $query->where(\sprintf(
                'supplier_order.id IN (SELECT l.supplier_order_id FROM supplier_order_line l INNER JOIN supplier_order_line_order lo ON lo.supplier_order_line_id = l.id WHERE lo.order_id = %d)',
                (int) $order->getId(),
            ));
        } else {
            // The column only exists on a core without the links: named by string, which the core of the day may lack.
            $query->filterBy('OrderId', (int) $order->getId());
        }

        foreach ($query->joinWithSupplier()->orderById()->find() as $supplierOrder) {
            $state = (string) $supplierOrder->getState();
            $rows[] = [
                'id' => (int) $supplierOrder->getId(),
                'ref' => (string) $supplierOrder->getRef(),
                'supplier' => (string) $supplierOrder->getSupplier()?->getName(),
                'state' => $state,
                'state_label' => $labels[$state] ?? $state,
                'alert' => (string) $supplierOrder->getAlert(),
                'url' => $this->urls->generate('admin.supplier_order.view', ['id' => $supplierOrder->getId()]),
            ];
        }

        return ['supplier_orders' => $rows];
    }
}
