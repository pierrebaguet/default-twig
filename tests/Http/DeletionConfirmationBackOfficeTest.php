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
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * A deletion on a sheet waits for a confirmation that names what is deleted: the button of the
 * sheet opens the dialog, and only the form of the dialog posts.
 */
final class DeletionConfirmationBackOfficeTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheContactAndTheClosureOfASupplierAreDeletedFromADialog(): void
    {
        $this->post('/admin/suppliers', '/admin/suppliers/create', ['name' => 'Confirmed Supplier', 'currency_id' => CurrencyQuery::create()->findOneByByDefault(1)?->getId()]);
        $sheet = (string) $this->client->getResponse()->headers->get('Location');
        $this->post($sheet, $sheet.'/contacts', ['contact_name' => 'Jeanne Contact']);
        $this->post($sheet, $sheet.'/closures', ['starts_on' => '2030-08-01', 'ends_on' => '2030-08-15', 'label' => 'Summer break']);

        $page = $this->client->request('GET', $sheet);

        $this->assertDialogNames($page, '[data-testid="supplier-contacts"] button[data-bs-toggle="modal"]', 'Jeanne Contact', '#/contacts/\d+/delete$#');
        $this->assertDialogNames($page, '[data-testid="supplier-closures"] button[data-bs-toggle="modal"]', 'Summer break', '#/closures/\d+/delete$#');
        self::assertCount(0, $page->filter('[data-testid="supplier-contacts"] form[action$="/delete"], [data-testid="supplier-closures"] form[action$="/delete"]'), 'No button of the sheet deletes at once.');
    }

    public function testACompanyIsDeletedFromADialogThatNamesIt(): void
    {
        $this->post('/admin/companies', '/admin/companies/create', ['name' => 'Confirmed Company']);

        $page = $this->client->request('GET', (string) $this->client->getResponse()->headers->get('Location'));

        $this->assertDialogNames($page, '[data-testid="company-delete-button"]', 'Confirmed Company', '#/delete$#');
        self::assertCount(1, $page->filter('#company-delete-modal input[name="company_id"]'), 'The dialog says which company is deleted.');
    }

    private function assertDialogNames(Crawler $page, string $button, string $name, string $actionPattern): void
    {
        $trigger = $page->filter($button);
        self::assertCount(1, $trigger);
        self::assertSame('button', $trigger->attr('type'), 'The button of the sheet does not post.');

        $dialog = $page->filter((string) $trigger->attr('data-bs-target'));
        self::assertCount(1, $dialog, 'The button opens a dialog of the page.');
        self::assertStringContainsString($name, $dialog->filter('.modal-body')->text());
        self::assertMatchesRegularExpression($actionPattern, (string) $dialog->filter('form')->attr('action'));
        self::assertCount(1, $dialog->filter('input[name="_token"]'));
    }

    /**
     * Posts a form of the screen with its token.
     *
     * @param array<string, mixed> $fields
     */
    private function post(string $screen, string $action, array $fields): void
    {
        $html = (string) $this->client->request('GET', $screen)->html();
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $html, $matches), 'The screen renders the back-office token.');

        $this->client->request('POST', $action, $fields + ['_token' => $matches[1]]);
        self::assertResponseRedirects();
    }
}
