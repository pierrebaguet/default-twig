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

namespace BackOfficeDefaultTwigBundle\Controller\Purchasing;

use BackOfficeDefaultTwigBundle\Repository\SupplierOrderRepository;
use BackOfficeDefaultTwigBundle\Repository\SupplierRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFlash;
use BackOfficeDefaultTwigBundle\Service\I18n\DecimalField;
use BackOfficeDefaultTwigBundle\Service\Purchasing\InvalidSupplierOrderInputException;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierOrderPresenter;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierOrderWriteGate;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierWriteGate;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\ListSort;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderDocumentUnavailableException;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierAcknowledgement;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderPdfService;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderSender;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\SupplierOrderLineTableMap;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\SupplierOrderQuery;
use Twig\Environment;

/**
 * The supplier orders of the shop: the list, the sheet of an order with its lines, its sending,
 * the acknowledgement of the supplier, its receptions and its purchase order in PDF.
 *
 * Every action checks the right on the supplier orders first; every write also checks the token.
 */
#[Route('/admin/supplier-orders', name: 'admin.supplier_order.')]
final class SupplierOrderController
{
    private const LIST_ROUTE = 'admin.supplier_order.list';
    private const VIEW_ROUTE = 'admin.supplier_order.view';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly SupplierOrderWriteGate $gate,
        private readonly AdminFlash $flash,
        private readonly SupplierOrderRepository $orders,
        private readonly SupplierRepository $suppliers,
        private readonly SupplierOrderPresenter $presenter,
        private readonly SupplierOrderService $service,
        private readonly SupplierOrderReceiver $receiver,
        private readonly SupplierOrderSender $sender,
        private readonly SupplierOrderPdfService $pdf,
        private readonly SecurityContext $securityContext,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        if ($denied = $this->access->check(SupplierOrderWriteGate::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        // The total is a purchase figure: without the right on the prices it neither shows nor sorts.
        $showPrices = $this->access->canView(SupplierOrderPresenter::PRICE_RESOURCE);
        $sort = ListSort::fromRequest($request, $showPrices ? SupplierOrderRepository::SORTABLE_FIELDS : array_values(array_diff(SupplierOrderRepository::SORTABLE_FIELDS, ['total'])), 'id', 'desc');
        $states = array_keys($this->presenter->stateLabels());
        $state = (string) $request->query->get('state', '');
        $filters = [
            'supplier_id' => (int) $request->query->get('supplier_id', 0),
            'state' => \in_array($state, $states, true) ? $state : '',
            'late' => '1' === (string) $request->query->get('late', ''),
        ];

        $result = $this->orders->search($filters['supplier_id'] > 0 ? $filters['supplier_id'] : null, '' === $filters['state'] ? null : $filters['state'], $filters['late'], $sort->field, $sort->direction, (int) $request->query->get('page', 1));

        return new Response($this->twig->render('@BackOfficeDefaultTwig/purchasing/supplier-order/list.html.twig', [
            'rows' => $this->presenter->rows($result['rows'], $request->getLocale()),
            'total' => $result['total'],
            'current_page' => $result['page'],
            'last_page' => $result['lastPage'],
            'filters' => $filters,
            'sort_field' => $sort->field,
            'sort_direction' => $sort->direction,
            'states' => $this->presenter->stateLabels(),
            'show_prices' => $showPrices,
            // The supplier filter is dropped for who may not read the suppliers (SupplierFilterGuardListener): it is not offered.
            'can_filter_by_supplier' => $this->access->can(SupplierWriteGate::RESOURCE, AccessManager::VIEW),
            'supplier_choices' => $this->suppliers->allChoices(),
            'active_suppliers' => $this->suppliers->activeChoices(),
        ]));
    }

    #[Route('/create', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        return $this->gate->run($request, AccessManager::CREATE, 'Supplier order creation', $this->urls->generate(self::LIST_ROUTE), null, 'Supplier order created.', function () use ($request): array {
            $order = $this->service->createDraft((int) $request->request->get('supplier_id', 0));

            return [\sprintf('Supplier order %s created', (string) $order->getRef()), $this->urls->generate(self::VIEW_ROUTE, ['id' => $order->getId()])];
        });
    }

    #[Route('/{id}', name: 'view', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function view(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(SupplierOrderWriteGate::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $order = $this->orders->find($id);
        if (null === $order) {
            return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
        }

        return new Response($this->twig->render('@BackOfficeDefaultTwig/purchasing/supplier-order/view.html.twig', $this->presenter->sheet($order, $request->getLocale()) + [
            'can_update' => $this->access->can(SupplierOrderWriteGate::RESOURCE, AccessManager::UPDATE),
            'locale' => str_replace('_', '-', $request->getLocale()),
        ]));
    }

    /**
     * Articles to add, found by the start of a reference, a name or an EAN code.
     */
    #[Route('/{id}/search', name: 'search', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function search(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(SupplierOrderWriteGate::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $order = $this->orders->find($id);
        if (null === $order) {
            return new JsonResponse(['error' => $this->translator->trans('This supplier order does not exist.')], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['results' => $this->orders->searchSaleElements($id, (int) $order->getSupplierId(), (string) $request->query->get('q', ''), $request->getLocale(), $this->access->canView(SupplierOrderPresenter::PRICE_RESOURCE))]);
    }

    /**
     * Adds an article: by its combination, or by an EAN code that must match exactly (a scanner).
     */
    #[Route('/{id}/lines', name: 'line.add', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function addLine(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order update', $this->viewUrl($id), $id, 'Line added.', function () use ($id, $request): array {
            $saleElementsId = (int) $request->request->get('product_sale_elements_id', 0);
            $ean = trim((string) $request->request->get('ean', ''));

            if ($saleElementsId <= 0 && '' !== $ean) {
                $saleElementsId = $this->orders->saleElementIdByEan($ean) ?? throw SupplierOrderRefusedException::saleElementNotFound(0);
            }

            $quantity = $this->number($request->request->get('quantity'));
            $line = $this->service->addLine($id, $saleElementsId, $quantity, $request->getLocale());

            return [\sprintf('Line %d added to supplier order %d', (int) $line->getId(), $id), null, ['line_id' => (int) $line->getId(), 'title' => (string) $line->getTitle()]];
        });
    }

    #[Route('/{id}/lines/{lineId}', name: 'line.save', methods: ['POST'], requirements: ['id' => '\d+', 'lineId' => '\d+'])]
    public function saveLine(int $id, int $lineId, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order update', $this->viewUrl($id), $id, 'Line saved.', function () use ($id, $lineId, $request): array {
            $this->requireOwnLine($id, $lineId);
            $entered = $this->number($request->request->get('quantity')) ?? 0.0;
            $line = $this->service->updateLine($lineId, $entered, $this->priceToWrite($request, $lineId));

            $notice = null;
            if (abs((float) $line->getQuantity() - $entered) > 0.000001) {
                $notice = $this->translator->trans('The quantity was changed to %quantity% to respect the minimum and the pack of the supplier.', ['%quantity%' => rtrim(rtrim(number_format((float) $line->getQuantity(), 4, '.', ''), '0'), '.')]);

                if (!$this->gate->wantsJson($request)) {
                    $this->flash->add($request, 'warning', $notice);
                }
            }

            $answer = ['notice' => $notice, 'quantity' => (float) $line->getQuantity()];
            if ($this->access->canView(SupplierOrderPresenter::PRICE_RESOURCE)) {
                $answer['unit_price'] = DecimalField::format($line->getUnitPrice(), $request->getLocale());
            }

            return [\sprintf('Line %d of supplier order %d saved', $lineId, $id), null, $answer];
        });
    }

    #[Route('/{id}/lines/{lineId}/delete', name: 'line.delete', methods: ['POST'], requirements: ['id' => '\d+', 'lineId' => '\d+'])]
    public function deleteLine(int $id, int $lineId, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order update', $this->viewUrl($id), $id, 'Line removed.', function () use ($id, $lineId): string {
            $this->requireOwnLine($id, $lineId);
            $this->service->removeLine($lineId);

            return \sprintf('Line %d removed from supplier order %d', $lineId, $id);
        });
    }

    /**
     * The expected date of the order and whether its dates set the restock date of the articles.
     */
    #[Route('/{id}/settings', name: 'settings', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function settings(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order update', $this->viewUrl($id), $id, 'Supplier order saved.', function () use ($id, $request): string {
            $expectedOn = $this->date($request->request->get('expected_on'));
            if (null !== $expectedOn) {
                $this->service->setExpectedOn($id, $expectedOn);
            } elseif ($request->request->has('expected_on') && null !== SupplierOrderQuery::create()->findPk($id)?->getExpectedOn()) {
                // The core changes an expected date, it does not take it away: say so rather than "saved".
                throw InvalidSupplierOrderInputException::expectedDateRemoval($id);
            }
            $this->service->setUpdatesRestockDate($id, '1' === (string) $request->request->get('updates_restock_date', '0'));

            return \sprintf('Supplier order %d settings saved', $id);
        }, keepInput: true);
    }

    #[Route('/{id}/send', name: 'send', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function send(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order sending', $this->viewUrl($id), $id, 'The purchase order was sent to the supplier.', function () use ($id, $request): string {
            $message = trim((string) $request->request->get('message', ''));
            $storeEmail = trim((string) ConfigQuery::getStoreEmail());
            $copyTo = '1' === (string) $request->request->get('copy_to_store', '') && '' !== $storeEmail ? [$storeEmail] : [];

            $this->sender->send($id, '' === $message ? null : $message, $copyTo, $request->getLocale(), $this->adminId());

            return \sprintf('Supplier order %d sent by e-mail', $id);
        }, keepInput: true);
    }

    #[Route('/{id}/mark-sent', name: 'mark-sent', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function markSent(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order sending', $this->viewUrl($id), $id, 'The order is marked as sent.', function () use ($id): string {
            $this->service->markSent($id, new \DateTimeImmutable());

            return \sprintf('Supplier order %d marked as sent', $id);
        });
    }

    #[Route('/{id}/confirm', name: 'confirm', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function confirm(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order confirmation', $this->viewUrl($id).'#supplier-order-confirmation', $id, 'The confirmation of the supplier is noted.', function () use ($id, $request): string {
            $lines = [];
            foreach ($request->request->all('lines') as $lineId => $confirmed) {
                $confirmed = \is_array($confirmed) ? $confirmed : [];
                $lines[(int) $lineId] = [
                    'quantity' => $this->number($confirmed['quantity'] ?? null),
                    'date' => $this->date($confirmed['date'] ?? null),
                ];
            }

            $reference = trim((string) $request->request->get('acknowledgement_ref', ''));
            $this->service->confirm($id, new SupplierAcknowledgement($this->date($request->request->get('acknowledged_on')), '' === $reference ? null : $reference, $lines));

            return \sprintf('Supplier order %d confirmed by the supplier', $id);
        }, keepInput: true);
    }

    #[Route('/{id}/receive', name: 'receive', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function receive(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order reception', $this->viewUrl($id), $id, 'The goods are in stock.', function () use ($id, $request): string {
            $quantities = [];
            foreach ($request->request->all('received') as $lineId => $quantity) {
                $quantities[(int) $lineId] = $this->number($quantity) ?? 0.0;
            }

            // What the screen showed received on each line: a form sent twice, or after another
            // reception, is refused instead of bringing the goods in twice.
            $receivedSeen = [];
            foreach ($request->request->all('received_seen') as $lineId => $received) {
                $receivedSeen[(int) $lineId] = $this->number($received) ?? -1.0;
            }

            $this->receiver->receive($id, $quantities, $this->adminId(), $this->updatesPurchasePrice($request), $receivedSeen);
            $this->warnOfSurplus($request, $id);

            return \sprintf('Reception on supplier order %d', $id);
        }, keepInput: true);
    }

    #[Route('/{id}/receive-all', name: 'receive-all', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function receiveAll(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order reception', $this->viewUrl($id), $id, 'Everything is in stock.', function () use ($id, $request): string {
            $this->receiver->receiveAll($id, $this->adminId(), $this->updatesPurchasePrice($request));

            return \sprintf('Full reception on supplier order %d', $id);
        });
    }

    #[Route('/{id}/cancel-reception', name: 'cancel-reception', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function cancelReception(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order reception', $this->viewUrl($id), $id, 'The last reception is cancelled.', function () use ($id, $request): string {
            // The page names the reception it shows as the last: a form sent twice, or after another
            // administrator cancelled or received, would otherwise take back another reception.
            $shown = (int) $request->request->get('reception_id', 0);
            if ($shown <= 0 || $shown !== $this->orders->lastStandingReceptionId($id)) {
                throw InvalidSupplierOrderInputException::receptionNotLast($shown);
            }

            $this->receiver->cancelLastReception($id, $this->adminId());

            return \sprintf('Last reception of supplier order %d cancelled', $id);
        });
    }

    #[Route('/{id}/close', name: 'close', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function close(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order update', $this->viewUrl($id), $id, 'The order is closed: what was left is given up.', function () use ($id): string {
            $this->service->close($id);

            return \sprintf('Supplier order %d closed', $id);
        });
    }

    #[Route('/{id}/cancel', name: 'cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function cancel(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier order update', $this->viewUrl($id), $id, 'The order is cancelled.', function () use ($id): string {
            $this->service->cancel($id);

            return \sprintf('Supplier order %d cancelled', $id);
        });
    }

    #[Route('/{id}/pdf', name: 'pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function pdf(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(SupplierOrderWriteGate::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        // The purchase order carries the purchase prices of its lines.
        if ($denied = $this->access->check(SupplierOrderPresenter::PRICE_RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $order = $this->orders->find($id);
        if (null === $order) {
            return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
        }

        try {
            $content = $this->pdf->render($order, $request->getLocale());
        } catch (SupplierOrderDocumentUnavailableException) {
            $this->flash->add($request, 'error', $this->translator->trans('The purchase order could not be produced.'));

            return new RedirectResponse($this->viewUrl($id));
        }

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => \sprintf('inline; filename="%s.pdf"', preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $order->getRef())),
        ]);
    }

    private function requireOwnLine(int $orderId, int $lineId): void
    {
        if (!$this->orders->hasLine($orderId, $lineId)) {
            throw SupplierOrderRefusedException::lineNotFound($lineId);
        }
    }

    /** A line received beyond what it awaited is accepted, with a warning. */
    private function warnOfSurplus(Request $request, int $id): void
    {
        // The reception wrote in SQL: read the lines again, not the ones the request pooled.
        SupplierOrderLineTableMap::clearInstancePool();
        SupplierOrderTableMap::clearInstancePool();

        $surplus = [];
        foreach ($this->orders->lines($id) as $row) {
            $line = $row['line'];
            if (\Thelia\Domain\Purchasing\SupplierOrder\ReceptionProgress::surplus($line) > 0.0) {
                $surplus[] = $line->getProductSaleElementsRef();
            }
        }

        if ([] !== $surplus) {
            $this->flash->add($request, 'warning', $this->translator->trans('More than expected was received on: %lines%. It is in stock all the same.', ['%lines%' => implode(', ', $surplus)]));
        }
    }

    /**
     * The price a line is saved with: the one posted when the administrator may change the purchase
     * prices and the sheet sent it, else the one the line already has.
     */
    private function priceToWrite(Request $request, int $lineId): ?string
    {
        if (!$this->access->canUpdate(SupplierOrderPresenter::PRICE_RESOURCE) || !$request->request->has('unit_price')) {
            return $this->orders->unitPriceOfLine($lineId);
        }

        $price = trim(str_replace(',', '.', (string) $request->request->get('unit_price', '')));

        return '' === $price ? null : $price;
    }

    private function updatesPurchasePrice(Request $request): bool
    {
        // Without the right on the purchase prices the box is not shown, and what is posted is ignored.
        return $this->access->canUpdate(SupplierOrderPresenter::PRICE_RESOURCE)
            && '1' === (string) $request->request->get('update_purchase_price', '0');
    }

    private function adminId(): ?int
    {
        $admin = $this->securityContext->getAdminUser();

        return null === $admin ? null : (int) $admin->getId();
    }

    /** Null for an empty field; a text that is not a number is refused, not read as empty. */
    private function number(mixed $value): ?float
    {
        $value = trim(str_replace(',', '.', (string) $value));

        if ('' === $value) {
            return null;
        }

        return is_numeric($value) ? (float) $value : throw InvalidSupplierOrderInputException::invalidNumber($value);
    }

    /** Null for an empty field; a text that is not a day of the calendar (31 February) is refused, not read as empty. */
    private function date(mixed $value): ?\DateTimeImmutable
    {
        $value = trim((string) $value);

        if ('' === $value) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return false !== $date && $date->format('Y-m-d') === $value ? $date : throw InvalidSupplierOrderInputException::invalidDate($value);
    }

    private function viewUrl(int $id): string
    {
        return $this->urls->generate(self::VIEW_ROUTE, ['id' => $id]);
    }
}
