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

use BackOfficeDefaultTwigBundle\Repository\ModuleRepository;
use BackOfficeDefaultTwigBundle\Repository\TradeTermsRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Credit\CreditMoney;
use BackOfficeDefaultTwigBundle\Service\Credit\CreditRefusedException;
use BackOfficeDefaultTwigBundle\Service\Credit\CreditWriteGate;
use BackOfficeDefaultTwigBundle\Service\Credit\TradeTermsAssignmentsContext;
use BackOfficeDefaultTwigBundle\Service\Credit\TradeTermsInput;
use BackOfficeDefaultTwigBundle\Service\Credit\TradeTermsListPresenter;
use BackOfficeDefaultTwigBundle\Service\Credit\TradeTermsWriter;
use BackOfficeDefaultTwigBundle\Service\I18n\EditLocaleResolver;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\ListSort;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\TradeTerms;
use Thelia\Module\BaseModule;
use Twig\Environment;

/**
 * The sets of trade terms of the shop: the list, and the sheet of one set with its settings (delay,
 * discount, free delivery, credit limit, priority, the payment and delivery modules it allows or
 * denies) and its assignments, which have their own controller. The rights are those of the customer
 * credit: the credit limit of a set is what a customer may owe, so who edits it is who sees the accounts.
 */
#[Route('/admin/configuration/trade-terms', name: 'admin.trade_terms.')]
final class TradeTermsController
{
    public const CREATION_LABEL = 'Trade terms creation';
    public const UPDATE_LABEL = 'Trade terms update';
    public const DELETION_LABEL = 'Trade terms deletion';
    public const TABS = ['settings', 'assignments'];

    private const LIST_ROUTE = 'admin.trade_terms.list';
    private const VIEW_ROUTE = 'admin.trade_terms.view';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly CreditWriteGate $gate,
        private readonly TradeTermsRepository $sets,
        private readonly TradeTermsWriter $writer,
        private readonly TradeTermsInput $input,
        private readonly TradeTermsListPresenter $presenter,
        private readonly ModuleRepository $modules,
        private readonly TradeTermsAssignmentsContext $assignments,
        private readonly EditLocaleResolver $editLocale,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        if ($denied = $this->access->check(CreditWriteGate::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $sort = ListSort::fromRequest($request, TradeTermsRepository::SORTABLE_FIELDS, 'priority');
        $filters = [
            'q' => trim((string) $request->query->get('q', '')),
            'active' => match ((string) $request->query->get('active')) {
                '1' => true,
                '0' => false,
                default => null,
            },
        ];
        $result = $this->sets->search('' === $filters['q'] ? null : $filters['q'], $filters['active'], $sort->field, $sort->direction, (int) $request->query->get('page', 1), $request->getLocale());

        return new Response($this->twig->render('@BackOfficeDefaultTwig/credit/trade-terms/list.html.twig', [
            'rows' => $this->presenter->rows($result['rows'], $request->getLocale()),
            'total' => $result['total'],
            'current_page' => $result['page'],
            'last_page' => $result['lastPage'],
            'filters' => $filters,
            'sort_field' => $sort->field,
            'sort_direction' => $sort->direction,
        ]));
    }

    #[Route('/create', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        return $this->gate->run($request, AccessManager::CREATE, self::CREATION_LABEL, $this->urls->generate(self::LIST_ROUTE), null, 'Trade terms created.', function () use ($request): array {
            $data = $this->input->readCreation($request);
            $terms = $this->writer->save(null, $data, $this->editLocale->resolveFromRequest($request)->getLocale() ?? $request->getLocale());

            return [
                \sprintf('Trade terms %s created', (string) $terms->getCode()),
                $this->urls->generate(self::VIEW_ROUTE, ['trade_terms_id' => $terms->getId()]),
            ];
        }, keepInput: true);
    }

    #[Route('/{trade_terms_id}', name: 'view', methods: ['GET'], requirements: ['trade_terms_id' => '\d+'])]
    public function view(int $trade_terms_id, Request $request): Response
    {
        if ($denied = $this->access->check(CreditWriteGate::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $terms = $this->sets->find($trade_terms_id);
        if (null === $terms) {
            return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
        }

        $tab = (string) $request->query->get('tab', 'settings');
        $tab = \in_array($tab, self::TABS, true) ? $tab : 'settings';
        $editLang = $this->editLocale->resolveFromRequest($request);
        $locale = $editLang->getLocale() ?? 'en_US';
        $terms->setLocale($locale);

        $context = [
            'terms' => $terms,
            'tab' => $tab,
            'assignment_count' => $this->sets->countAssignments($trade_terms_id),
            'can_update' => $this->access->can(CreditWriteGate::RESOURCE, AccessManager::UPDATE),
            'can_delete' => $this->access->can(CreditWriteGate::RESOURCE, AccessManager::DELETE),
            'edit_language_id' => (int) $editLang->getId(),
            'confirm_delete' => '1' === $request->query->get('confirm_delete'),
        ];

        if ('settings' === $tab) {
            $context += [
                'payment_modules' => $this->modules->findActiveByType(BaseModule::PAYMENT_MODULE_TYPE, $request->getLocale()),
                'delivery_modules' => $this->modules->findActiveByType(BaseModule::DELIVERY_MODULE_TYPE, $request->getLocale()),
                'module_access' => $this->sets->moduleAccess($trade_terms_id),
                'amounts' => [
                    'credit_limit' => CreditMoney::plain($terms->getCreditLimit()),
                    'free_shipping_from' => CreditMoney::plain($terms->getFreeShippingFrom()),
                    'early_payment_discount' => CreditMoney::plain($terms->getEarlyPaymentDiscount()),
                ],
            ];
        } else {
            $context += $this->assignments->build($terms, $request);
        }

        return new Response($this->twig->render('@BackOfficeDefaultTwig/credit/trade-terms/view.html.twig', $context));
    }

    #[Route('/{trade_terms_id}/save', name: 'save', methods: ['POST'], requirements: ['trade_terms_id' => '\d+'])]
    public function save(int $trade_terms_id, Request $request): Response
    {
        $redirect = $this->urls->generate(self::VIEW_ROUTE, ['trade_terms_id' => $trade_terms_id, 'tab' => 'settings']);

        return $this->gate->run($request, AccessManager::UPDATE, self::UPDATE_LABEL, $redirect, $trade_terms_id, 'Trade terms saved.', function () use ($trade_terms_id, $request): string {
            $terms = $this->require($trade_terms_id);
            $this->writer->save($terms, $this->input->read($request), $this->editLocale->resolveFromRequest($request)->getLocale() ?? $request->getLocale());

            return \sprintf('Trade terms %s updated', (string) $terms->getCode());
        }, keepInput: true);
    }

    #[Route('/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request): Response
    {
        $id = (int) $request->request->get('trade_terms_id', 0);

        return $this->gate->run($request, AccessManager::DELETE, self::DELETION_LABEL, $this->urls->generate(self::LIST_ROUTE), $id > 0 ? $id : null, 'Trade terms deleted.', function () use ($id, $request): string {
            $terms = $this->require($id);
            $assigned = $this->sets->countAssignments($id);
            // A set that applies to somebody changes what they see at checkout: it is deleted only once confirmed.
            if ($assigned > 0 && '1' !== $request->request->get('confirm_assigned')) {
                throw new CreditRefusedException($this->translator->trans('These trade terms are assigned to %count% group(s), customer(s) or company(ies): confirm the deletion on their sheet.', ['%count%' => $assigned]), $this->urls->generate(self::VIEW_ROUTE, ['trade_terms_id' => $id, 'tab' => 'assignments', 'confirm_delete' => 1]));
            }
            $code = (string) $terms->getCode();
            $this->writer->delete($terms);

            return \sprintf('Trade terms %s deleted with %d assignment(s)', $code, $assigned);
        });
    }

    private function require(int $id): TradeTerms
    {
        return $this->sets->find($id)
            ?? throw new CreditRefusedException($this->translator->trans('These trade terms do not exist.'));
    }
}
