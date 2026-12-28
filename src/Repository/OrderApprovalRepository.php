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

namespace BackOfficeDefaultTwigBundle\Repository;

use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Model\CountryQuery;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * The reads the approval screens need beyond the core reader: the companies and the buyers that
 * have a request, to fill the filters, and the names of the countries of the frozen addresses.
 */
final readonly class OrderApprovalRepository
{
    public const CHOICE_LIMIT = 200;

    public function __construct(
        private ?PortfolioAccess $portfolio = null,
    ) {
    }

    /**
     * @return list<array{id: int, name: string}> the companies that have at least one request, by name
     */
    public function companyChoices(): array
    {
        $query = OrderApprovalRequestQuery::create();
        $this->portfolio?->restrict($query, OrderApprovalRequestTableMap::COL_CUSTOMER_ID);

        $rows = $query
            ->joinCompany()
            ->withColumn('company.name', 'CompanyName')
            ->groupBy(OrderApprovalRequestTableMap::COL_COMPANY_ID)
            ->select(['CompanyId', 'CompanyName'])
            ->orderBy('CompanyName')
            ->limit(self::CHOICE_LIMIT)
            ->find();

        $choices = [];
        foreach ($rows as $row) {
            $choices[] = ['id' => (int) $row['CompanyId'], 'name' => (string) $row['CompanyName']];
        }

        return $choices;
    }

    /**
     * Whether the request is still pending in the database. The sheet reads a pending request past
     * its delay as expired, yet the core extends it until the expiry command has written it: only a
     * request already stored as expired is refused.
     */
    public function isStoredPending(int $requestId): bool
    {
        return OrderApprovalRequestQuery::create()
            ->filterById($requestId)
            ->filterByStatus(OrderApprovalStatus::Pending->value)
            ->exists();
    }

    /**
     * @return list<array{id: int, name: string}> the buyers that asked for at least one request, by name
     */
    public function requesterChoices(?int $companyId): array
    {
        $query = OrderApprovalRequestQuery::create()
            ->joinRequester()
            ->filterByCustomerId(null, Criteria::ISNOTNULL)
            ->withColumn('CONCAT(customer.firstname, \' \', customer.lastname)', 'RequesterName')
            ->groupBy(OrderApprovalRequestTableMap::COL_CUSTOMER_ID)
            ->select(['CustomerId', 'RequesterName'])
            ->orderBy('RequesterName')
            ->limit(self::CHOICE_LIMIT);
        $this->portfolio?->restrict($query, OrderApprovalRequestTableMap::COL_CUSTOMER_ID);

        if (null !== $companyId) {
            $query->filterByCompanyId($companyId);
        }

        $choices = [];
        foreach ($query->find() as $row) {
            $choices[] = ['id' => (int) $row['CustomerId'], 'name' => (string) $row['RequesterName']];
        }

        return $choices;
    }

    /**
     * @param list<string|null> $codes
     *
     * @return array<string, string> the title of each module by its code, in the language of the
     *                               screen; a module without a title there is left out
     */
    public function moduleTitles(array $codes, string $locale): array
    {
        $codes = array_values(array_filter($codes));
        if ([] === $codes) {
            return [];
        }

        $titles = [];
        foreach (ModuleQuery::create()->filterByCode($codes, Criteria::IN)->find() as $module) {
            $title = (string) $module->setLocale($locale)->getTitle();
            if ('' !== $title) {
                $titles[(string) $module->getCode()] = $title;
            }
        }

        return $titles;
    }

    /**
     * @param list<int> $countryIds
     *
     * @return array<int, string> the title of each country, in the language of the screen
     */
    public function countryTitles(array $countryIds, string $locale): array
    {
        if ([] === $countryIds) {
            return [];
        }

        $titles = [];
        $countries = CountryQuery::create()
            ->filterById($countryIds, Criteria::IN)
            ->joinWithI18n($locale)
            ->find();

        foreach ($countries as $country) {
            $titles[(int) $country->getId()] = (string) $country->setLocale($locale)->getTitle();
        }

        return $titles;
    }
}
