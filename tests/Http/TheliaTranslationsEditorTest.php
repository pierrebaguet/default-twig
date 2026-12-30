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

namespace BackOfficeDefaultTwigBundle\Tests\Http;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The Thelia editor of the translation screen, on a development instance (debug kernel): the
 * translations of a module are saved to the shop's override under local/I18n/, and to the
 * module's own catalogue only in developer mode, never into a package Composer installed.
 */
final class TheliaTranslationsEditorTest extends WebIntegrationTestCase
{
    private const string SCREEN_URL = '/admin/configuration/translations';

    private const string SAVE_URL = '/admin/configuration/translations/update';

    private const string PROJECT_MODULE = 'TranslationsEditorProbe';

    private const string TEXT = 'Pay by cheque';

    /** A catalogue the editor finds in place: one it has to create first makes it clear the whole cache. */
    private const string EMPTY_CATALOGUE = "<?php\n\nreturn [];\n";

    private AdminSessionInjector $injector;

    /** @var array<string, string|null> the content of each file a test may write, null when absent */
    private array $filesBefore = [];

    protected static function createClient(array $options = [], array $server = []): KernelBrowser
    {
        // Developer mode exists on development instances only: the kernel runs in debug.
        return parent::createClient(['debug' => true] + $options, $server);
    }

    /** @var array{error: callable|null, exception: callable|null} the handlers PHPUnit saw before the kernel booted */
    private array $handlersBefore;

    protected function setUp(): void
    {
        $this->handlersBefore = ['error' => $this->currentErrorHandler(), 'exception' => $this->currentExceptionHandler()];

        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        self::assertTrue((bool) static::getContainer()->getParameter('kernel.debug'), 'The kernel of this test runs in debug.');

        $chequeCatalogue = $this->cheque()->getAbsoluteFrontOfficeI18nTemplatePath('default').'/fr_FR.php';
        self::assertFileExists($chequeCatalogue, 'Composer installed the Cheque module with its French front-office catalogue.');

        foreach ([$this->shopOverride(), $chequeCatalogue] as $path) {
            $this->filesBefore[$path] = is_file($path) ? (string) file_get_contents($path) : null;
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        $filesystem = new Filesystem();

        foreach ($this->filesBefore as $path => $content) {
            null === $content ? $filesystem->remove($path) : $filesystem->dumpFile($path, $content);
        }

        $filesystem->remove($this->projectModuleDirectory());

        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        ConfigQuery::resetCache();

        parent::tearDown();

        // The debug kernel installs the handlers of the framework once per boot, and a cold cache boots it again mid-test.
        while ($this->currentExceptionHandler() !== $this->handlersBefore['exception']) {
            restore_exception_handler();
        }
        while ($this->currentErrorHandler() !== $this->handlersBefore['error']) {
            restore_error_handler();
        }
    }

    private function currentErrorHandler(): ?callable
    {
        $handler = set_error_handler(static fn (): bool => false);
        restore_error_handler();

        return $handler;
    }

    private function currentExceptionHandler(): ?callable
    {
        $handler = set_exception_handler(static fn (): null => null);
        restore_exception_handler();

        return $handler;
    }

    public function testDeveloperModeLeavesTheCataloguesOfAModuleComposerInstalledAlone(): void
    {
        $cheque = $this->cheque();
        $catalogue = $cheque->getAbsoluteFrontOfficeI18nTemplatePath('default').'/fr_FR.php';

        $this->save($cheque, 'fo.default', developerMode: true);

        self::assertSame($this->filesBefore[$catalogue], file_get_contents($catalogue), 'The next update of the package would overwrite the catalogue: it is left as Composer installed it.');
        self::assertSame('Payer par chèque', $this->shopOverrideCatalogue()[self::TEXT] ?? null, 'The translation goes to the shop\'s override.');
    }

    public function testTranslatorsAreSentToTheProjectOfTheliaOnItsPlatform(): void
    {
        $crawler = $this->client->request('GET', self::SCREEN_URL, [
            'item_to_translate' => 'mo',
            'item_name' => $this->cheque()->getId(),
            'module_part' => 'fo.default',
            'edit_language_id' => $this->languageId('fr_FR'),
        ]);

        self::assertSame(['https://crowdin.com/project/thelia'], $crawler->filter('[data-testid="translations-crowdin-warning"] a')->extract(['href']));
    }

    public function testTheScreenOfAModuleComposerInstalledOffersNoDeveloperMode(): void
    {
        $crawler = $this->client->request('GET', self::SCREEN_URL, [
            'item_to_translate' => 'mo',
            'item_name' => $this->cheque()->getId(),
            'module_part' => 'fo.default',
            'edit_language_id' => $this->languageId('fr_FR'),
        ]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="translations-composer-package"]'), 'The screen says why the edit goes to the shop\'s override only.');
        self::assertCount(0, $crawler->filter('[data-testid="translations-mode-developer"]'));
        self::assertSame('false', $crawler->filter('[data-testid="translations-page"]')->attr('data-bo-translations-developer-allowed-value'));
    }

    public function testUserModeWritesTheShopOverrideOnly(): void
    {
        $module = $this->projectModule();

        $this->save($module, 'core', developerMode: false);

        self::assertSame(self::EMPTY_CATALOGUE, file_get_contents($module->getAbsoluteI18nPath().'/fr_FR.php'), 'User mode leaves the versioned catalogue of the module alone.');
        self::assertSame('Payer par chèque', $this->shopOverrideCatalogue()[self::TEXT] ?? null);
    }

    public function testDeveloperModeWritesTheCatalogueOfAModuleOfTheProject(): void
    {
        $module = $this->projectModule();

        $crawler = $this->client->request('GET', self::SCREEN_URL, [
            'item_to_translate' => 'mo',
            'item_name' => $module->getId(),
            'module_part' => 'core',
            'edit_language_id' => $this->languageId('fr_FR'),
        ]);
        self::assertCount(1, $crawler->filter('[data-testid="translations-mode-developer"]'), 'A module of the project can be edited in developer mode.');

        $this->save($module, 'core', developerMode: true);

        self::assertSame([self::TEXT => 'Payer par chèque'], require $module->getAbsoluteI18nPath().'/fr_FR.php');
    }

    private function save(Module $module, string $modulePart, bool $developerMode): void
    {
        $this->client->request('POST', self::SAVE_URL, [
            '_token' => $this->sessionToken(),
            'item_to_translate' => 'mo',
            'item_name' => $module->getId(),
            'module_part' => $modulePart,
            'edit_language_id' => $this->languageId('fr_FR'),
            'save_mode' => 'stay',
            'developer_mode' => $developerMode ? '1' : '0',
            'text' => [self::TEXT],
            'translation' => ['Payer par chèque'],
            'translation_custom' => [''],
            'translation_global' => ['Payer par chèque'],
        ]);

        self::assertSame(302, $this->client->getResponse()->getStatusCode(), 'The editor saves and comes back to the screen.');
    }

    private function cheque(): Module
    {
        $cheque = ModuleQuery::create()->findOneByCode('Cheque');
        self::assertNotNull($cheque, 'The test shop has the Cheque module.');

        return $cheque;
    }

    /** A module of the project: its directory is under local/modules, out of any Composer package. */
    private function projectModule(): Module
    {
        (new Filesystem())->dumpFile($this->projectModuleDirectory().'/I18n/fr_FR.php', self::EMPTY_CATALOGUE);

        $module = (new FixtureFactory($this->getPropelConnection()))->paymentModule(self::PROJECT_MODULE);
        self::assertSame(THELIA_LOCAL_MODULE_DIR, $module->getModuleDir());

        return $module;
    }

    private function projectModuleDirectory(): string
    {
        return THELIA_LOCAL_MODULE_DIR.self::PROJECT_MODULE;
    }

    private function shopOverride(): string
    {
        return THELIA_LOCAL_DIR.'I18n/fr_FR.php';
    }

    /** @return array<string, mixed> */
    private function shopOverrideCatalogue(): array
    {
        $catalogue = require $this->shopOverride();

        return \is_array($catalogue) ? $catalogue : [];
    }

    private function languageId(string $locale): int
    {
        $lang = LangQuery::create()->findOneByLocale($locale);
        self::assertNotNull($lang, 'The test shop has the '.$locale.' language.');

        return (int) $lang->getId();
    }

    private function sessionToken(): string
    {
        $html = (string) $this->client->request('GET', '/admin/configuration/sale-units')->html();
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches), 'The page renders the back-office token.');

        return $matches[1];
    }
}
