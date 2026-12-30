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

namespace BackOfficeDefaultTwigBundle\Service\Credit;

use BackOfficeDefaultTwigBundle\Repository\CompanyRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\CatalogRestriction\BoundedSearch;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Credit\DTO\AgeingBracket;
use Thelia\Domain\Credit\DTO\DuePaymentsFilter;
use Thelia\Domain\Credit\Service\DuePaymentsReader;
use Thelia\Domain\DataTransfer\Export\Type\DuePaymentsExport;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Model\CompanyQuery;
use Thelia\Model\Currency;
use Thelia\Model\CustomerQuery;
use Thelia\Model\ExportQuery;

/**
 * What the due payments screen shows: the orders still to be settled, the oldest due date first,
 * filtered by customer, company and bracket of lateness, a page at a time. The selection, the count
 * and the sum are made by the database (the core reader); the screen only formats them.
 */
final readonly class DuePaymentsContext
{
    public function __construct(
        private DuePaymentsReader $due,
        private CompanyRepository $companies,
        private BoundedSearch $search,
        private CreditMoney $money,
        private AdminAccessChecker $access,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private PortfolioAccess $portfolio,
        private AdminSaleUnitScope $saleUnitScope,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Request $request): array
    {
        $locale = $request->getLocale();
        $customerId = (int) $request->query->get('customer_id', 0);
        $companyId = (int) $request->query->get('company_id', 0);
        $bracket = AgeingBracket::tryFrom((string) $request->query->get('bracket', ''));
        // A customer or a company is named only to an administrator who may view them: a filter on one is not offered otherwise.
        $canPickCustomers = $this->access->canView(AdminResources::CUSTOMER);
        $canPickCompanies = $this->access->canView(AdminResources::COMPANY);
        $customer = $canPickCustomers && $customerId > 0 && $this->portfolio->reaches($customerId) ? CustomerQuery::create()->findPk($customerId) : null;
        $company = $canPickCompanies && $companyId > 0 ? CompanyQuery::create()->findPk($companyId) : null;
        $customerTerm = $canPickCustomers ? trim((string) $request->query->get('customer_search', '')) : '';
        $companyTerm = $canPickCompanies ? trim((string) $request->query->get('company_search', '')) : '';

        $filter = new DuePaymentsFilter(
            null === $customer ? null : (int) $customer->getId(),
            null === $company ? null : (int) $company->getId(),
            $bracket,
            portfolioOfAdminId: $this->portfolio->scopeAdminId(),
            saleUnitIds: $this->saleUnitScope->allowedSaleUnitIds(),
        );
        $page = $this->due->page($filter, (int) $request->query->get('page', 1));
        $params = array_filter([
            'customer_id' => $filter->customerId,
            'company_id' => $filter->companyId,
            'bracket' => $bracket?->value,
        ], static fn (mixed $value): bool => null !== $value);
        // The export takes the very filters the screen applies: what the administrator may not pick is not carried.
        $exportFilters = array_filter([
            DuePaymentsExport::FILTER_CUSTOMER => $filter->customerId,
            DuePaymentsExport::FILTER_COMPANY => $filter->companyId,
            DuePaymentsExport::FILTER_BRACKET => $bracket?->value,
        ], static fn (mixed $value): bool => null !== $value);

        $export = ExportQuery::create()->filterByHandleClass(DuePaymentsExport::class)->findOne();

        return [
            'rows' => array_map(fn ($row): array => [
                'id' => $row->orderId,
                'ref' => $row->orderRef,
                'url' => $this->urls->generate('admin.order.update.view', ['order_id' => $row->orderId]),
                'customer' => $row->customerName,
                'accountUrl' => $this->urls->generate('admin.customer.account.view', ['customer_id' => $row->customerId]),
                'company' => $row->companyName,
                'orderedAt' => $row->orderedAt,
                'dueDate' => $row->dueDate,
                'total' => $this->money->format($row->total, $locale, $row->currencyCode),
                'settled' => $this->money->format($row->settled, $locale, $row->currencyCode),
                'balance' => $this->money->format($row->balance, $locale, $row->currencyCode),
                'daysOverdue' => $row->daysOverdue,
            ], $page->rows),
            'total' => $page->total,
            'remaining_total' => $this->money->format($page->remainingTotal, $locale),
            'shop_currency' => (string) Currency::getDefaultCurrency()->getCode(),
            'current_page' => $page->page,
            'last_page' => $page->lastPage,
            'route_params' => $params,
            'bracket' => $bracket->value ?? '',
            'brackets' => [
                AgeingBracket::NotDue->value => $this->translator->trans('Not due'),
                AgeingBracket::From1To30Days->value => $this->translator->trans('1 to 30 days late'),
                AgeingBracket::From31To60Days->value => $this->translator->trans('31 to 60 days late'),
                AgeingBracket::From61To90Days->value => $this->translator->trans('61 to 90 days late'),
                AgeingBracket::Over90Days->value => $this->translator->trans('Over 90 days late'),
            ],
            'customer' => null === $customer ? null : trim($customer->getFirstname().' '.$customer->getLastname()),
            'company' => null === $company ? null : (string) $company->getName(),
            'can_pick_customers' => $canPickCustomers,
            'can_pick_companies' => $canPickCompanies,
            'search_minimum' => BoundedSearch::MINIMUM_LENGTH,
            'search_limit' => BoundedSearch::LIMIT,
            'customer_search' => $customerTerm,
            'customer_search_too_short' => '' !== $customerTerm && !BoundedSearch::accepts($customerTerm),
            'customer_results' => $this->search->customers($customerTerm),
            'company_search' => $companyTerm,
            'company_search_too_short' => '' !== $companyTerm && !BoundedSearch::accepts($companyTerm),
            'company_results' => BoundedSearch::accepts($companyTerm) ? $this->companies->searchByName($companyTerm) : [],
            'export_url' => null !== $export && $this->access->canView(AdminResources::EXPORT) ? $this->urls->generate('export.view', ['id' => $export->getId()] + ([] === $exportFilters ? [] : ['filters' => $exportFilters])) : null,
        ];
    }
}
