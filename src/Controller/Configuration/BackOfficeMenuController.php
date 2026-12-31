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
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\Navigation\MenuEntryChoices;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Exception\TokenAuthenticationException;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Tools\TokenProvider;
use Twig\Environment;

/**
 * The entries of the side menu the shop shows to its administrators. Hiding one takes it out of
 * the menu of everybody and changes no right: its screens answer as before.
 */
#[Route('/admin/configuration/back-office-menu', name: 'admin.configuration.back-office-menu.')]
final readonly class BackOfficeMenuController
{
    private const string RESOURCE = AdminResources::CONFIG;
    private const string EDIT_ROUTE = 'admin.configuration.back-office-menu.edit';

    public function __construct(
        private AdminAccessChecker $access,
        private AdminLogger $adminLogger,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private TokenProvider $tokens,
        private TranslatorInterface $translator,
        private RequestStack $requestStack,
        private MenuEntryChoices $choices,
    ) {
    }

    #[Route('', name: 'edit', methods: ['GET'])]
    public function edit(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        return new Response($this->twig->render('@BackOfficeDefaultTwig/configuration/back-office-menu/edit.html.twig', [
            'choices' => $this->choices->all($request->getLocale()),
        ]));
    }

    #[Route('', name: 'save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::UPDATE)) {
            return $denied;
        }

        try {
            $this->tokens->checkToken((string) $request->request->get('_token', ''));
        } catch (TokenAuthenticationException) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        $changes = $this->choices->save($this->submitted($request), $request->getLocale());

        foreach ($changes as $state => $labels) {
            if ([] !== $labels) {
                $this->adminLogger->log(self::RESOURCE, AccessManager::UPDATE, \sprintf('Back-office menu, entries %s: %s', $state, implode(', ', $labels)));
            }
        }

        $session = $this->requestStack->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('success', $this->translator->trans('The menu has been saved.'));
        }

        return new RedirectResponse($this->urls->generate(self::EDIT_ROUTE));
    }

    /**
     * The form names the entries it listed next to those switched on, so an entry it did not
     * show, that of a module switched on meanwhile, is not taken for one switched off.
     *
     * @return array<string, bool>
     */
    private function submitted(Request $request): array
    {
        $shown = array_filter($request->request->all('shown'), is_string(...));
        $submitted = [];

        foreach (array_filter($request->request->all('listed'), is_string(...)) as $key) {
            $submitted[$key] = \in_array($key, $shown, true);
        }

        return $submitted;
    }
}
