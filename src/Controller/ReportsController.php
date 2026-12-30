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

namespace BackOfficeDefaultTwigBundle\Controller;

use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Purchasing\MarginScreens;
use BackOfficeDefaultTwigBundle\Service\Purchasing\OverstockScreens;
use BackOfficeDefaultTwigBundle\Service\Report\ConversionReportProvider;
use BackOfficeDefaultTwigBundle\Service\Report\CustomerReportProvider;
use BackOfficeDefaultTwigBundle\Service\Report\CustomerReportsContext;
use BackOfficeDefaultTwigBundle\Service\Report\SalesReportProvider;
use BackOfficeDefaultTwigBundle\Service\Report\SalesReportsContext;
use BackOfficeDefaultTwigBundle\Service\Report\StockReportProvider;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Twig\Environment;

final class ReportsController
{
    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly ConversionReportProvider $conversionReports,
        private readonly CustomerReportProvider $customerReports,
        private readonly SalesReportProvider $salesReports,
        private readonly StockReportProvider $stockReports,
        private readonly Environment $twig,
        private readonly PortfolioAccess $portfolio,
    ) {
    }

    #[Route('/admin/reports/conversion', name: ConversionReportProvider::ROUTE, methods: ['GET'])]
    public function conversion(Request $request): Response
    {
        if ($denied = $this->access->check(AdminResources::ORDER, [], AccessManager::VIEW)) {
            return $denied;
        }

        // The funnel counts the carts of the whole shop, which no portfolio bounds: it does not exist for a sales representative.
        if ($this->portfolio->isRestricted()) {
            throw new NotFoundHttpException();
        }

        $range = DateRange::fromPreset((string) $request->query->get('period', DateRange::PRESET_THIRTY_DAYS));
        $report = $this->conversionReports->compute($range, $request->getLocale());

        return new Response($this->twig->render('@BackOfficeDefaultTwig/reports/conversion.html.twig', [
            'report' => $report,
            'current_tab' => ConversionReportProvider::TAB_FUNNEL,
        ]));
    }

    #[Route('/admin/reports/sales/category', name: SalesReportProvider::ROUTE_CATEGORY, methods: ['GET'])]
    public function salesByCategory(Request $request): Response
    {
        return $this->sales(SalesReportProvider::TAB_CATEGORY, $request);
    }

    #[Route('/admin/reports/sales/product', name: SalesReportProvider::ROUTE_PRODUCT, methods: ['GET'])]
    public function salesByProduct(Request $request): Response
    {
        return $this->sales(SalesReportProvider::TAB_PRODUCT, $request);
    }

    #[Route('/admin/reports/sales/customer', name: SalesReportProvider::ROUTE_CUSTOMER, methods: ['GET'])]
    public function salesByCustomer(Request $request): Response
    {
        return $this->sales(SalesReportProvider::TAB_CUSTOMER, $request);
    }

    private function sales(string $tab, Request $request): Response
    {
        // The customers are personal data: their tab follows the customer permission alone, the
        // other tabs the order permission.
        if ($denied = $this->access->check(SalesReportProvider::resourceOf($tab), [], AccessManager::VIEW)) {
            return $denied;
        }

        if (!SalesReportsContext::coreHasSalesReports()) {
            return new Response($this->twig->render('@BackOfficeDefaultTwig/reports/sales.html.twig', ['report' => null, 'current_tab' => $tab]));
        }

        $report = $this->salesReports->compute(
            $tab,
            DateRange::fromRequest($request),
            'paid' !== $request->query->get('scope'),
            SalesReportProvider::customerSort($request->query->getString('sort') ?: null),
            $request->query->getString('dir') ?: null,
            max(1, $request->query->getInt('page', 1)),
            $request->getLocale(),
            $request->query->getBoolean('refresh'),
        );

        return new Response($this->twig->render('@BackOfficeDefaultTwig/reports/sales.html.twig', [
            'report' => $report,
            'current_tab' => $tab,
        ]));
    }

    #[Route('/admin/reports/customers/cohorts', name: CustomerReportProvider::ROUTE_COHORTS, methods: ['GET'])]
    public function customerCohorts(Request $request): Response
    {
        return $this->customers(CustomerReportProvider::TAB_COHORTS, $request);
    }

    #[Route('/admin/reports/customers/lifetime', name: CustomerReportProvider::ROUTE_LIFETIME, methods: ['GET'])]
    public function customerLifetime(Request $request): Response
    {
        return $this->customers(CustomerReportProvider::TAB_LIFETIME, $request);
    }

    #[Route('/admin/reports/customers/segments', name: CustomerReportProvider::ROUTE_SEGMENTS, methods: ['GET'])]
    public function customerSegments(Request $request): Response
    {
        return $this->customers(CustomerReportProvider::TAB_SEGMENTS, $request);
    }

    private function customers(string $tab, Request $request): Response
    {
        // The customers are personal data: the three tabs follow the customer permission.
        if ($denied = $this->access->check(AdminResources::CUSTOMER, [], AccessManager::VIEW)) {
            return $denied;
        }

        if (!CustomerReportsContext::coreHasCustomerReports()) {
            return new Response($this->twig->render('@BackOfficeDefaultTwig/reports/customers.html.twig', ['report' => null, 'current_tab' => $tab]));
        }

        $report = $this->customerReports->compute(
            $tab,
            CustomerReportProvider::depth($request->query->getInt('depth', CustomerReportProvider::DEFAULT_DEPTH)),
            CustomerReportProvider::unit($request->query->getString('unit') ?: null),
            'paid' !== $request->query->get('scope'),
            DateRange::fromRequest($request),
            $request->getLocale(),
            $request->query->getBoolean('refresh'),
        );

        return new Response($this->twig->render('@BackOfficeDefaultTwig/reports/customers.html.twig', [
            'report' => $report,
            'current_tab' => $tab,
        ]));
    }

    #[Route('/admin/reports/stock/valuation', name: StockReportProvider::ROUTE_VALUATION, methods: ['GET'])]
    public function stockValuation(Request $request): Response
    {
        return $this->stock(StockReportProvider::TAB_VALUATION, $request);
    }

    #[Route('/admin/reports/stock/rotation', name: StockReportProvider::ROUTE_ROTATION, methods: ['GET'])]
    public function stockRotation(Request $request): Response
    {
        return $this->stock(StockReportProvider::TAB_ROTATION, $request);
    }

    #[Route('/admin/reports/stock/dormant', name: StockReportProvider::ROUTE_DORMANT, methods: ['GET'])]
    public function stockDormant(Request $request): Response
    {
        return $this->stock(StockReportProvider::TAB_DORMANT, $request);
    }

    private function stock(string $tab, Request $request): Response
    {
        if ($denied = $this->access->check(AdminResources::PRODUCT, [], AccessManager::VIEW)) {
            return $denied;
        }

        $days = filter_var($request->query->getString('days'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => StockReportProvider::DORMANT_DAYS_MAX]]);
        // A number of days typed out of range is replaced by the default, and the screen says so.
        $daysRefused = false === $days && $request->query->has('days');
        $days = false === $days ? StockReportProvider::DORMANT_DAYS_DEFAULT : $days;

        $report = $this->stockReports->compute(
            $tab,
            DateRange::fromRequest($request),
            $request->query->getInt('page', 1),
            $request->getLocale(),
            $request->query->getString('dir') ?: null,
            $request->query->getString('method') ?: null,
            $days,
            $this->access->canView(MarginScreens::RESOURCE),
            OverstockScreens::coreComputesOverstock() && $this->access->canView(OverstockScreens::RESOURCE),
            '1' === $request->query->getString('without_cost'),
        );

        return new Response($this->twig->render('@BackOfficeDefaultTwig/reports/stock.html.twig', [
            'report' => $report,
            'current_tab' => $tab,
            'days' => $days,
            'days_refused' => $daysRefused && StockReportProvider::TAB_DORMANT === $tab,
        ]));
    }
}
