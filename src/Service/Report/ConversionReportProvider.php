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

namespace BackOfficeDefaultTwigBundle\Service\Report;

use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;
use BackOfficeDefaultTwigBundle\DTO\Report\ConversionReport;
use BackOfficeDefaultTwigBundle\DTO\Report\ConversionStepView;
use BackOfficeDefaultTwigBundle\DTO\Report\FunnelCoverage;
use BackOfficeDefaultTwigBundle\Repository\DataTransferRepository;
use BackOfficeDefaultTwigBundle\Service\Dashboard\PeriodOptions;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Cart\Service\CartPurgeHorizon;
use Thelia\Domain\Report\ConversionFunnel\ConversionFunnel;
use Thelia\Domain\Report\ConversionFunnel\ConversionFunnelCalculator;
use Thelia\Domain\Report\ConversionFunnel\FunnelStep;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;

/**
 * The "Reports > Conversion" screen: the checkout funnel of the period, and the
 * searches without result for an administrator allowed on the catalog.
 */
final readonly class ConversionReportProvider
{
    public const ROUTE = 'admin.reports.conversion';

    public const TAB_FUNNEL = 'funnel';

    private const EXPORT_REF = 'thelia.export.conversion_funnel';

    private const STEP_LABELS = [
        FunnelStep::CARTS_CREATED => 'Carts created',
        FunnelStep::CARTS_WITH_ITEMS => 'Carts with at least one line',
        FunnelStep::CARTS_WITH_DELIVERY => 'Delivery module chosen',
        FunnelStep::CARTS_WITH_PAYMENT => 'Payment module chosen',
        FunnelStep::ORDERS_CREATED => 'Orders placed',
        FunnelStep::ORDERS_PAID => 'Orders paid',
    ];

    /**
     * The cart forgets the delivery and payment modules when the shopper goes
     * back to the cart page: these two steps only count the carts that still
     * hold the choice.
     */
    private const LOWER_BOUND_STEPS = [
        FunnelStep::CARTS_WITH_DELIVERY,
        FunnelStep::CARTS_WITH_PAYMENT,
    ];

    private const LOWER_BOUND_HINT = 'Lower bound: cleared when the shopper goes back to the cart.';

    private const ORDERS_HINT = 'Compared with the carts with at least one line.';

    public function __construct(
        private ConversionFunnelCalculator $calculator,
        private DataTransferRepository $dataTransfers,
        private PeriodOptions $periodOptions,
        private SecurityContext $securityContext,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private AdminSaleUnitScope $saleUnitScope,
    ) {
    }

    public function compute(DateRange $range, string $locale): ConversionReport
    {
        $coverage = FunnelCoverage::resolve($range, CartPurgeHorizon::fromConfig(), new \DateTimeImmutable());
        $funnel = $this->funnelCalculator()->total($coverage->from, $coverage->to);

        $steps = [];
        foreach ($funnel->steps as $step) {
            $percentToBase = $step->percentToBase();

            $steps[] = new ConversionStepView(
                key: $step->key,
                label: $this->translator->trans(self::STEP_LABELS[$step->key], [], null, $locale),
                count: $step->count,
                percentToPrevious: FunnelStep::ORDERS_CREATED === $step->key ? null : $step->percentToPrevious(),
                percentToBase: $percentToBase,
                barWidth: null === $percentToBase ? 0 : (int) round(max(0.0, min(100.0, $percentToBase))),
                hint: $this->stepHint($step->key, $locale),
            );
        }

        return new ConversionReport(
            steps: $steps,
            conversionRatePercent: $funnel->conversionRatePercent(),
            conversionFormula: $this->translator->trans('Paid orders ÷ carts with at least one line', [], null, $locale),
            periodOptions: $this->periodOptions->build($range, self::ROUTE),
            range: $range,
            coverage: $coverage,
            ordersOutnumberCheckoutChoices: self::ordersOutnumberCheckoutChoices($funnel),
            exportUrl: $this->exportUrl(),
        );
    }

    /**
     * The checkout clears the delivery and payment modules on a return to the cart
     * page: a period can hold more orders than carts still carrying the choice.
     */
    public static function ordersOutnumberCheckoutChoices(ConversionFunnel $funnel): bool
    {
        return $funnel->step(FunnelStep::ORDERS_CREATED)->count > $funnel->step(FunnelStep::CARTS_WITH_PAYMENT)->count;
    }

    /**
     * The funnel of the carts and orders the administrator reaches.
     */
    private function funnelCalculator(): ConversionFunnelCalculator
    {
        $saleUnitIds = $this->saleUnitScope->allowedSaleUnitIds();

        return null === $saleUnitIds ? $this->calculator : new ConversionFunnelCalculator(null, $saleUnitIds);
    }

    private function stepHint(string $key, string $locale): ?string
    {
        if (\in_array($key, self::LOWER_BOUND_STEPS, true)) {
            return $this->translator->trans(self::LOWER_BOUND_HINT, [], null, $locale);
        }

        if (FunnelStep::ORDERS_CREATED === $key) {
            return $this->translator->trans(self::ORDERS_HINT, [], null, $locale);
        }

        return null;
    }

    private function exportUrl(): ?string
    {
        if (!$this->canView(AdminResources::EXPORT)) {
            return null;
        }

        $exportId = $this->dataTransfers->findExportIdByRef(self::EXPORT_REF);

        return null === $exportId ? null : $this->urls->generate('export.view', ['id' => $exportId]);
    }

    private function canView(string $resource): bool
    {
        return $this->securityContext->isGranted(['ADMIN'], [$resource], [], [AccessManager::VIEW]);
    }
}
