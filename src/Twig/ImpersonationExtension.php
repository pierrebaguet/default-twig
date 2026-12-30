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

namespace BackOfficeDefaultTwigBundle\Twig;

use BackOfficeDefaultTwigBundle\Service\Customer\AnonymizedCustomer;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Sales\Impersonation\ImpersonationService;
use Thelia\Model\Admin;
use Thelia\Model\Customer;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `can_impersonate_customer(customer)`: whether the "view the shop as this customer" button is
 * shown. The right, the portfolio and a customer who can sign in, so never an anonymized one; never while the session already
 * acts on behalf of someone.
 */
final class ImpersonationExtension extends AbstractExtension
{
    public function __construct(
        private readonly SecurityContext $securityContext,
        private readonly ImpersonationService $impersonation,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('can_impersonate_customer', $this->canImpersonate(...)),
        ];
    }

    public function canImpersonate(Customer $customer): bool
    {
        $admin = $this->securityContext->getAdminUser();

        return $admin instanceof Admin
            && !$customer->isGuest()
            && !AnonymizedCustomer::is($customer)
            && null === $this->impersonation->current()
            && $this->impersonation->mayImpersonate($admin, (int) $customer->getId());
    }
}
