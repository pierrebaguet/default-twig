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
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierInput;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierOrderPresenter;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierOrderWriteGate;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierPresenter;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierWriteGate;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Purchasing\Exception\SupplierLinkNotFoundException;
use Thelia\Domain\Purchasing\Supplier\LeadTime;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkService;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplier;
use Twig\Environment;

/**
 * The suppliers tab of the product sheet: for each combination, its suppliers with their
 * reference, price, pack, minimum and lead time, the main one first. A line is copied onto every
 * combination of the product in one click. The purchase prices only show, and are only written,
 * with the right on them: without it the stored price is kept whatever the form sends.
 */
#[Route('/admin/products/{productId}/suppliers', name: 'admin.product.supplier.', requirements: ['productId' => '\d+'])]
final readonly class ProductSupplierController
{
    /** AdminResources::PURCHASE_PRICE, spelled out so the theme still boots on a core without the suppliers. */
    public const PRICE_RESOURCE = 'admin.purchase-price';

    public function __construct(
        private AdminAccessChecker $access,
        private SupplierWriteGate $gate,
        private SupplierRepository $suppliers,
        private SupplierPresenter $presenter,
        private SupplierLinkService $links,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private SupplierOrderRepository $orders,
        private SupplierOrderPresenter $orderPresenter,
        private AdminFlash $flash,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'tab', methods: ['GET'])]
    public function tab(int $productId, Request $request): Response
    {
        if ($this->access->check(SupplierWriteGate::RESOURCE, [], AccessManager::VIEW)) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        $locale = $request->getLocale();
        $combinations = $this->suppliers->combinationsOf($productId, $locale);
        $linksByCombination = $this->suppliers->linksOf(array_map(static fn (array $combination): int => $combination['id'], $combinations));
        $rows = [];

        foreach ($combinations as $combination) {
            $rows[] = $combination + ['links' => array_map(self::link(...), $linksByCombination[$combination['id']] ?? [])];
        }

        return new Response($this->twig->render('@BackOfficeDefaultTwig/catalog/product/_suppliers_tab.html.twig', [
            'product_id' => $productId,
            'combinations' => $rows,
            'supplier_choices' => $this->suppliers->activeChoices(),
            'currencies' => $this->presenter->currencies(),
            'can_update' => $this->access->can(SupplierWriteGate::RESOURCE, AccessManager::UPDATE),
            'can_create' => $this->access->can(SupplierWriteGate::RESOURCE, AccessManager::CREATE),
            'can_see_prices' => $this->access->can(self::PRICE_RESOURCE, AccessManager::VIEW),
            'can_write_prices' => $this->access->can(self::PRICE_RESOURCE, AccessManager::UPDATE),
            // What the open orders still bring of the product, to who may see the supplier orders.
            'open_order_lines' => $this->access->can(SupplierOrderWriteGate::RESOURCE, AccessManager::VIEW)
                ? $this->orderPresenter->productLines($this->orders->openLinesOfProduct($productId), $locale)
                : [],
            'expected_quantities' => $this->access->can(SupplierOrderWriteGate::RESOURCE, AccessManager::VIEW)
                ? $this->orderPresenter->productQuantities(array_map(static fn (array $combination): int => $combination['id'], $combinations), $locale)
                : [],
        ]));
    }

    /**
     * Saves one line: an existing link when `link_id` is given, else links the chosen supplier
     * to the combination (the first supplier of a combination becomes its main one).
     */
    #[Route('', name: 'save', methods: ['POST'])]
    public function save(int $productId, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Product suppliers update', $this->tabUrl($productId), $productId, 'Suppliers saved.', function () use ($productId, $request): string {
            $mayWritePrice = $this->access->can(self::PRICE_RESOURCE, AccessManager::UPDATE);
            $linkId = (int) $request->request->get('link_id', 0);

            if ($linkId > 0) {
                $link = $this->ownLink($productId, $linkId);
                $this->links->update($linkId, SupplierInput::link($request, (string) $linkId, $link->getPrice(), $mayWritePrice));

                return \sprintf('Supplier link %d of product %d saved', $linkId, $productId);
            }

            $combinationId = (int) $request->request->get('product_sale_elements_id', 0);
            if (!ProductSaleElementsQuery::create()->filterById($combinationId)->filterByProductId($productId)->exists()) {
                throw SupplierLinkNotFoundException::forSaleElements($combinationId);
            }

            $link = $this->links->attach((int) $request->request->get('supplier_id', 0), $combinationId, SupplierInput::link($request, 'new', null, $mayWritePrice));

            return \sprintf('Supplier %d linked to combination %d', (int) $link->getSupplierId(), $combinationId);
        }, keepInput: true);
    }

    #[Route('/{linkId}/copy', name: 'copy', methods: ['POST'], requirements: ['linkId' => '\d+'])]
    public function copy(int $productId, int $linkId, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Product suppliers update', $this->tabUrl($productId), $productId, 'The line was copied onto every combination.', function () use ($productId, $linkId): string {
            $this->ownLink($productId, $linkId);
            // Without the right to write the purchase prices, the prices of the other combinations stay.
            $copied = $this->links->copyToSiblings($linkId, $this->access->can(self::PRICE_RESOURCE, AccessManager::UPDATE));

            return \sprintf('Supplier link %d copied onto %d combination(s) of product %d', $linkId, $copied, $productId);
        });
    }

    #[Route('/{linkId}/main', name: 'main', methods: ['POST'], requirements: ['linkId' => '\d+'])]
    public function main(int $productId, int $linkId, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Product suppliers update', $this->tabUrl($productId), $productId, 'Main supplier changed.', function () use ($productId, $linkId): string {
            $this->ownLink($productId, $linkId);
            $this->links->makeMain($linkId);

            return \sprintf('Supplier link %d made main on product %d', $linkId, $productId);
        });
    }

    #[Route('/{linkId}/delete', name: 'delete', methods: ['POST'], requirements: ['linkId' => '\d+'])]
    public function delete(int $productId, int $linkId, Request $request): Response
    {
        return $this->gate->run($request, AccessManager::UPDATE, 'Product suppliers update', $this->tabUrl($productId), $productId, 'Supplier removed from the combination.', function () use ($productId, $linkId, $request): string {
            $this->ownLink($productId, $linkId);
            $left = $this->links->detach($linkId);

            if ([] !== $left) {
                $this->flash->add($request, 'warning', $this->translator->trans('Nothing will be ordered from a supplier for %refs%: ordered at each sale, it has no supplier left. Link one, or change what happens when it is out of stock.', ['%refs%' => implode(', ', $left)]));
            }

            return \sprintf('Supplier link %d removed from product %d', $linkId, $productId);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function link(ProductSaleElementsSupplier $link): array
    {
        $supplier = $link->getSupplier();
        $leadTime = LeadTime::resolve(
            null === $link->getLeadTimeDays() ? null : (int) $link->getLeadTimeDays(),
            null === $supplier->getLeadTimeDays() ? null : (int) $supplier->getLeadTimeDays(),
        );

        return [
            'id' => (int) $link->getId(),
            'supplier_id' => (int) $link->getSupplierId(),
            'supplier_name' => (string) $supplier->getName(),
            'supplier_active' => 1 === (int) $supplier->getActive(),
            'currency' => (string) $supplier->getCurrency()->getCode(),
            'supplier_ref' => $link->getSupplierRef(),
            'price' => $link->getPrice(),
            'pack_quantity' => $link->getPackQuantity(),
            'minimum_quantity' => $link->getMinimumQuantity(),
            'lead_time_days' => $link->getLeadTimeDays(),
            'retained_lead_time' => $leadTime,
            'is_main' => 1 === (int) $link->getIsMain(),
            'do_not_reorder' => 1 === (int) $link->getDoNotReorder(),
        ];
    }

    private function ownLink(int $productId, int $linkId): ProductSaleElementsSupplier
    {
        $link = $this->suppliers->findLink($linkId);

        if (null === $link || (int) $link->getProductSaleElements()->getProductId() !== $productId) {
            throw SupplierLinkNotFoundException::withId($linkId);
        }

        return $link;
    }

    private function tabUrl(int $productId): string
    {
        return $this->urls->generate('admin.products.update', ['product_id' => $productId, 'current_tab' => 'suppliers']);
    }
}
