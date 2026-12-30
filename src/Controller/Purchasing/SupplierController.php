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
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormToken;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\Purchasing\PurchasingSupport;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierInput;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierOrderWriteGate;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierPresenter;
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
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Exception\SupplierLinkNotFoundException;
use Thelia\Domain\Purchasing\Exception\SupplierNotFoundException;
use Thelia\Domain\Purchasing\Supplier\SupplierData;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkData;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkService;
use Thelia\Domain\Purchasing\Supplier\SupplierService;
use Thelia\Model\ProductSaleElementsQuery;
use Twig\Environment;

/**
 * The suppliers of the shop: the list, the sheet of one supplier with its contacts, its closures
 * and the combinations it supplies, and the quick creation from the product sheet.
 */
#[Route('/admin/suppliers', name: 'admin.supplier.')]
final class SupplierController
{
    private const LIST_ROUTE = 'admin.supplier.list';
    private const VIEW_ROUTE = 'admin.supplier.view';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly SupplierWriteGate $gate,
        private readonly AdminFormToken $token,
        private readonly AdminLogger $adminLogger,
        private readonly AdminFlash $flash,
        private readonly SupplierRepository $suppliers,
        private readonly SupplierPresenter $presenter,
        private readonly SupplierService $service,
        private readonly SupplierLinkService $links,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
        private readonly SupplierOrderRepository $orders,
        private readonly PurchasingSupport $purchasing,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        if ($denied = $this->access->check(SupplierWriteGate::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $sort = ListSort::fromRequest($request, SupplierRepository::SORTABLE_FIELDS, 'name');
        $filters = [
            'q' => trim((string) $request->query->get('q', '')),
            'active' => match ((string) $request->query->get('active')) {
                '1' => true,
                '0' => false,
                default => null,
            },
        ];

        $result = $this->suppliers->search('' === $filters['q'] ? null : $filters['q'], $filters['active'], $sort->field, $sort->direction, (int) $request->query->get('page', 1));

        return new Response($this->twig->render('@BackOfficeDefaultTwig/purchasing/supplier/list.html.twig', [
            'rows' => $this->presenter->rows($result['rows']),
            'total' => $result['total'],
            'current_page' => $result['page'],
            'last_page' => $result['lastPage'],
            'filters' => $filters,
            'sort_field' => $sort->field,
            'sort_direction' => $sort->direction,
            'currencies' => $this->presenter->currencies(),
        ]));
    }

    #[Route('/create', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        return $this->gate->run($request, AccessManager::CREATE, 'Supplier creation', $this->urls->generate(self::LIST_ROUTE), null, 'Supplier created.', function () use ($request): array {
            $supplier = $this->service->create(SupplierInput::supplier($request, true, $this->access->canView(ProductSupplierController::PRICE_RESOURCE)));

            return [\sprintf('Supplier %s created', (string) $supplier->getName()), $this->urls->generate(self::VIEW_ROUTE, ['id' => $supplier->getId()])];
        }, keepInput: true);
    }

    /**
     * Creates a supplier from the product sheet, with its name and currency, and links it to the
     * combination it was asked for. A JSON request gets the new supplier back; a form lands back
     * on the suppliers tab of the product.
     */
    #[Route('/quick-create', name: 'quick-create', methods: ['POST'])]
    public function quickCreate(Request $request): Response
    {
        $productId = (int) $request->request->get('product_id', 0);
        $back = $productId > 0
            ? $this->urls->generate('admin.products.update', ['product_id' => $productId, 'current_tab' => 'suppliers'])
            : $this->urls->generate(self::LIST_ROUTE);

        if (!$this->wantsJson($request)) {
            return $this->gate->run($request, AccessManager::CREATE, 'Supplier creation', $back, null, 'Supplier created.', fn (): string => $this->quickCreated($request));
        }

        if ($this->access->check(SupplierWriteGate::RESOURCE, [], AccessManager::CREATE)) {
            return new JsonResponse(['error' => $this->translator->trans('You are not allowed to create a supplier.')], Response::HTTP_FORBIDDEN);
        }

        if (!$this->token->isValid($request)) {
            return new JsonResponse(['error' => $this->translator->trans('The form has expired. Please reload the page.')], Response::HTTP_BAD_REQUEST);
        }

        try {
            $line = $this->quickCreated($request);
        } catch (InvalidSupplierDataException|SupplierNotFoundException|SupplierLinkNotFoundException $refusal) {
            return new JsonResponse(['error' => $this->gate->refusalMessage($refusal)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->adminLogger->log(SupplierWriteGate::RESOURCE, AccessManager::CREATE, $line);
        $supplier = $this->suppliers->find((int) $request->attributes->get('_created_supplier_id'));

        return new JsonResponse(['id' => $supplier?->getId(), 'name' => $supplier?->getName()]);
    }

    #[Route('/{id}', name: 'view', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function view(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(SupplierWriteGate::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $supplier = $this->suppliers->find($id);
        if (null === $supplier) {
            return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
        }

        return new Response($this->twig->render('@BackOfficeDefaultTwig/purchasing/supplier/view.html.twig', $this->presenter->sheet($supplier, $request->getLocale()) + [
            'can_update' => $this->access->can(SupplierWriteGate::RESOURCE, AccessManager::UPDATE),
            'can_delete' => $this->access->can(SupplierWriteGate::RESOURCE, AccessManager::DELETE),
            'can_see_prices' => $this->access->can(ProductSupplierController::PRICE_RESOURCE, AccessManager::VIEW),
            // Its orders, on a core that carries them, to who may see them.
            'order_count' => $this->access->can(SupplierOrderWriteGate::RESOURCE, AccessManager::VIEW) ? $this->orders->countOfSupplier($id) : null,
        ]));
    }

    #[Route('/{id}/save', name: 'save', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function save(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier update', $this->viewUrl($id), $id, 'Supplier saved.', function () use ($id, $request): string {
            $supplier = $this->suppliers->find($id) ?? throw SupplierNotFoundException::withId($id);
            $previousCurrencyId = (int) $supplier->getCurrencyId();
            $data = SupplierInput::supplier($request, 1 === (int) $supplier->getActive(), $this->access->canView(ProductSupplierController::PRICE_RESOURCE), $supplier->getMinimumOrderAmount(), $supplier->getFreeShippingAmount(), $this->purchasing->hasSaleLineLinks());

            $this->service->update($id, $data);

            if (null !== $data->currencyId && $data->currencyId !== $previousCurrencyId && $this->suppliers->countProducts($id) > 0) {
                $this->flash->add($request, 'warning', $this->translator->trans('The currency of the supplier changed: its prices are kept as they are and now read in the new currency.'));
            }

            return \sprintf('Supplier %d updated', $id);
        }, keepInput: true);
    }

    #[Route('/{id}/toggle-active', name: 'toggle-active', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function toggleActive(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier update', $this->viewUrl($id), $id, 'Supplier saved.', function () use ($id): string {
            $supplier = $this->suppliers->find($id) ?? throw SupplierNotFoundException::withId($id);
            $active = 1 !== (int) $supplier->getActive();
            $this->service->setActive($id, $active);

            return \sprintf('Supplier %d %s', $id, $active ? 'activated' : 'deactivated');
        });
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::DELETE, 'Supplier deletion', $this->viewUrl($id), $id, 'Supplier deleted.', function () use ($id, $request): array {
            $left = $this->service->delete($id);

            if ([] !== $left) {
                $this->flash->add($request, 'warning', $this->translator->trans('Nothing will be ordered from a supplier for %refs%: ordered at each sale, it has no supplier left. Link one, or change what happens when it is out of stock.', ['%refs%' => implode(', ', $left)]));
            }

            return [\sprintf('Supplier %d deleted', $id), $this->urls->generate(self::LIST_ROUTE)];
        });
    }

    #[Route('/{id}/closures', name: 'closure.add', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function addClosure(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier update', $this->viewUrl($id, 'closures'), $id, 'Closure added.', function () use ($id, $request): string {
            $this->service->addClosure($id, SupplierInput::date($request, 'starts_on'), SupplierInput::date($request, 'ends_on'), (string) $request->request->get('label', ''));

            return \sprintf('Closure added to supplier %d', $id);
        }, keepInput: true);
    }

    #[Route('/{id}/closures/{closureId}/delete', name: 'closure.delete', methods: ['POST'], requirements: ['id' => '\d+', 'closureId' => '\d+'])]
    public function deleteClosure(int $id, int $closureId, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier update', $this->viewUrl($id, 'closures'), $id, 'Closure removed.', function () use ($id, $closureId): string {
            $this->requireOwnClosure($id, $closureId);
            $this->service->removeClosure($closureId);

            return \sprintf('Closure %d removed from supplier %d', $closureId, $id);
        });
    }

    #[Route('/{id}/contacts', name: 'contact.save', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function saveContact(int $id, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier update', $this->viewUrl($id, 'contacts'), $id, 'Contact saved.', function () use ($id, $request): string {
            $contactId = (int) $request->request->get('contact_id', 0);
            $this->service->saveContact($id, $contactId > 0 ? $contactId : null, SupplierInput::contact($request));

            return \sprintf('Contact saved on supplier %d', $id);
        }, keepInput: true);
    }

    #[Route('/{id}/contacts/{contactId}/delete', name: 'contact.delete', methods: ['POST'], requirements: ['id' => '\d+', 'contactId' => '\d+'])]
    public function deleteContact(int $id, int $contactId, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Supplier update', $this->viewUrl($id, 'contacts'), $id, 'Contact removed.', function () use ($id, $contactId): string {
            if (!\in_array($contactId, array_map(static fn ($contact): int => (int) $contact->getId(), $this->suppliers->contacts($id)), true)) {
                throw new InvalidSupplierDataException('This contact does not belong to the supplier.', 'contact');
            }

            $this->service->removeContact($contactId);

            return \sprintf('Contact %d removed from supplier %d', $contactId, $id);
        });
    }

    private function quickCreated(Request $request): string
    {
        // The combination is checked before the supplier is created: a refusal leaves nothing behind.
        $combinationId = (int) $request->request->get('product_sale_elements_id', 0);
        $productId = (int) $request->request->get('product_id', 0);
        if ($combinationId > 0) {
            // The suppliers tab of the product links with the right to update the suppliers: so does this.
            if (!$this->access->can(SupplierWriteGate::RESOURCE, AccessManager::UPDATE)) {
                throw new InvalidSupplierDataException('You are not allowed to link a supplier to a combination.', 'product_sale_elements_id');
            }

            $combination = ProductSaleElementsQuery::create()->filterById($combinationId);
            if ($productId > 0) {
                $combination->filterByProductId($productId);
            }

            if (!$combination->exists()) {
                throw SupplierLinkNotFoundException::forSaleElements($combinationId);
            }
        }

        $currencyId = (int) $request->request->get('currency_id', 0);
        $supplier = $this->service->create(new SupplierData(
            name: (string) $request->request->get('name', ''),
            currencyId: $currencyId > 0 ? $currencyId : null,
        ));
        $request->attributes->set('_created_supplier_id', (int) $supplier->getId());

        if ($combinationId > 0) {
            $this->links->attach((int) $supplier->getId(), $combinationId, new SupplierLinkData());
        }

        return \sprintf('Supplier %s created from a product', (string) $supplier->getName());
    }

    private function requireOwnClosure(int $supplierId, int $closureId): void
    {
        foreach ($this->suppliers->closures($supplierId) as $closure) {
            if ((int) $closure->getId() === $closureId) {
                return;
            }
        }

        throw new InvalidSupplierDataException('This closure does not belong to the supplier.', 'closure');
    }

    private function wantsJson(Request $request): bool
    {
        return \in_array('application/json', $request->getAcceptableContentTypes(), true);
    }

    private function viewUrl(int $id, ?string $anchor = null): string
    {
        return $this->urls->generate(self::VIEW_ROUTE, ['id' => $id]).(null === $anchor ? '' : '#supplier-'.$anchor);
    }
}
