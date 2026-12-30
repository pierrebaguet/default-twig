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

namespace BackOfficeDefaultTwigBundle\Controller\Customer;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\Customer\AnonymizedCustomer;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Sales\Impersonation\Exception\ImpersonationRefusedException;
use Thelia\Domain\Sales\Impersonation\ImpersonationService;
use Thelia\Model\CustomerQuery;
use Thelia\Tools\TokenProvider;

/**
 * "View the shop as this customer": asks the core for the signed entry link and sends the
 * administrator to it. The button is a shortcut only: the right and the portfolio are checked
 * again by the core when the link is issued and when it is opened.
 */
#[Route('/admin', name: 'admin.')]
final readonly class CustomerImpersonationController
{
    private const string EDIT_ROUTE = 'admin.customer.update.view';

    public function __construct(
        private AdminAccessChecker $access,
        private TokenProvider $tokens,
        private PortfolioAccess $portfolio,
        private ImpersonationService $impersonation,
        private AdminLogger $adminLogger,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route('/customer/impersonate', name: 'customer.impersonate', methods: ['POST'])]
    public function impersonate(Request $request): Response
    {
        if ($denied = $this->access->check(AdminResources::CUSTOMER_IMPERSONATION, [], AccessManager::VIEW)) {
            return $denied;
        }

        $this->tokens->checkToken((string) $request->request->get('_token', ''));
        $customerId = (int) $request->request->get('customer_id', 0);
        $this->portfolio->assertReaches($customerId);

        try {
            $customer = CustomerQuery::create()->findPk($customerId);
            if (null !== $customer && AnonymizedCustomer::is($customer)) {
                throw new ImpersonationRefusedException('An anonymized customer has no account to act for.');
            }

            $entryUrl = $this->impersonation->entryUrl($customerId);
        } catch (ImpersonationRefusedException) {
            // The same message whatever the cause: it names no customer.
            $session = $request->getSession();
            if ($session instanceof Session) {
                $session->getFlashBag()->add('error', $this->translator->trans('You may not view the shop as this customer.'));
            }

            return new RedirectResponse($this->urls->generate(self::EDIT_ROUTE, ['customer_id' => $customerId]));
        }

        $this->adminLogger->log(
            AdminResources::CUSTOMER_IMPERSONATION,
            AccessManager::VIEW,
            \sprintf('Viewing the shop as customer ID %d', $customerId),
            $customerId,
        );

        $response = new RedirectResponse($entryUrl);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
