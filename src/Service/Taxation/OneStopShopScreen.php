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

namespace BackOfficeDefaultTwigBundle\Service\Taxation;

use BackOfficeDefaultTwigBundle\Repository\TaxRuleCoverageRepository;
use BackOfficeDefaultTwigBundle\Service\I18n\CountryFlag;
use BackOfficeDefaultTwigBundle\Service\I18n\CountryStateProvider;
use BackOfficeDefaultTwigBundle\Service\I18n\MoneyFormatter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Domain\Accounting\SalesJournal;
use Thelia\Domain\Localization\Service\EuropeanUnionCountries;
use Thelia\Domain\Taxation\Enum\VatRegime;
use Thelia\Domain\Taxation\OneStopShop\CountryRateTotal;
use Thelia\Domain\Taxation\OneStopShop\OneStopShopLedger;
use Thelia\Domain\Taxation\OneStopShop\OneStopShopReport;
use Thelia\Domain\Taxation\OneStopShop\OneStopShopThreshold;
use Thelia\Domain\Taxation\OneStopShop\SaleScope;
use Thelia\Domain\Taxation\OneStopShop\ThresholdState;

/**
 * What the one-stop shop screen shows: the threshold of the year, the sales of a period by
 * country of taxation and rate, and the tax rules that leave a member state untaxed.
 */
final readonly class OneStopShopScreen
{
    /** The quarters offered as shortcuts, the current one included. */
    private const QUARTERS = 5;

    public const CSV_HEADER = ['scope', 'country', 'rate', 'taxable_amount', 'tax_amount', 'invoices', 'credit_notes', 'reconstituted'];

    public function __construct(
        private OneStopShopThresholdCache $thresholds,
        private TaxRuleCoverageRepository $coverage,
        private CountryStateProvider $countries,
        private MoneyFormatter $money,
        #[Autowire(service: 'translator')]
        private TranslatorInterface $translator,
        private EuropeanUnionCountries $europeanUnion = new EuropeanUnionCountries(),
    ) {
    }

    /**
     * The period asked in the query string (from, to, as Y-m-d), the last whole quarter when
     * it is missing or cannot be read.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    public function period(Request $request, ?\DateTimeImmutable $today = null): array
    {
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->query->get('from', ''));
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->query->get('to', ''));

        if (false === $from || false === $to || $from > $to
            || $from->format('Y-m-d') !== $request->query->get('from') || $to->format('Y-m-d') !== $request->query->get('to')) {
            [$from, $to] = self::quarterOf(self::quarterStart($today ?? new \DateTimeImmutable('today'))->modify('-3 months'));
        }

        return [$from, $to->setTime(23, 59, 59)];
    }

    /**
     * @return array<string, mixed>
     */
    public function view(Request $request): array
    {
        $locale = $request->getLocale();
        [$from, $to] = $this->period($request);
        $report = (new OneStopShopLedger())->read($from, $to, $locale);
        $regime = VatRegime::fromShopConfiguration();
        $shopCountry = OneStopShopLedger::shopCountry();
        $inUnion = $this->europeanUnion->isMember($shopCountry);

        return [
            'regime' => $regime->value,
            'in_union' => $inUnion,
            'threshold' => $inUnion ? $this->thresholdView($this->thresholds->threshold((int) date('Y'), $locale), $locale) : null,
            'period' => [
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'quarters' => $this->quarters($from, $to),
            ],
            'rows' => $this->rows($report, $locale),
            'totals' => [
                'taxable' => $this->money->format($report->taxableCents() / 100, $locale),
                'tax' => $this->money->format($report->taxCents() / 100, $locale),
                'declared_taxable' => $this->money->format(self::sum($report->ofScope(SaleScope::OTHER_MEMBER_STATE), 'taxableCents') / 100, $locale),
                'declared_tax' => $this->money->format(self::sum($report->ofScope(SaleScope::OTHER_MEMBER_STATE), 'taxCents') / 100, $locale),
            ],
            'reconstituted' => $report->reconstitutedCount,
            'warnings' => $report->report->warnings(),
            'uncovered_rules' => VatRegime::ONE_STOP_SHOP === $regime ? $this->uncoveredRules($shopCountry, $locale) : [],
        ];
    }

    /**
     * The home page notice: null when there is nothing to say (below the threshold, already
     * under the one-stop shop, or a shop out of the Union).
     *
     * @return array<string, mixed>|null
     */
    public function notice(string $locale): ?array
    {
        if (VatRegime::ONE_STOP_SHOP === VatRegime::fromShopConfiguration() || !$this->europeanUnion->isMember(OneStopShopLedger::shopCountry())) {
            return null;
        }

        $threshold = $this->thresholds->threshold((int) date('Y'), $locale);

        return ThresholdState::BELOW === $threshold->state() ? null : $this->thresholdView($threshold, $locale);
    }

    /**
     * The lines of the CSV file: the header, then the rows as the core export writes them.
     *
     * @return iterable<list<string>>
     */
    public function csvLines(Request $request): iterable
    {
        [$from, $to] = $this->period($request);
        $report = (new OneStopShopLedger())->read($from, $to, $request->getLocale());

        yield self::CSV_HEADER;

        foreach ($report->totals as $total) {
            yield [
                $total->scope->value,
                $total->country,
                $total->rate,
                SalesJournal::amount($total->taxableCents),
                SalesJournal::amount($total->taxCents),
                (string) $total->invoices,
                (string) $total->creditNotes,
                (string) $total->reconstituted,
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function thresholdView(OneStopShopThreshold $threshold, string $locale): array
    {
        return [
            'year' => $threshold->year,
            'state' => $threshold->state()->value,
            'sales' => $this->money->format($threshold->salesCents / 100, $locale),
            'threshold' => $this->money->format($threshold->thresholdCents / 100, $locale),
            'remaining' => $this->money->format($threshold->remainingCents() / 100, $locale),
            'percent' => $threshold->thresholdCents > 0 ? min(100, (int) floor($threshold->salesCents * 100 / $threshold->thresholdCents)) : 0,
            'reconstituted' => $threshold->reconstitutedCount,
            'last_year' => !$threshold->isCrossedByLastYearOnly() ? null : [
                'year' => $threshold->year - 1,
                'sales' => $this->money->format($threshold->previousYearSalesCents / 100, $locale),
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(OneStopShopReport $report, string $locale): array
    {
        $names = [];

        foreach ($this->countries->countries($locale) as $country) {
            $names[$country['iso']] ??= $country['title'];
        }

        $labels = [
            SaleScope::DOMESTIC->value => $this->translator->trans('Domestic'),
            SaleScope::OTHER_MEMBER_STATE->value => $this->translator->trans('Other member state'),
            SaleScope::INTRA_COMMUNITY_EXEMPT->value => $this->translator->trans('Exempt, reverse charge'),
            SaleScope::OUTSIDE_UNION->value => $this->translator->trans('Outside the European Union'),
        ];

        return array_map(fn (CountryRateTotal $total): array => [
            'id' => $total->scope->value.'-'.$total->country.'-'.$total->rate,
            'scope' => $total->scope->value,
            'scope_label' => $labels[$total->scope->value],
            'country_html' => CountryFlag::named($total->country, $names[$total->country] ?? '').'<span class="fw-semibold">'.htmlspecialchars($names[$total->country] ?? $total->country).'</span> <span class="text-muted small">'.htmlspecialchars($total->country).'</span>',
            'rate' => rtrim(rtrim($total->rate, '0'), '.').' %',
            'taxable' => $this->money->format($total->taxableCents / 100, $locale),
            'tax' => $this->money->format($total->taxCents / 100, $locale),
            'invoices' => (string) $total->invoices,
            'credit_notes' => (string) $total->creditNotes,
            'reconstituted' => 0 === $total->reconstituted ? '' : (string) $total->reconstituted,
        ], $report->totals);
    }

    /**
     * @return list<array{label: string, from: string, to: string, active: bool}>
     */
    private function quarters(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $quarters = [];
        $start = self::quarterStart(new \DateTimeImmutable('today'));

        for ($index = 0; $index < self::QUARTERS; ++$index) {
            [$quarterFrom, $quarterTo] = self::quarterOf($start);
            $quarters[] = [
                'label' => $quarterFrom->format('Y').' Q'.intdiv((int) $quarterFrom->format('n') + 2, 3),
                'from' => $quarterFrom->format('Y-m-d'),
                'to' => $quarterTo->format('Y-m-d'),
                'active' => $quarterFrom->format('Y-m-d') === $from->format('Y-m-d') && $quarterTo->format('Y-m-d') === $to->format('Y-m-d'),
            ];
            $start = $start->modify('-3 months');
        }

        return $quarters;
    }

    /**
     * @return list<array{title: string, countries: string}>
     */
    private function uncoveredRules(string $shopCountry, string $locale): array
    {
        return array_map(static fn (array $rule): array => [
            'title' => $rule['title'],
            'countries' => implode(', ', $rule['countries']),
        ], $this->coverage->rulesMissingMemberStates($shopCountry, $locale));
    }

    private static function quarterStart(\DateTimeImmutable $day): \DateTimeImmutable
    {
        $month = intdiv((int) $day->format('n') - 1, 3) * 3 + 1;

        return $day->setDate((int) $day->format('Y'), $month, 1)->setTime(0, 0);
    }

    /**
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private static function quarterOf(\DateTimeImmutable $start): array
    {
        return [$start, $start->modify('+3 months -1 day')];
    }

    /**
     * @param list<CountryRateTotal> $totals
     */
    private static function sum(array $totals, string $property): int
    {
        return array_sum(array_map(static fn (CountryRateTotal $total): int => $total->{$property}, $totals));
    }
}
