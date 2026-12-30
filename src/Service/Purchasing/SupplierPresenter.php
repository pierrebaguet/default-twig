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

namespace BackOfficeDefaultTwigBundle\Service\Purchasing;

use BackOfficeDefaultTwigBundle\Repository\SupplierRepository;
use BackOfficeDefaultTwigBundle\Service\Listing\LinkCell;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\RowAction;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Supplier\SupplierCalendar;
use Thelia\Model\CountryQuery;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Supplier;

/**
 * What the supplier screens show: the rows of the list, and the sheet of a supplier with its
 * contacts, its closures and the combinations it supplies.
 */
final readonly class SupplierPresenter
{
    public function __construct(
        private SupplierRepository $suppliers,
        private SupplierCalendar $calendar,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private PurchasingSupport $purchasing,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $suppliers the rows of SupplierRepository::search()
     *
     * @return list<array<string, mixed>>
     */
    public function rows(array $suppliers): array
    {
        $rows = [];

        foreach ($suppliers as $supplier) {
            $id = (int) $supplier['id'];
            $rows[] = [
                'id' => $id,
                'name' => (string) $supplier['name'],
                'name_html' => LinkCell::html($this->urls->generate('admin.supplier.view', ['id' => $id]), (string) $supplier['name']),
                'city' => '' === $supplier['city'] ? '-' : (string) $supplier['city'],
                'currency' => (string) $supplier['currency'],
                'lead_time_days' => null === $supplier['lead_time_days']
                    ? $this->translator->trans('Unknown lead time')
                    : $this->translator->trans('%days% day(s)', ['%days%' => (int) $supplier['lead_time_days']]),
                'combinations' => (int) $supplier['combinations'],
                'active' => $supplier['active'] ? 'active' : 'inactive',
                'active_label' => $supplier['active'] ? $this->translator->trans('Active') : $this->translator->trans('Inactive'),
                '_actions' => [
                    new RowAction(
                        kind: 'edit',
                        label: $this->translator->trans('Edit'),
                        href: $this->urls->generate('admin.supplier.view', ['id' => $id]),
                        grantedAttribute: AccessManager::VIEW,
                        grantedSubject: SupplierWriteGate::RESOURCE,
                    ),
                ],
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function sheet(Supplier $supplier, string $locale): array
    {
        $id = (int) $supplier->getId();
        $hasSendingTime = $this->purchasing->hasSaleLineLinks();

        return [
            'supplier' => $supplier,
            'has_sending_time' => $hasSendingTime,
            'sending_time' => $hasSendingTime ? $this->suppliers->sendingTime($id) : null,
            'contacts' => $this->suppliers->contacts($id),
            'closures' => $this->suppliers->closures($id),
            'next_closure' => $this->calendar->nextClosure($id, new \DateTimeImmutable()),
            'products' => $this->suppliers->products($id, $locale),
            'product_count' => $this->suppliers->countProducts($id),
            'product_limit' => SupplierRepository::PRODUCT_LIMIT,
            'currencies' => $this->currencies(),
            'countries' => $this->countries($locale),
            'sending_modes' => SupplierSendingMode::cases(),
            'default_currency_id' => (int) Currency::getDefaultCurrency()->getId(),
            'today' => (new \DateTimeImmutable())->format('Y-m-d'),
        ];
    }

    /**
     * @return list<array{id: int, code: string}>
     */
    public function currencies(): array
    {
        $currencies = [];

        foreach (CurrencyQuery::create()->orderByByDefault(Criteria::DESC)->orderByCode()->find() as $currency) {
            $currencies[] = ['id' => (int) $currency->getId(), 'code' => (string) $currency->getCode()];
        }

        return $currencies;
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    private function countries(string $locale): array
    {
        $countries = [];

        // A supplier is where it is: a country the shop hides from its buyers is still an address.
        foreach (CountryQuery::create()->joinWithI18n($locale)->useI18nQuery($locale)->orderByTitle()->endUse()->find() as $country) {
            $countries[] = ['id' => (int) $country->getId(), 'title' => (string) $country->setLocale($locale)->getTitle()];
        }

        return $countries;
    }
}
