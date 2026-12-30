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

namespace BackOfficeDefaultTwigBundle\Controller\Catalog;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\Purchasing\MarginScreens;
use BackOfficeDefaultTwigBundle\Service\Purchasing\PriceFromCostScreen;
use BackOfficeDefaultTwigBundle\Service\SaleUnit\RestrictedAdminGuard;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Purchasing\Exception\InvalidPriceTargetException;
use Thelia\Domain\Purchasing\Exception\StalePricePreviewException;
use Thelia\Domain\Purchasing\Margin\BulkPricePreview;
use Thelia\Log\Tlog;
use Thelia\Model\Currency;
use Thelia\Tools\TokenProvider;
use Twig\Environment;

/**
 * "Set the price from the cost" on a selection of the product list, in two steps: a preview of
 * the old and new prices that writes nothing, then the application, which computes the same
 * preview again from the same choice, refuses it when it no longer matches the one the merchant
 * saw, and writes it in one transaction. Reserved to who may see the purchase prices AND write
 * the products, and refused to an administrator restricted to some sale units: the prices it
 * writes hold for every sale unit.
 */
final class ProductPriceFromCostController
{
    private const LIST_ROUTE = 'admin.products.default';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly AdminLogger $adminLogger,
        private readonly PriceFromCostScreen $screen,
        private readonly RestrictedAdminGuard $restricted,
        private readonly TokenProvider $tokens,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
    ) {
    }

    #[Route('/admin/products/price-from-cost/preview', name: 'admin.product.price-from-cost.preview', methods: ['POST'])]
    public function preview(Request $request): Response
    {
        if ($denied = $this->denied($request)) {
            return $denied;
        }

        $productIds = $this->productIds($request);
        if ([] === $productIds) {
            return $this->back($request, $this->translator->trans('No product selected.'), 'warning');
        }

        try {
            $preview = $this->screen->preview($productIds, (string) $request->request->get('mode', ''), (string) $request->request->get('value', ''));
        } catch (InvalidPriceTargetException $refusal) {
            return $this->back($request, $this->translator->trans($refusal->getMessage()), 'danger');
        }

        return new Response($this->twig->render('@BackOfficeDefaultTwig/catalog/product/price_from_cost_preview.html.twig', [
            'preview' => $preview,
            'mode' => $preview->target->mode->value,
            'value' => $preview->target->value,
            'fingerprint' => $preview->fingerprint(),
            'product_ids' => $productIds,
            'currency' => (string) Currency::getDefaultCurrency()->getCode(),
            'apply_url' => $this->urls->generate('admin.product.price-from-cost.apply'),
            'list_url' => $this->urls->generate(self::LIST_ROUTE),
        ]));
    }

    #[Route('/admin/products/price-from-cost/apply', name: 'admin.product.price-from-cost.apply', methods: ['POST'])]
    public function apply(Request $request): Response
    {
        if ($denied = $this->denied($request)) {
            return $denied;
        }

        $productIds = $this->productIds($request);
        if ([] === $productIds) {
            return $this->back($request, $this->translator->trans('No product selected.'), 'warning');
        }

        try {
            $preview = $this->screen->preview($productIds, (string) $request->request->get('mode', ''), (string) $request->request->get('value', ''));
            $preview->assertSameAs((string) $request->request->get('fingerprint', ''));
            $count = $this->screen->apply($preview);
        } catch (InvalidPriceTargetException|StalePricePreviewException $refusal) {
            return $this->back($request, $this->translator->trans($refusal->getMessage()), 'danger');
        } catch (\Throwable $failure) {
            // All or nothing: the core rolled every price back. The reason may name tables or
            // columns: it goes to the log, the screen says only that nothing changed.
            Tlog::getInstance()->error(\sprintf('Prices from the cost refused: %s', $failure->getMessage()));

            return $this->back($request, $this->translator->trans('No price was changed: the update was refused. The reason is in the log of the shop.'), 'danger');
        }

        $this->adminLogger->log(
            AdminResources::PRODUCT,
            AccessManager::UPDATE,
            \sprintf('Prices set from the cost on %d combinations of %d products (%s %s)', $count, \count($productIds), $preview->target->mode->value, $preview->target->value),
        );

        return $this->back($request, $this->summary($preview, $count), 'success');
    }

    private function summary(BulkPricePreview $preview, int $count): string
    {
        $message = $this->translator->trans('%count% prices set from the cost', ['%count%' => $count]);

        if ([] !== $preview->skipped) {
            $message .= ' · '.$this->translator->trans('%count% combinations left as they are', ['%count%' => \count($preview->skipped)]);
        }

        return $message;
    }

    private function denied(Request $request): ?Response
    {
        if (!MarginScreens::coreComputesPrices()) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        // Both rights: who sees the purchase prices, and who writes the products.
        if ($denied = $this->access->check(MarginScreens::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        if ($denied = $this->access->check(AdminResources::PRODUCT, [], AccessManager::UPDATE)) {
            return $denied;
        }

        if ($denied = $this->restricted->denyIfRestricted(AdminResources::PRODUCT, AccessManager::UPDATE)) {
            return $denied;
        }

        $this->tokens->checkToken((string) $request->request->get('_token', ''));

        return null;
    }

    /**
     * @return list<int>
     */
    private function productIds(Request $request): array
    {
        $ids = [];
        foreach ($request->request->all('product_ids') as $value) {
            if ((int) $value > 0) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }

    private function back(Request $request, string $message, string $level): RedirectResponse
    {
        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($level, $message);
        }

        return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
    }
}
