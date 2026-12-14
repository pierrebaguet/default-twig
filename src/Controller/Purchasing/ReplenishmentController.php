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

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFlash;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormErrorRenderer;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormToken;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\Purchasing\ReplenishmentScreen;
use BackOfficeDefaultTwigBundle\Service\Purchasing\SupplierOrderWriteGate;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Purchasing\Enum\SalesForecastMode;
use Thelia\Domain\Purchasing\Exception\InvalidReplenishmentSettingException;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentDraftCreator;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Model\SupplierOrder;
use Twig\Environment;

/**
 * The "To order" screen: what to order again, by supplier, with the quantities to keep or change,
 * and the drafts it creates in one go. Nothing is sent to a supplier from here.
 */
#[Route('/admin/replenishment', name: 'admin.replenishment.')]
final class ReplenishmentController
{
    private const LIST_ROUTE = 'admin.replenishment.list';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly AdminFormToken $token,
        private readonly AdminFormErrorRenderer $errorRenderer,
        private readonly AdminLogger $adminLogger,
        private readonly AdminFlash $flash,
        private readonly ReplenishmentScreen $screen,
        private readonly ReplenishmentDraftCreator $drafts,
        private readonly SupplierOrderWriteGate $gate,
        private readonly Environment $twig,
        private readonly RouterInterface $router,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        if ($denied = $this->access->check(ReplenishmentScreen::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $shown = $request->query->get('supplier');

        return new Response($this->twig->render('@BackOfficeDefaultTwig/purchasing/replenishment/list.html.twig', $this->screen->view(
            $this->screen->plan(),
            \is_string($shown) && '' !== $shown ? $shown : null,
            $request->getLocale(),
        )));
    }

    #[Route('/create-orders', name: 'create-orders', methods: ['POST'])]
    public function createOrders(Request $request): Response
    {
        if ($denied = $this->access->check(ReplenishmentScreen::RESOURCE, [], AccessManager::CREATE)) {
            return $denied;
        }

        $back = new RedirectResponse($this->router->generate(self::LIST_ROUTE));

        if (!$this->token->isValid($request)) {
            return $back;
        }

        $quantities = ReplenishmentScreen::quantitiesFrom($request);

        if ([] === $quantities) {
            $this->flash->add($request, 'warning', $this->translator->trans('Check at least one line with a quantity above zero.'));

            return $back;
        }

        try {
            $drafts = $this->drafts->createDrafts($quantities, $request->getLocale());
        } catch (SupplierOrderRefusedException $refusal) {
            $this->errorRenderer->refuse($this->translator->trans('Supplier orders creation'), $this->translator->trans('The orders could not be created: %reason%', ['%reason%' => $this->gate->refusalMessage($refusal)]));

            return $back;
        } catch (\Throwable $failure) {
            $this->errorRenderer->refuse($this->translator->trans('Supplier orders creation'), $this->translator->trans('The orders could not be created. Please try again.'), null, $failure);

            return $back;
        }

        $refs = implode(', ', array_map(static fn (SupplierOrder $draft): string => (string) $draft->getRef(), $drafts));
        $this->adminLogger->log(ReplenishmentScreen::RESOURCE, AccessManager::CREATE, \sprintf('Supplier orders %s created from the replenishment', $refs));
        $this->flash->add($request, 'success', $this->translator->trans('%count% draft supplier order(s) created: %refs%. Read them, then send them.', ['%count%' => \count($drafts), '%refs%' => $refs]));

        // The drafts are read and sent from the list of the supplier orders, when the theme has it.
        $supplierOrders = $this->screen->supplierOrderListUrl();

        return null === $supplierOrders ? $back : new RedirectResponse($supplierOrders);
    }

    #[Route('/settings', name: 'settings', methods: ['POST'])]
    public function settings(Request $request): Response
    {
        if ($denied = $this->access->check(ReplenishmentScreen::RESOURCE, [], AccessManager::UPDATE)) {
            return $denied;
        }

        $back = new RedirectResponse($this->router->generate(self::LIST_ROUTE));

        if (!$this->token->isValid($request)) {
            return $back;
        }

        $forecastDays = filter_var($request->request->get('forecast_days'), \FILTER_VALIDATE_INT);
        $coverageDays = filter_var($request->request->get('coverage_days'), \FILTER_VALIDATE_INT);
        // A form without the field leaves the mode as it is.
        $forecastMode = null;

        if ($request->request->has('forecast_mode')) {
            $forecastMode = SalesForecastMode::tryFrom((string) $request->request->get('forecast_mode'));

            if (null === $forecastMode) {
                $this->errorRenderer->refuse($this->translator->trans('Replenishment settings'), $this->translator->trans('The sales forecast is simple or seasonal.'));

                return $back;
            }
        }

        // Offered only by a core that counts a default lead time; a form without the field leaves it as it is.
        $defaultLeadTimeDays = null;

        if ($request->request->has('default_lead_time_days') && null !== $this->screen->defaultLeadTimeDays()) {
            $defaultLeadTimeDays = filter_var($request->request->get('default_lead_time_days'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => ReplenishmentSettings::MAXIMUM_DAYS]]);

            if (false === $defaultLeadTimeDays) {
                $this->errorRenderer->refuse($this->translator->trans('Replenishment settings'), $this->translator->trans('The default lead time is a whole number of days, from 0 to %maximum%.', ['%maximum%' => ReplenishmentSettings::MAXIMUM_DAYS]));

                return $back;
            }
        }

        try {
            $this->screen->saveSettings(false === $forecastDays ? 0 : $forecastDays, false === $coverageDays ? 0 : $coverageDays, $defaultLeadTimeDays);
        } catch (InvalidReplenishmentSettingException) {
            $this->errorRenderer->refuse($this->translator->trans('Replenishment settings'), $this->translator->trans('Both durations are a whole number of days, from 1 to %maximum%.', ['%maximum%' => ReplenishmentSettings::MAXIMUM_DAYS]));

            return $back;
        }

        if (null !== $forecastMode) {
            $this->screen->settings()->saveForecastMode($forecastMode);
        }

        $this->adminLogger->log(ReplenishmentScreen::RESOURCE, AccessManager::UPDATE, \sprintf('Replenishment settings: %d days of sales, %d days of coverage%s%s', $forecastDays, $coverageDays, null === $forecastMode ? '' : ', '.$forecastMode->value.' forecast', null === $defaultLeadTimeDays ? '' : ', '.$defaultLeadTimeDays.' days of default lead time'));
        $this->flash->add($request, 'success', $this->translator->trans('Replenishment settings saved.'));

        return $back;
    }
}
