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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Translation;

use BackOfficeDefaultTwigBundle\Translation\ModuleAwareTranslator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * The back office catalogue is the `backoffice` domain, not `messages`: the front theme
 * translates `messages` too, and a key both define (Company, Checkout) used to take the
 * back office wording on the storefront. On /admin, a `messages` lookup reads the back
 * office catalogue first, so the templates, the form labels and the module hooks that
 * translate without a domain keep their back office wording.
 */
final class BackOfficeDomainTest extends TestCase
{
    public function testTheBackOfficeWordingWinsOnAdminPages(): void
    {
        $translator = $this->translatorFor('/admin/customers');

        self::assertSame('Entreprise', $translator->trans('Company'));
        self::assertSame('Entreprise', $translator->trans('Company', [], 'messages'));
    }

    public function testTheFrontWordingWinsOnTheStorefront(): void
    {
        $translator = $this->translatorFor('/customer/register');

        self::assertSame('Société', $translator->trans('Company'));
    }

    public function testTheFrontWordingWinsOnAStorefrontPageWhoseNameStartsWithAdmin(): void
    {
        $translator = $this->translatorFor('/administrative-fees.html');

        self::assertSame('Société', $translator->trans('Company'));
    }

    public function testAKeyOnlyTheFrontDefinesStillReadsOnAdminPages(): void
    {
        $translator = $this->translatorFor('/admin/customers');

        self::assertSame('Tunnel d\'achat', $translator->trans('Checkout tunnel'));
    }

    public function testTheBackOfficeDomainIsReadFromTheFrameworkTranslator(): void
    {
        $translator = $this->translatorFor('/admin/customers');

        self::assertSame('Entreprise', $translator->trans('Company', [], 'backoffice'));
    }

    public function testWithoutARequestTheFrontWordingIsKept(): void
    {
        $translator = new ModuleAwareTranslator($this->frameworkTranslator(), new RequestStack());

        self::assertSame('Société', $translator->trans('Company'));
    }

    public function testTheCataloguesAreNamedAfterTheBackOfficeDomain(): void
    {
        $directory = \dirname(__DIR__, 3).'/translations';

        self::assertFileExists($directory.'/backoffice.fr_FR.php');
        self::assertFileExists($directory.'/backoffice.en_US.php');
        self::assertSame([], glob($directory.'/messages.*') ?: []);
    }

    private function translatorFor(string $path): ModuleAwareTranslator
    {
        $requests = new RequestStack();
        $requests->push(Request::create($path));

        return new ModuleAwareTranslator($this->frameworkTranslator(), $requests);
    }

    private function frameworkTranslator(): Translator
    {
        $translator = new Translator('fr_FR');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['Company' => 'Société', 'Checkout tunnel' => 'Tunnel d\'achat'], 'fr_FR', 'messages');
        $translator->addResource('array', ['Company' => 'Entreprise'], 'fr_FR', 'backoffice');

        return $translator;
    }
}
