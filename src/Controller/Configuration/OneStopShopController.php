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

namespace BackOfficeDefaultTwigBundle\Controller\Configuration;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Export\SpreadsheetCsv;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use BackOfficeDefaultTwigBundle\Service\Taxation\OneStopShopScreen;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Twig\Environment;

/**
 * The one-stop shop: the sales of the year to consumers of other member states against the
 * threshold, and the VAT of a period by country of taxation and rate, with its CSV file. The
 * screen shows turnover: the screen and its file ask for the same permission.
 */
#[Route('/admin/configuration/one-stop-shop', name: 'admin.configuration.one-stop-shop.')]
final readonly class OneStopShopController
{
    private const RESOURCE = AdminResources::TAX;

    public function __construct(
        private AdminAccessChecker $access,
        private OneStopShopScreen $screen,
        private Environment $twig,
        private PortfolioAccess $portfolio,
    ) {
    }

    #[Route('', name: 'view', methods: ['GET'])]
    public function view(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $this->refuseASalesRepresentative();

        return new Response($this->twig->render('@BackOfficeDefaultTwig/configuration/one-stop-shop/index.html.twig', $this->screen->view($request)));
    }

    #[Route('/export', name: 'export', methods: ['GET'])]
    public function export(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $this->refuseASalesRepresentative();

        [$from, $to] = $this->screen->period($request);
        $lines = $this->screen->csvLines($request);

        $response = new StreamedResponse(static function () use ($lines): void {
            $handle = fopen('php://output', 'w');

            if (false === $handle) {
                return;
            }

            foreach ($lines as $line) {
                fwrite($handle, SpreadsheetCsv::line($line));
            }

            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="vat-by-country-'.$from->format('Y-m-d').'-'.$to->format('Y-m-d').'.csv"');

        return $response;
    }

    /**
     * The sales by country are the ones of the whole shop, which no portfolio bounds: the screen
     * does not exist for a sales representative.
     */
    private function refuseASalesRepresentative(): void
    {
        if ($this->portfolio->isRestricted()) {
            throw new NotFoundHttpException();
        }
    }
}
