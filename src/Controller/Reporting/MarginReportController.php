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

namespace BackOfficeDefaultTwigBundle\Controller\Reporting;

use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Purchasing\MarginScreens;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Security\AccessManager;
use Twig\Environment;

/**
 * Reports > Margins: the margin of the orders of a period by product, category or main supplier,
 * with the share of the revenue sold without a known cost.
 */
final class MarginReportController
{
    private const TEMPLATE = '@BackOfficeDefaultTwig/reports/margin.html.twig';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly MarginScreens $margins,
        private readonly Environment $twig,
    ) {
    }

    #[Route('/admin/reports/margin', name: MarginScreens::ROUTE, methods: ['GET'])]
    public function report(Request $request): Response
    {
        if ($denied = $this->access->check(MarginScreens::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        if (!MarginScreens::coreComputesMargins()) {
            return new Response($this->twig->render(self::TEMPLATE, ['report' => null]));
        }

        $report = $this->margins->report(
            DateRange::fromRequest($request),
            MarginScreens::grouping($request->query->getString('by') ?: null),
            $request->getLocale(),
            $request->query->getInt('page', 1),
        );

        return new Response($this->twig->render(self::TEMPLATE, ['report' => $report]));
    }
}
