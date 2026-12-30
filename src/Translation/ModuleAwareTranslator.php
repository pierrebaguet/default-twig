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

namespace BackOfficeDefaultTwigBundle\Translation;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\CacheWarmer\WarmableInterface;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\HttpFoundation\RequestPath;
use Thelia\Core\Translation\Translator as TheliaTranslator;

/**
 * Module hook templates rendered in the Twig back-office call `|trans` with a
 * module domain (e.g. 'seone', 'admincomment.bo.default'). That filter resolves
 * against the Symfony translator, which only carries the theme 'messages'
 * catalogue, so those keys fall back to their English source.
 *
 * This decorator routes module domains to the Thelia translator, which already
 * holds every module and template catalogue plus the admin locale. Theme and
 * framework domains ('messages', 'validators', 'backoffice', no domain) keep
 * using the Symfony translator, and the delegation only applies to /admin
 * requests so the front office is left as-is.
 *
 * The back office catalogue is the 'backoffice' domain, apart from the front
 * theme's 'messages', so a key both define keeps its front wording on the
 * storefront. Its templates, form labels and the module hooks that translate
 * without a domain still ask for 'messages': on /admin, such a lookup reads the
 * back office catalogue first.
 */
#[AsDecorator('translator')]
final readonly class ModuleAwareTranslator implements TranslatorInterface, TranslatorBagInterface, LocaleAwareInterface, WarmableInterface
{
    public const BACK_OFFICE_DOMAIN = 'backoffice';

    public function __construct(
        #[AutowireDecorated]
        private TranslatorInterface&TranslatorBagInterface&LocaleAwareInterface $inner,
        private RequestStack $requestStack,
    ) {
    }

    public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        if (null !== $id && $this->isThemeDomain($domain) && $this->isAdminRequest()
            && $this->inner->getCatalogue($locale)->has($id, self::BACK_OFFICE_DOMAIN)) {
            return $this->inner->trans($id, $parameters, self::BACK_OFFICE_DOMAIN, $locale);
        }

        if (!$this->isModuleDomain($domain) || !$this->isAdminRequest()) {
            return $this->inner->trans($id, $parameters, $domain, $locale);
        }

        try {
            $theliaTranslator = TheliaTranslator::getInstance();
        } catch (\RuntimeException) {
            return $this->inner->trans($id, $parameters, $domain, $locale);
        }

        $translated = $theliaTranslator->trans(
            (string) $id,
            $parameters,
            $domain,
            $locale ?? $this->inner->getLocale(),
            false,
        );

        return '' !== $translated
            ? $translated
            : $this->inner->trans($id, $parameters, $domain, $locale);
    }

    public function getLocale(): string
    {
        return $this->inner->getLocale();
    }

    public function setLocale(string $locale): void
    {
        $this->inner->setLocale($locale);
    }

    public function getCatalogue(?string $locale = null): MessageCatalogueInterface
    {
        return $this->inner->getCatalogue($locale);
    }

    public function getCatalogues(): array
    {
        return $this->inner->getCatalogues();
    }

    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        if ($this->inner instanceof WarmableInterface) {
            return $this->inner->warmUp($cacheDir, $buildDir);
        }

        return [];
    }

    private function isModuleDomain(?string $domain): bool
    {
        return null !== $domain && 'messages' !== $domain && 'validators' !== $domain && self::BACK_OFFICE_DOMAIN !== $domain;
    }

    private function isThemeDomain(?string $domain): bool
    {
        return null === $domain || 'messages' === $domain;
    }

    private function isAdminRequest(): bool
    {
        $request = $this->requestStack->getMainRequest();

        return null !== $request && RequestPath::isBackOffice($request);
    }
}
