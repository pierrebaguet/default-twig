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

namespace BackOfficeDefaultTwigBundle\Controller\Credit;

use BackOfficeDefaultTwigBundle\Repository\CompanyRepository;
use BackOfficeDefaultTwigBundle\Repository\TradeTermsRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Credit\CreditRefusedException;
use BackOfficeDefaultTwigBundle\Service\Credit\CreditWriteGate;
use BackOfficeDefaultTwigBundle\Service\Credit\TradeTermsWriter;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\TradeTerms;

/**
 * Assigns a set of trade terms to customer groups (the whole set at once), to customers or to
 * companies (one at a time, found by a bounded search on the sheet), and removes an assignment. The
 * sheet posts a token with every write. Naming a customer or a company asks for the right to view them.
 */
#[Route('/admin/configuration/trade-terms/{trade_terms_id}/assignments', name: 'admin.trade_terms.assignment_', requirements: ['trade_terms_id' => '\d+'], methods: ['POST'])]
final class TradeTermsAssignmentController
{
    public const GROUPS_LABEL = 'Trade terms assignment to groups';
    public const CUSTOMER_LABEL = 'Trade terms assignment to a customer';
    public const COMPANY_LABEL = 'Trade terms assignment to a company';
    public const REMOVAL_LABEL = 'Trade terms assignment removal';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly TradeTermsRepository $sets,
        private readonly TradeTermsWriter $writer,
        private readonly CreditWriteGate $gate,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
        private readonly PortfolioAccess $portfolio,
        private readonly CompanyRepository $companies,
    ) {
    }

    #[Route('/groups', name: 'groups')]
    public function groups(int $trade_terms_id, Request $request): Response
    {
        $ids = array_values(array_unique(array_map('intval', (array) $request->request->all('group_ids'))));

        return $this->write($trade_terms_id, $request, self::GROUPS_LABEL, 'Assignments saved.', function (TradeTerms $terms) use ($ids): string {
            $this->writer->syncGroups($terms, $ids);

            return \sprintf('Customer groups of the trade terms %s set', $terms->getCode());
        });
    }

    #[Route('/customers/add', name: 'customer_add')]
    public function addCustomer(int $trade_terms_id, Request $request): Response
    {
        if ($denied = $this->access->check(AdminResources::CUSTOMER, [], AccessManager::VIEW)) {
            return $denied;
        }
        $customerId = (int) $request->request->get('customer_id', 0);

        return $this->write($trade_terms_id, $request, self::CUSTOMER_LABEL, 'Customer added.', function (TradeTerms $terms) use ($customerId): string {
            // A customer out of the portfolio does not exist for a sales representative.
            if (!$this->portfolio->reaches($customerId)) {
                throw new CreditRefusedException($this->translator->trans('The customer does not exist.'));
            }
            $this->writer->assignCustomer($terms, $customerId);

            return \sprintf('Trade terms %s assigned to the customer %d', $terms->getCode(), $customerId);
        });
    }

    #[Route('/companies/add', name: 'company_add')]
    public function addCompany(int $trade_terms_id, Request $request): Response
    {
        if ($denied = $this->access->check(AdminResources::COMPANY, [], AccessManager::VIEW)) {
            return $denied;
        }
        $companyId = (int) $request->request->get('company_id', 0);

        return $this->write($trade_terms_id, $request, self::COMPANY_LABEL, 'Company added.', function (TradeTerms $terms) use ($companyId): string {
            if (!$this->reachesCompany($companyId)) {
                throw new CreditRefusedException($this->translator->trans('The company does not exist.'));
            }
            $this->writer->assignCompany($terms, $companyId);

            return \sprintf('Trade terms %s assigned to the company %d', $terms->getCode(), $companyId);
        });
    }

    #[Route('/{assignment_id}/delete', name: 'delete', requirements: ['assignment_id' => '\d+'])]
    public function delete(int $trade_terms_id, int $assignment_id, Request $request): Response
    {
        return $this->write($trade_terms_id, $request, self::REMOVAL_LABEL, 'Assignment removed.', function (TradeTerms $terms) use ($assignment_id): string {
            $assignment = $this->sets->findAssignment((int) $terms->getId(), $assignment_id);
            if (null === $assignment
                || (null !== $assignment->getCustomerId() && !$this->portfolio->reaches((int) $assignment->getCustomerId()))
                || (null !== $assignment->getCompanyId() && !$this->reachesCompany((int) $assignment->getCompanyId()))) {
                throw new CreditRefusedException($this->translator->trans('This assignment does not exist.'));
            }
            $this->writer->unassign($assignment);

            return \sprintf('Assignment %d of the trade terms %s removed', $assignment_id, $terms->getCode());
        });
    }

    /**
     * A sales representative acts on a company through the buyers of their portfolio: one with
     * none of them is out of their reach.
     */
    private function reachesCompany(int $companyId): bool
    {
        return !$this->portfolio->isRestricted() || $this->companies->countBuyers($companyId) > 0;
    }

    /**
     * @param callable(TradeTerms): string $write
     */
    private function write(int $termsId, Request $request, string $label, string $success, callable $write): Response
    {
        $back = $this->urls->generate('admin.trade_terms.view', ['trade_terms_id' => $termsId, 'tab' => 'assignments']);

        return $this->gate->run($request, AccessManager::UPDATE, $label, $back, $termsId, $success, function () use ($termsId, $write): string {
            $terms = $this->sets->find($termsId)
                ?? throw new CreditRefusedException($this->translator->trans('These trade terms do not exist.'));

            return $write($terms);
        });
    }
}
