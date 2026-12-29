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

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Translation\Overlay\TranslationOverlayLoader;
use Thelia\Core\SharedCache\SharedCacheKey;
use Thelia\Core\SharedCache\SharedCachePurgerInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\LangQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Unit\Core\SharedCache\RecordingSharedCachePurger;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The translation screen edits the themes translated by the framework translator: every message
 * of the theme with what the theme says, and the shop's own translation, saved message by message
 * to the overlay under local/, never to the theme.
 */
final class FrameworkTranslationsScreenTest extends WebIntegrationTestCase
{
    private const string SCREEN_URL = '/admin/configuration/translations';

    private const string SAVE_URL = '/admin/configuration/translations/framework';

    private const string UNLISTED_THEME = 'translations-screen-unlisted-theme';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    /** @var array<string, string|null> the content of each overlay file a test may write, null when absent */
    private array $overlayBefore = [];

    private bool $overlayDirectoryExisted = true;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!is_dir($this->projectDir().'/templates/frontOffice/flexy/translations')) {
            self::markTestSkipped('The Flexy theme is not installed in this checkout.');
        }

        $this->overlayDirectoryExisted = is_dir($this->overlayDirectory());

        foreach (['messages.fr_FR.yaml', 'messages.es_ES.yaml'] as $file) {
            $path = $this->overlayDirectory().'/'.$file;
            $this->overlayBefore[$path] = is_file($path) ? (string) file_get_contents($path) : null;
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $admin = $this->factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        $filesystem = new Filesystem();

        foreach ($this->overlayBefore as $path => $content) {
            null === $content ? $filesystem->remove($path) : $filesystem->dumpFile($path, $content);
        }

        $filesystem->remove($this->unlistedThemeDirectory());

        if (!$this->overlayDirectoryExisted && [] === glob($this->overlayDirectory().'/*')) {
            $filesystem->remove($this->overlayDirectory());
        }

        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheFrontThemeListsItsMessagesWithWhatTheThemeSays(): void
    {
        $crawler = $this->screen('fr_FR');

        self::assertSame(self::SAVE_URL, $crawler->filter('[data-testid="translations-form"]')->attr('action'));
        self::assertGreaterThan(500, $crawler->filter('[data-testid="framework-translation-row"]')->count());
        self::assertSame(['Theme flexy'], $crawler->filter('[data-testid="framework-translations-theme-column"]')->each(static fn (Crawler $cell): string => trim($cell->text())));

        $search = $this->row($crawler, 'Search');
        $flexy = Yaml::parseFile($this->projectDir().'/templates/frontOffice/flexy/translations/messages.fr_FR.yaml');
        self::assertSame($flexy['Search'], trim($search->filter('[data-testid="framework-translation-theme"]')->text()));
        self::assertSame('', $search->filter('[data-testid="framework-translation-input"]')->attr('value'), 'No translation of the shop yet.');
        self::assertNull($search->filter('[data-testid="framework-translation-input"]')->attr('name'), 'A row is sent only when it changes, by the script.');
        self::assertStringContainsString('local/I18n/symfony/messages.fr_FR.yaml', $crawler->filter('[data-testid="framework-translations-file"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="framework-translations-servers"]'), 'The limit of several servers is told.');
        self::assertCount(0, $crawler->filter('input[name="translation[]"]'), 'The editor of the Thelia catalogues is not rendered.');
    }

    public function testTheMissingMessagesOfALanguageAreFlaggedAndCounted(): void
    {
        $crawler = $this->screen('cs_CZ');

        $missing = $crawler->filter('[data-testid="framework-translation-row"][data-missing="1"]')->count();
        self::assertGreaterThan(300, $missing, 'Flexy ships no Czech texts.');
        self::assertSame((string) $missing, trim($crawler->filter('[data-testid="framework-translations-missing-count"]')->text()));
    }

    public function testASavedTranslationGoesToTheOverlayAndShowsOnTheScreen(): void
    {
        $this->screen('fr_FR');
        $this->save('fr_FR', ['Search' => 'Trouver']);

        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertSame('Trouver', $this->overlay('fr_FR')['Search'] ?? null);

        $crawler = $this->client->followRedirect();
        self::assertSame('Trouver', $this->row($crawler, 'Search')->filter('[data-testid="framework-translation-input"]')->attr('value'));
        self::assertStringContainsString('Translations saved: 1.', $crawler->html());
    }

    public function testASavedTranslationPurgesThePagesOfTheSharedCache(): void
    {
        $purger = new RecordingSharedCachePurger();
        static::getContainer()->set(SharedCachePurgerInterface::class, $purger);
        $this->screen('fr_FR');
        $purger->calls = [];

        $this->save('fr_FR', ['Search' => 'Trouver']);

        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertContains([SharedCacheKey::ALL], $purger->calls, 'The pages in the cache still show the former wording.');
    }

    public function testEmptyingTheTranslationBringsTheThemeWordingBack(): void
    {
        $this->screen('fr_FR');
        $this->save('fr_FR', ['Search' => 'Trouver', 'Cart' => 'Chariot']);
        $this->save('fr_FR', ['Search' => '']);

        self::assertArrayNotHasKey('Search', $this->overlay('fr_FR'));
        self::assertSame('Chariot', $this->overlay('fr_FR')['Cart'] ?? null, 'The other translations of the shop are kept.');
    }

    public function testATranslationThatBreaksThePluralFormsIsRefusedAndNothingIsWritten(): void
    {
        $crawler = $this->screen('fr_FR');
        $plural = $crawler->filter('[data-testid="framework-translation-row"]')->reduce(static fn (Crawler $row): bool => str_contains((string) $row->attr('data-reference'), '|') && str_contains((string) $row->attr('data-reference'), '%count%'));
        self::assertGreaterThan(0, $plural->count(), 'Flexy has plural texts.');
        $pluralId = (string) $plural->first()->attr('data-id');

        $this->save('fr_FR', ['Search' => 'Trouver', $pluralId => '%count% articles']);

        self::assertSame([], $this->overlay('fr_FR'), 'Not even the valid change is written.');
        self::assertStringContainsString('Nothing was saved.', $this->client->followRedirect()->html());
    }

    public function testTheRightToUpdateTranslationsIsNeededToSave(): void
    {
        $token = $this->sessionToken();
        $admin = $this->factory->restrictedAdmin([AdminResources::TRANSLATIONS => [AccessManager::VIEW]]);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $crawler = $this->screen('fr_FR');
        self::assertNotNull($this->row($crawler, 'Search')->filter('[data-testid="framework-translation-input"]')->attr('readonly'));
        self::assertCount(0, $crawler->filter('button[name="save_mode"]'), 'No save button without the right to update.');

        $this->save('fr_FR', ['Search' => 'Trouver'], $token);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->overlay('fr_FR'));
    }

    public function testAForgedTokenWritesNothing(): void
    {
        $this->screen('fr_FR');
        $this->save('fr_FR', ['Search' => 'Trouver'], 'forged');

        self::assertNotSame(302, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->overlay('fr_FR'));
    }

    public function testATemplateTheSelectorDoesNotOfferGetsNoFrameworkEditor(): void
    {
        // A theme whose descriptor lacks <languages> is left out of the selector: the form could not
        // post it back on save, and the Thelia editor cannot read its descriptor. Neither editor opens.
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->unlistedThemeDirectory().'/template.xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <template xmlns="http://thelia.net/schema/dic/template">
                <descriptive locale="en"><title>Unlisted theme</title></descriptive>
                <version>1.0.0</version>
                <thelia>3.3.0</thelia>
                <stability>prod</stability>
            </template>
            XML);
        $filesystem->dumpFile($this->unlistedThemeDirectory().'/translations/messages.fr_FR.yaml', "Search: Chercher\n");

        $crawler = $this->client->request('GET', self::SCREEN_URL, [
            'item_to_translate' => 'fo',
            'item_name' => self::UNLISTED_THEME,
            'edit_language_id' => $this->languageId('fr_FR'),
        ]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertNotContains(self::UNLISTED_THEME, $crawler->filter('option')->each(static fn (Crawler $option): string => (string) $option->attr('value')), 'The selector does not offer the theme.');
        self::assertCount(0, $crawler->filter('[data-testid="framework-translations-table"]'), 'No framework editor for a theme the selector does not offer.');
        self::assertCount(0, $crawler->filter('input[name="text[]"]'), 'No Thelia editor either.');
    }

    public function testTheCoreIsStillTranslatedWithTheTheliaEditor(): void
    {
        $crawler = $this->client->request('GET', self::SCREEN_URL, ['item_to_translate' => 'co', 'edit_language_id' => $this->languageId('fr_FR')]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('/admin/configuration/translations/update', $crawler->filter('[data-testid="translations-form"]')->attr('action'));
        // The core holds more texts than a form allows under PHP's default max_input_vars (1000):
        // the Thelia editor then shows its warning instead of the fields, after reading the core.
        self::assertGreaterThan(
            0,
            $crawler->filter('input[name="text[]"]')->count() + $crawler->filter('[data-testid="translations-max-input-vars"]')->count(),
            'The Thelia editor lists the core texts, or says they need more input fields than PHP allows.',
        );
        self::assertCount(0, $crawler->filter('[data-testid="framework-translations-table"]'));
    }

    private function screen(string $locale): Crawler
    {
        $crawler = $this->client->request('GET', self::SCREEN_URL, [
            'item_to_translate' => 'fo',
            'item_name' => 'flexy',
            'edit_language_id' => $this->languageId($locale),
        ]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return $crawler;
    }

    /**
     * @param array<string, string> $changes
     */
    private function save(string $locale, array $changes, ?string $token = null): void
    {
        $this->client->request('POST', self::SAVE_URL, [
            '_token' => $token ?? $this->sessionToken(),
            'item_to_translate' => 'fo',
            'item_name' => 'flexy',
            'edit_language_id' => $this->languageId($locale),
            'changes' => json_encode($changes, \JSON_THROW_ON_ERROR),
            'save_mode' => 'stay',
        ]);
    }

    private function row(Crawler $crawler, string $id): Crawler
    {
        $row = $crawler->filter('[data-testid="framework-translation-row"]')->reduce(static fn (Crawler $row): bool => $row->attr('data-id') === $id);
        self::assertCount(1, $row, 'The row of "'.$id.'".');

        return $row;
    }

    /**
     * @return array<string, string>
     */
    private function overlay(string $locale): array
    {
        $path = $this->overlayDirectory().'/messages.'.$locale.'.yaml';

        /** @var array<string, string> $messages */
        $messages = is_file($path) ? (Yaml::parseFile($path) ?? []) : [];

        return array_diff_key($messages, Yaml::parse($this->overlayBefore[$path] ?? '') ?? []);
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

    private function unlistedThemeDirectory(): string
    {
        return $this->projectDir().'/templates/frontOffice/'.self::UNLISTED_THEME;
    }

    private function overlayDirectory(): string
    {
        return $this->projectDir().'/'.TranslationOverlayLoader::DIRECTORY;
    }

    private function projectDir(): string
    {
        return (string) static::getContainer()->getParameter('kernel.project_dir');
    }
}
