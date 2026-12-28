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

use BackOfficeDefaultTwigBundle\BackOfficeDefaultTwigBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The edit sheets hand their forms to bo-unsaved-changes: leaving with a change warns,
 * and sending one form while another tab is changed names that tab first. The behaviour
 * runs in the browser; what is checked here is what the page gives the controller.
 */
final class UnsavedChangesGuardTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== BackOfficeDefaultTwigBundle::ACTIVE_TEMPLATE_NAME) {
            self::markTestSkipped(
                'The Twig back-office is not the active admin template of the test shop: its routes are not registered.',
            );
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
        $this->injector->clear();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function sheets(): iterable
    {
        yield 'product' => ['product', ['product-edit-form', 'product-seo-form', 'product-feature-batch-form']];
        yield 'category' => ['category', ['category-edit-form', 'category-seo-form']];
        yield 'folder' => ['folder', ['folder-edit-form', 'folder-seo-form']];
        yield 'content' => ['content', ['content-edit-form', 'content-seo-form']];
        yield 'brand' => ['brand', ['brand-edit-form', 'brand-seo-form']];
    }

    public function testTheStoreConfigurationWarnsWhenOneOfItsTwoFormsWouldBeLost(): void
    {
        $crawler = $this->client->request('GET', '/admin/configuration/store?lang=en');
        self::assertResponseIsSuccessful();

        $page = $crawler->filter('[data-testid="config-store-page"][data-controller="bo-unsaved-changes"]');
        self::assertCount(1, $page->filter('form[data-testid="config-store-form"][data-bo-unsaved-changes-target="form"]'));
        self::assertCount(1, $page->filter('form[data-testid="config-store-quotes-form"][data-bo-unsaved-changes-target="form"]'));
        self::assertCount(1, $page->filter($page->attr('data-bo-unsaved-changes-modal-value')));
        self::assertStringContainsString('saved separately', $page->filter('[data-testid="config-store-unsaved-submit"]')->text());
    }

    /**
     * @param list<string> $forms
     */
    #[DataProvider('sheets')]
    public function testTheSheetIsGuardedAndCanNameTheChangedTabs(string $sheet, array $forms): void
    {
        $crawler = $this->client->request('GET', $this->url($sheet));
        self::assertResponseIsSuccessful();

        $page = $crawler->filter('[data-testid="'.$sheet.'-edit-page"]');
        self::assertSame('bo-unsaved-changes', $page->attr('data-controller'));
        self::assertSame('true', $page->attr('data-bo-unsaved-changes-warn-on-unload-value'), 'Leaving by the menu warns too.');
        self::assertSame('#'.$sheet.'-unsaved-changes-modal', $page->attr('data-bo-unsaved-changes-modal-value'));

        foreach ($forms as $form) {
            $node = $page->filter('form[data-testid="'.$form.'"]');
            self::assertCount(1, $node, $form);
            self::assertSame('form', $node->attr('data-bo-unsaved-changes-target'), $form.' is watched.');
            // The name of the tab is read from the button that opens the pane of the form.
            $pane = $node->ancestors()->filter('.tab-pane')->last();
            self::assertCount(1, $page->filter('[data-bs-target="#'.$pane->attr('id').'"]'), $form.' sits on a tab.');
        }

        $modal = $page->filter('#'.$sheet.'-unsaved-changes-modal');
        foreach (['submitMessage', 'tabNames', 'submitButton', 'leaveButton', 'saveButton'] as $target) {
            self::assertCount(1, $modal->filter('[data-bo-unsaved-changes-target="'.$target.'"]'), $target);
        }
        self::assertSame(
            'bo-unsaved-changes#submitAnyway',
            $modal->filter('[data-bo-unsaved-changes-target="submitButton"]')->attr('data-action'),
        );
    }

    private function url(string $sheet): string
    {
        return match ($sheet) {
            'product' => '/admin/products/update?product_id='.$this->productId(),
            'category' => '/admin/categories/update?category_id='.$this->factory->category()->getId(),
            'folder' => '/admin/folders/update/'.$this->factory->folder()->getId(),
            'content' => '/admin/content/update/'.$this->factory->content($this->factory->folder())->getId(),
            'brand' => '/admin/brand/update/'.$this->factory->brand()->getId(),
        };
    }

    private function productId(): int
    {
        $currency = CurrencyQuery::create()->findOneByByDefault(1);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency ?? $this->factory->currency());

        // The attributes and features form is only there for a product with a template.
        $product->setTemplateId($this->factory->template()->getId())->save($this->getPropelConnection());

        return (int) $product->getId();
    }
}
