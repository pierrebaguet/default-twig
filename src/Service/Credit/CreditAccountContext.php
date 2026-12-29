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

use BackOfficeDefaultTwigBundle\Repository\CreditSettlementRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Credit\DTO\DuePaymentsFilter;
use Thelia\Domain\Credit\Service\CreditAccountService;
use Thelia\Domain\Credit\Service\CreditAmount;
use Thelia\Domain\Credit\Service\DuePaymentsReader;
use Thelia\Domain\Credit\Service\OutstandingCalculator;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Domain\TradeTerms\TradeTermsOrigin;
use Thelia\Domain\TradeTerms\TradeTermsResolver;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Customer;

/**
 * What the account page of a customer shows: the trade terms that apply and the set and origin that
 * produce them, the credit position (limit, outstanding, available, block, overrun), the ageing, the
 * orders that make up the outstanding and the history of the settlements. The amounts reach the page
 * as formatted text, from the DECIMAL strings the core gives, with no rounding before the display.
 * An administrator restricted to some sale units is listed the orders and settlements of those units
 * only; the position and the ageing stay the ones of the whole customer, and the page says so.
 */
final readonly class CreditAccountContext
{
    public function __construct(
        private CreditAccountService $accounts,
        private TradeTermsResolver $resolver,
        private OutstandingCalculator $calculator,
        private DuePaymentsReader $due,
        private CreditSettlementRepository $settlements,
        private CreditMoney $money,
        private AdminAccessChecker $access,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private AdminSaleUnitScope $saleUnitScope,
    ) {
    }

    /**
     * @param bool $recalculate read the outstanding again from the orders and the settlements, without the memory of the request
     *
     * @return array<string, mixed>
     */
    public function build(Customer $customer, string $locale, int $ordersPage, int $settlementsPage, bool $recalculate): array
    {
        $customerId = (int) $customer->getId();
        $position = $this->accounts->positionOf($customer);
        $outstanding = $recalculate ? $this->calculator->outstandingWithoutMemo($customerId) : $position->outstanding;
        $available = null === $position->limit ? null : CreditAmount::subtract($position->limit, $outstanding);
        $ageing = $this->calculator->ageingOf($customerId);
        $saleUnitIds = $this->saleUnitScope->allowedSaleUnitIds();
        $orders = $this->due->page(new DuePaymentsFilter(customerId: $customerId, saleUnitIds: $saleUnitIds), $ordersPage);
        $history = $this->settlements->pageOfCustomer($customerId, $settlementsPage, $saleUnitIds);
        $currencies = [];
        foreach (CurrencyQuery::create()->find() as $currency) {
            $currencies[(int) $currency->getId()] = (string) $currency->getCode();
        }
        $shopCode = (string) Currency::getDefaultCurrency()->getCode();
        $orderUrl = fn (int $orderId): string => $this->urls->generate('admin.order.update.view', ['order_id' => $orderId]);

        return [
            'customer' => $customer,
            'customer_url' => $this->urls->generate('admin.customer.update.view', ['customer_id' => $customerId]),
            'terms' => $this->terms($customer, $locale),
            'position' => [
                'has_right' => $position->hasCreditRight(),
                'limit' => null === $position->limit ? null : $this->money->format($position->limit, $locale),
                'outstanding' => $this->money->format($outstanding, $locale),
                'available' => null === $available ? null : $this->money->format($available, $locale),
                'overdrawn' => null !== $available && CreditAmount::compare($available, '0') < 0,
                'blocked' => $position->blocked,
                'override_until' => $position->overrideUntil,
                'override_active' => $position->overrideActive,
                'recalculated' => $recalculate,
                'currency' => $shopCode,
            ],
            'ageing' => [
                ['key' => 'not_due', 'label' => $this->translator->trans('Not due'), 'amount' => $this->money->format($ageing->notDue, $locale)],
                ['key' => '1_30', 'label' => $this->translator->trans('1 to 30 days late'), 'amount' => $this->money->format($ageing->from1To30Days, $locale)],
                ['key' => '31_60', 'label' => $this->translator->trans('31 to 60 days late'), 'amount' => $this->money->format($ageing->from31To60Days, $locale)],
                ['key' => '61_90', 'label' => $this->translator->trans('61 to 90 days late'), 'amount' => $this->money->format($ageing->from61To90Days, $locale)],
                ['key' => 'over_90', 'label' => $this->translator->trans('Over 90 days late'), 'amount' => $this->money->format($ageing->over90Days, $locale)],
            ],
            'orders' => array_map(fn ($row): array => [
                'id' => $row->orderId,
                'ref' => $row->orderRef,
                'url' => $orderUrl($row->orderId),
                'orderedAt' => $row->orderedAt,
                'dueDate' => $row->dueDate,
                'total' => $this->money->format($row->total, $locale, $row->currencyCode),
                'settled' => $this->money->format($row->settled, $locale, $row->currencyCode),
                'balance' => $this->money->format($row->balance, $locale, $row->currencyCode),
                'balanceRaw' => CreditMoney::field($row->balance, $row->currencyCode),
                'daysOverdue' => $row->daysOverdue,
            ], $orders->rows),
            'orders_total' => $orders->total,
            'orders_page' => $orders->page,
            'orders_last_page' => $orders->lastPage,
            'settlements' => array_map(fn (array $row): array => $row + [
                'amountText' => $this->money->format($row['amount'], $locale, $currencies[$row['currencyId']] ?? $shopCode),
                'amountPlain' => CreditMoney::plain($row['amount']),
                'replacesAmountText' => null === $row['replacesAmount'] ? null : $this->money->format($row['replacesAmount'], $locale, $currencies[$row['currencyId']] ?? $shopCode),
                'replacedByAmountText' => null === $row['replacedByAmount'] ? null : $this->money->format($row['replacedByAmount'], $locale, $currencies[$row['currencyId']] ?? $shopCode),
                'orderUrl' => $orderUrl($row['orderId']),
            ], $history['rows']),
            'settlements_total' => $history['total'],
            'settlements_page' => $history['page'],
            'settlements_last_page' => $history['lastPage'],
            'can_update' => $this->access->can(CreditWriteGate::RESOURCE, AccessManager::UPDATE),
            'today' => new \DateTimeImmutable('today'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function terms(Customer $customer, string $locale): ?array
    {
        $applicable = $this->resolver->for($customer);
        if (null === $applicable) {
            return null;
        }

        $terms = $applicable->terms;
        $terms->setLocale($locale);

        return [
            'id' => (int) $terms->getId(),
            'code' => (string) $terms->getCode(),
            'title' => (string) $terms->getTitle(),
            'url' => $this->urls->generate('admin.trade_terms.view', ['trade_terms_id' => $terms->getId()]),
            'origin' => match ($applicable->origin) {
                TradeTermsOrigin::Customer => $this->translator->trans('The customer'),
                TradeTermsOrigin::Company => $this->translator->trans('The company of the customer'),
                TradeTermsOrigin::CustomerGroup => $this->translator->trans('The customer group'),
            },
            'delay' => $this->translator->trans('%days% days', ['%days%' => (int) $terms->getPaymentDelayDays()]),
            'start' => $terms->paymentDelayStart()->value === 'end_of_month' ? $this->translator->trans('End of month') : $this->translator->trans('Invoice date'),
            'discount' => null === $terms->getEarlyPaymentDiscount() ? null : $this->percent((float) $terms->getEarlyPaymentDiscount(), $locale),
            'freeShipping' => null === $terms->getFreeShippingFrom() ? null : $this->money->format($terms->getFreeShippingFrom(), $locale),
            'priority' => (int) $terms->getPriority(),
        ];
    }

    private function percent(float $value, string $locale): string
    {
        $formatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 6);

        return $formatter->format($value).' %';
    }
}
