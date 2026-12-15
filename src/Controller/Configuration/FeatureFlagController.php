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
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormErrorRenderer;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\Configuration\FeatureFlagSupport;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\TheliaKernel;
use Thelia\Domain\FeatureFlag\FeatureFlags;
use Thelia\Tools\TokenProvider;
use Twig\Environment;

/**
 * The feature flags of the core and of the modules: what each one switches, whether it is
 * on, where that comes from and the version it goes in. The flags the merchant may switch
 * are switched here, unless an environment variable decides; a technical flag is only shown.
 *
 * On a core that predates the feature flags, the service is missing and every route answers 404.
 */
#[Route('/admin/configuration/feature-flags', name: 'admin.configuration.feature-flags.')]
final readonly class FeatureFlagController
{
    private const string RESOURCE = AdminResources::CONFIG;
    private const string LIST_ROUTE = 'admin.configuration.feature-flags.default';

    public function __construct(
        private AdminAccessChecker $access,
        private Environment $twig,
        private TokenProvider $tokens,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private AdminFormErrorRenderer $errorRenderer,
        private AdminLogger $adminLogger,
        private ?FeatureFlags $featureFlags = null,
    ) {
    }

    #[Route('', name: 'default', methods: ['GET'])]
    public function list(): Response
    {
        $featureFlags = $this->featureFlags();

        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        return new Response($this->twig->render('@BackOfficeDefaultTwig/configuration/feature-flag/list.html.twig', [
            'states' => $featureFlags->states(),
            'current_version' => TheliaKernel::THELIA_VERSION,
        ]));
    }

    #[Route('/switch', name: 'switch', methods: ['POST'])]
    public function switch(Request $request): Response
    {
        $featureFlags = $this->featureFlags();

        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::UPDATE)) {
            return $denied;
        }

        $key = (string) $request->request->get('key', '');
        $enabled = '1' === $request->request->get('enabled');

        try {
            // From the body only: a token in the URL would end up in the history and the logs.
            $this->tokens->checkToken((string) $request->request->get('_token', ''));

            $state = $featureFlags->stateOf($key);

            if (!$state->isSwitchableFromTheStore()) {
                $reason = $state->flag->editableByMerchant
                    ? 'The environment variable %variable% decides this flag: change it where the shop is hosted.'
                    : 'This flag is technical: only the environment variable %variable% switches it.';

                throw new \DomainException($this->translator->trans($reason, ['%variable%' => $state->flag->environmentVariable()]));
            }

            $featureFlags->set($key, $enabled);

            $this->adminLogger->log(
                self::RESOURCE,
                AccessManager::UPDATE,
                \sprintf('Feature flag "%s" switched %s', $key, $enabled ? 'on' : 'off'),
            );
        } catch (\Throwable $exception) {
            $this->errorRenderer->setup($this->translator->trans('Feature flag switch'), $exception->getMessage(), null, $exception);
        }

        return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
    }

    private function featureFlags(): FeatureFlags
    {
        if (!FeatureFlagSupport::coreHasFeatureFlags() || null === $this->featureFlags) {
            throw new NotFoundHttpException();
        }

        return $this->featureFlags;
    }
}
