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

namespace BackOfficeDefaultTwigBundle\Controller\OrderApproval;

use BackOfficeDefaultTwigBundle\Repository\OrderApprovalRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\OrderApproval\OrderApprovalDecisionGate;
use BackOfficeDefaultTwigBundle\Service\OrderApproval\OrderApprovalFilters;
use BackOfficeDefaultTwigBundle\Service\OrderApproval\OrderApprovalListPresenter;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalNotFoundException;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalAdministration;
use Thelia\Domain\OrderApproval\Service\OrderApprovalReader;
use Thelia\Model\Admin;
use Twig\Environment;

/**
 * The order approval requests of the shop: the list by state, company and buyer, the sheet of
 * one request with its frozen lines and its history, and what the merchant does on it: decide in
 * place of an approver, extend the delay, close a request that no longer has a purpose.
 */
#[Route('/admin/order-approvals', name: 'admin.order-approval.')]
final class OrderApprovalController
{
    public const ACCEPT_LABEL = 'Approval request acceptance';
    public const REJECT_LABEL = 'Approval request refusal';
    public const EXTEND_LABEL = 'Approval request extension';
    public const CLOSE_LABEL = 'Approval request closing';

    public const PER_PAGE = 20;
    public const MAX_EXTENSION_DAYS = 90;

    private const LIST_ROUTE = 'admin.order-approval.list';
    private const VIEW_ROUTE = 'admin.order-approval.view';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly OrderApprovalReader $reader,
        private readonly OrderApprovalAdministration $administration,
        private readonly OrderApprovalDecisionGate $gate,
        private readonly OrderApprovalListPresenter $presenter,
        private readonly OrderApprovalRepository $repository,
        private readonly ClockInterface $clock,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly PortfolioAccess $portfolio,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        if ($denied = $this->access->check(OrderApprovalDecisionGate::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $filters = OrderApprovalFilters::fromRequest($request);
        $page = $this->reader->list($filters->toListFilter(self::PER_PAGE), $this->portfolio->scopeAdminId());

        return new Response($this->twig->render('@BackOfficeDefaultTwig/order-approval/list.html.twig', [
            'rows' => $this->presenter->rows($page->items, $request->getLocale()),
            'total' => $page->total,
            'current_page' => $page->page,
            'last_page' => $page->pageCount(),
            'filters' => $filters,
            'filter_params' => $filters->toQueryParams(),
            'status_choices' => $this->presenter->statusChoices(),
            'company_choices' => $this->repository->companyChoices(),
            'requester_choices' => $this->repository->requesterChoices($filters->companyId),
            'pending_count' => $this->reader->pendingCount(null, $this->portfolio->scopeAdminId()),
            'badges' => OrderApprovalListPresenter::badges(),
        ]));
    }

    #[Route('/{approval_id}', name: 'view', methods: ['GET'], requirements: ['approval_id' => '\d+'])]
    public function view(int $approval_id, Request $request): Response
    {
        if ($denied = $this->access->check(OrderApprovalDecisionGate::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $this->assertReaches($approval_id);

        try {
            $approval = $this->reader->view($approval_id);
        } catch (OrderApprovalNotFoundException) {
            return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
        }

        $locale = $request->getLocale();
        $countryIds = [];
        foreach ([$approval->deliveryAddress, $approval->invoiceAddress] as $address) {
            if (null !== $address && isset($address['country_id'])) {
                $countryIds[] = (int) $address['country_id'];
            }
        }

        $closable = $approval->isDecidable()
            || (OrderApprovalStatus::Accepted === $approval->status && null === $approval->orderId);

        return new Response($this->twig->render('@BackOfficeDefaultTwig/order-approval/view.html.twig', [
            'approval' => $approval,
            'status_label' => $this->presenter->statusLabel($approval->status),
            'badges' => OrderApprovalListPresenter::badges(),
            'total' => OrderApprovalListPresenter::money($approval->totalAmount, $approval->currencyCode, $locale),
            'countries' => $this->repository->countryTitles($countryIds, $locale),
            'module_titles' => $this->repository->moduleTitles([$approval->deliveryModuleCode, $approval->paymentModuleCode], $locale),
            'can_act' => $this->access->can(OrderApprovalDecisionGate::RESOURCE, AccessManager::UPDATE),
            'can_decide' => $approval->isDecidable(),
            'can_extend' => $this->repository->isStoredPending($approval->id),
            'can_close' => $closable,
            'max_extension_days' => self::MAX_EXTENSION_DAYS,
        ]));
    }

    #[Route('/{approval_id}/accept', name: 'accept', methods: ['GET', 'POST'], requirements: ['approval_id' => '\d+'])]
    public function accept(int $approval_id, Request $request): Response
    {
        $this->assertReaches($approval_id);

        if ($request->isMethod('GET')) {
            return $this->backToTheSheet($approval_id);
        }

        return $this->gate->run($request, self::ACCEPT_LABEL, $this->sheetUrl($approval_id), 'Approval request accepted.', function (Admin $admin) use ($approval_id, $request): void {
            $this->administration->accept($approval_id, $admin, (string) $request->request->get('comment', ''), $request);
        });
    }

    #[Route('/{approval_id}/reject', name: 'reject', methods: ['GET', 'POST'], requirements: ['approval_id' => '\d+'])]
    public function reject(int $approval_id, Request $request): Response
    {
        $this->assertReaches($approval_id);

        if ($request->isMethod('GET')) {
            return $this->backToTheSheet($approval_id);
        }

        return $this->gate->run($request, self::REJECT_LABEL, $this->sheetUrl($approval_id), 'Approval request rejected.', function (Admin $admin) use ($approval_id, $request): void {
            $this->administration->reject($approval_id, $admin, (string) $request->request->get('reason', ''), $request);
        });
    }

    #[Route('/{approval_id}/extend', name: 'extend', methods: ['GET', 'POST'], requirements: ['approval_id' => '\d+'])]
    public function extend(int $approval_id, Request $request): Response
    {
        $this->assertReaches($approval_id);

        if ($request->isMethod('GET')) {
            return $this->backToTheSheet($approval_id);
        }

        return $this->gate->run($request, self::EXTEND_LABEL, $this->sheetUrl($approval_id), 'Approval request extended.', function (Admin $admin) use ($approval_id, $request): void {
            $days = min(self::MAX_EXTENSION_DAYS, max(1, (int) $request->request->get('days', 0)));
            $current = $this->reader->view($approval_id)->expiresAt;
            $from = max($current, $this->clock->now());

            $this->administration->extend($approval_id, $from->modify(\sprintf('+%d days', $days)), $admin, $request);
        });
    }

    #[Route('/{approval_id}/close', name: 'close', methods: ['GET', 'POST'], requirements: ['approval_id' => '\d+'])]
    public function close(int $approval_id, Request $request): Response
    {
        $this->assertReaches($approval_id);

        if ($request->isMethod('GET')) {
            return $this->backToTheSheet($approval_id);
        }

        return $this->gate->run($request, self::CLOSE_LABEL, $this->sheetUrl($approval_id), 'Approval request closed.', function (Admin $admin) use ($approval_id, $request): void {
            $this->administration->close($approval_id, $admin, (string) $request->request->get('reason', ''), $request);
        });
    }

    /**
     * A request of a customer out of the portfolio of a sales representative does not exist for them.
     */
    private function assertReaches(int $approvalId): void
    {
        if (!$this->portfolio->isRestricted()) {
            return;
        }

        $approval = $this->reader->find($approvalId);

        if (null !== $approval) {
            $this->portfolio->assertReaches((int) $approval->getCustomerId());
        }
    }

    private function sheetUrl(int $approvalId): string
    {
        return $this->urls->generate(self::VIEW_ROUTE, ['approval_id' => $approvalId]);
    }

    private function backToTheSheet(int $approvalId): RedirectResponse
    {
        return new RedirectResponse($this->sheetUrl($approvalId));
    }
}
