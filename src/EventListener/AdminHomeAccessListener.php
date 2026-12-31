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

namespace BackOfficeDefaultTwigBundle\EventListener;

use BackOfficeDefaultTwigBundle\DTO\Navigation\HiddenMenuEntries;
use BackOfficeDefaultTwigBundle\DTO\Navigation\NavigationSection;
use BackOfficeDefaultTwigBundle\Service\Admin\AccessDeniedResponse;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Navigation\MenuVisibility;
use BackOfficeDefaultTwigBundle\Service\Navigation\NavigationBuilder;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;

/**
 * The home page is where a sign-in lands: an administrator whose profile does not grant it goes
 * to the first screen the menu offers them, or gets the page of the refusal, which keeps the
 * menu and the way out.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 0)]
final readonly class AdminHomeAccessListener
{
    private const HOME_ROUTES = ['admin', 'admin.home'];

    public function __construct(
        private SecurityContext $securityContext,
        private AdminAccessChecker $access,
        private NavigationBuilder $navigation,
        private AccessDeniedResponse $accessDenied,
        private MenuVisibility $visibility,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest()
            || !\in_array($request->attributes->get('_route'), self::HOME_ROUTES, true)
            || !$this->securityContext->hasAdminUser()
            || $this->access->can(AdminResources::HOME, AccessManager::VIEW)
        ) {
            return;
        }

        // A menu whose entries are all hidden from them takes no right away: they still get a screen.
        $url = $this->firstScreen($request, $this->visibility->hidden()) ?? $this->firstScreen($request, new HiddenMenuEntries());

        $event->setResponse(null !== $url ? new RedirectResponse($url) : $this->accessDenied->create());
    }

    private function firstScreen(Request $request, HiddenMenuEntries $hidden): ?string
    {
        foreach ($this->navigation->groups($request->getPathInfo(), [], $request->getLocale(), $hidden) as $group) {
            foreach ($group->items as $section) {
                if (!$section instanceof NavigationSection || 'home' === $section->key) {
                    continue;
                }

                $urls = null !== $section->url ? [$section->url] : array_column($section->entries, 'url');

                foreach ($urls as $url) {
                    // A module lists its links whatever the rights of the profile, and its pages
                    // may refuse them: they stay in the menu, but are not where one is sent.
                    if (!str_contains($url, '/admin/module/')) {
                        return $url;
                    }
                }
            }
        }

        return null;
    }
}
