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

namespace BackOfficeDefaultTwigBundle\UiComponents\OneStopShopNotice;

use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use BackOfficeDefaultTwigBundle\Service\Taxation\OneStopShopScreen;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Model\Lang;

/**
 * The home page warning that the sales of the year to consumers of other member states
 * approach or cross the one-stop shop threshold, for an administrator who may see them.
 */
#[AsTwigComponent(name: 'BoOneStopShopNotice', template: '@BackOfficeDefaultTwig/components/OneStopShopNotice/OneStopShopNotice.html.twig')]
final class OneStopShopNotice
{
    public function __construct(
        private readonly SecurityContext $securityContext,
        private readonly RequestStack $requestStack,
        // Null on a core that predates the one-stop shop.
        private readonly ?OneStopShopScreen $screen = null,
        private readonly ?PortfolioAccess $portfolio = null,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getNotice(): ?array
    {
        // The threshold counts the sales of the whole shop: not shown to a sales representative.
        if (null === $this->screen || $this->portfolio?->isRestricted() || !$this->securityContext->isGranted(['ADMIN'], [AdminResources::TAX], [], [AccessManager::VIEW])) {
            return null;
        }

        return $this->screen->notice($this->requestStack->getCurrentRequest()?->getLocale() ?? Lang::getDefaultLanguage()->getLocale());
    }
}
