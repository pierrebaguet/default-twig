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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\Category;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Product;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;
use Thelia\Tests\Support\Trait\CreatesTestFiles;

/**
 * The image of a product opens its sheet, as its title does, in the product list and in
 * the products of a category.
 */
final class ProductListThumbnailLinkTest extends WebIntegrationTestCase
{
    use CreatesTestFiles;

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== BackOfficeDefaultTwigBundle::ACTIVE_TEMPLATE_NAME) {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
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
        $this->cleanUpTestFiles();
        if (isset($this->injector)) {
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheImageOpensTheProductFromTheProductList(): void
    {
        $product = $this->product($this->factory->category());
        $this->withImage($product);

        $row = $this->row('/admin/products?q='.$product->getRef(), 'datatable-products-row', $product);

        $this->assertTheImageLeadsWhereTheTitleDoes($row, $product, 'img');
    }

    public function testTheImageOpensTheProductFromItsCategory(): void
    {
        $category = $this->factory->category();
        $product = $this->product($category);
        $this->withImage($product);

        $row = $this->row('/admin/categories?category_id='.$category->getId(), 'datatable-category-products-row', $product);

        $this->assertTheImageLeadsWhereTheTitleDoes($row, $product, 'img');
    }

    public function testTheIconOfAProductWithoutImageOpensItToo(): void
    {
        $category = $this->factory->category();
        $product = $this->product($category);

        foreach ([
            'datatable-products-row' => '/admin/products?q='.$product->getRef(),
            'datatable-category-products-row' => '/admin/categories?category_id='.$category->getId(),
        ] as $testId => $url) {
            $this->assertTheImageLeadsWhereTheTitleDoes($this->row($url, $testId, $product), $product, '.bi-image');
        }
    }

    private function assertTheImageLeadsWhereTheTitleDoes(Crawler $row, Product $product, string $content): void
    {
        $link = $row->filter('[data-testid="bo-listing-thumbnail-link"]');
        self::assertCount(1, $link);
        self::assertCount(1, $link->filter($content), 'The link holds what the cell shows.');

        self::assertSame('-1', $link->attr('tabindex'), 'The title is the stop of the keyboard, not the image.');
        self::assertSame('true', $link->attr('aria-hidden'), 'The title is what a screen reader reads, not the image.');

        $title = $row->selectLink((string) $product->getTitle());
        self::assertSame($title->link()->getUri(), $link->link()->getUri());

        $sheet = $this->client->click($link->link());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString((string) $product->getTitle(), $sheet->filter('h1')->text());
    }

    private function row(string $url, string $testId, Product $product): Crawler
    {
        $page = $this->client->request('GET', $url);
        $row = $page->filter('[data-testid="'.$testId.'"][data-row-id="'.$product->getId().'"]');
        self::assertCount(1, $row);

        return $row;
    }

    private function product(Category $category): Product
    {
        $product = $this->factory->product($category, $this->factory->taxRule(), $this->factory->currency());
        foreach (['en_US', 'fr_FR'] as $locale) {
            $product->setLocale($locale)->setTitle('Photographed '.$product->getId());
        }
        $product->save($this->getPropelConnection());

        return $product;
    }

    private function withImage(Product $product): void
    {
        $image = $this->factory->productImage($product);
        $this->trackFileForCleanup($image->getUploadDir().\DIRECTORY_SEPARATOR.$image->getFile());
    }
}
