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

namespace BackOfficeDefaultTwigBundle\Service\Navigation;

use BackOfficeDefaultTwigBundle\Service\Report\CustomerReportsContext;
use BackOfficeDefaultTwigBundle\Service\Report\SalesReportsContext;
use BackOfficeDefaultTwigBundle\Service\Reporting\ScheduledReportsContext;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use BackOfficeDefaultTwigBundle\Service\SaleUnit\RestrictedAdminGuard;
use BackOfficeDefaultTwigBundle\Service\SearchLog\SearchLogContext;
use BackOfficeDefaultTwigBundle\Service\Subscription\SubscriptionSupport;
use BackOfficeDefaultTwigBundle\Twig\SidebarCountersExtension;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Core\Template\BackOffice\BackOfficeNavigation;
use Thelia\Model\CompanyQuery;
use Thelia\Model\ConfigQuery;

final class ThemeNavigationFacts implements NavigationFacts, ResetInterface
{
    private ?bool $hasCompanies = null;

    public function __construct(
        private readonly SidebarCountersExtension $counters,
        private readonly SubscriptionSupport $subscriptions,
        private readonly BackOfficeNavigation $navigation,
        private readonly PortfolioAccess $portfolio,
        private readonly RestrictedAdminGuard $restrictedAdmin,
    ) {
    }

    public function reset(): void
    {
        $this->hasCompanies = null;
    }

    public function salesReportsAvailable(): bool
    {
        return SalesReportsContext::coreHasSalesReports();
    }

    public function customerReportsAvailable(): bool
    {
        return CustomerReportsContext::coreHasCustomerReports();
    }

    public function searchLogAvailable(): bool
    {
        return SearchLogContext::coreHasSearchLog();
    }

    public function subscriptionsAvailable(): bool
    {
        return $this->subscriptions->isAvailable();
    }

    public function scheduledReportsAvailable(): bool
    {
        return ScheduledReportsContext::coreHasScheduledReports() && !$this->portfolio->isRestricted() && !$this->restrictedAdmin->isRestricted();
    }

    public function conversionReportAvailable(): bool
    {
        return !$this->portfolio->isRestricted();
    }

    public function returnsEnabled(): bool
    {
        return '1' === (string) ConfigQuery::read('order_return_enabled', '0');
    }

    public function hasCompanies(): bool
    {
        return $this->hasCompanies ??= CompanyQuery::create()->exists();
    }

    public function pendingApprovals(): int
    {
        return $this->counters->pendingApprovals();
    }

    public function sectionVisible(string $section): bool
    {
        return $this->navigation->isSectionVisible($section);
    }

    public function orderCounts(string $locale): array
    {
        return $this->counters->orderCounts($locale);
    }
}
