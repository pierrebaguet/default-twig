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
use Thelia\Model\Category;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The counters of a category row lead to what they count: the subcategories at the top of
 * the category page, its products further down the same page.
 */
final class CategoryListLinksTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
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
        if (isset($this->injector)) {
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheProductCounterOpensTheProductsOfTheCategory(): void
    {
        $category = $this->titled();
        $this->titled(['parent' => $category->getId()]);
        $this->factory->product($category, $this->factory->taxRule(), $this->factory->currency());

        $link = $this->row(0, $category)->filter('[data-testid="category-products-link"]');

        self::assertCount(1, $link);
        self::assertStringContainsString('1', $link->text());

        $url = parse_url($link->link()->getUri());
        self::assertSame('category_id='.$category->getId(), $url['query'] ?? '');

        $page = $this->client->click($link->link());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            'category-products-section',
            $page->filter('#'.($url['fragment'] ?? 'missing-fragment'))->attr('data-testid'),
            'The link lands on the products, below the subcategories.',
        );
        self::assertCount(1, $page->filter('[data-testid="datatable-category-products-row"]'));
    }

    public function testTheSubcategoryCounterOpensTheSubcategoriesAtEveryLevel(): void
    {
        $root = $this->titled();
        $category = $this->titled(['parent' => $root->getId()]);
        $child = $this->titled(['parent' => $category->getId()]);

        $link = $this->row((int) $root->getId(), $category)->filter('[data-testid="category-children-link"]');

        self::assertCount(1, $link);
        self::assertStringEndsWith('?category_id='.$category->getId(), $link->link()->getUri());

        $page = $this->client->click($link->link());
        self::assertCount(1, $page->filter('[data-testid="datatable-categories-row"][data-row-id="'.$child->getId().'"]'));
    }

    public function testACounterAtZeroIsNotALink(): void
    {
        $category = $this->titled();

        $row = $this->row(0, $category);

        self::assertCount(1, $row->filter('a.fw-medium'), 'The title still opens the category.');
        self::assertCount(0, $row->filter('[data-testid="category-products-link"]'));
        self::assertCount(0, $row->filter('[data-testid="category-children-link"]'));
        self::assertCount(1, $row->filter('small.text-muted'), 'The empty counters are still shown.');
    }

    private function row(int $parentId, Category $category): Crawler
    {
        $page = $this->client->request('GET', '/admin/categories?category_id='.$parentId);
        $row = $page->filter('[data-testid="datatable-categories-row"][data-row-id="'.$category->getId().'"]');
        self::assertCount(1, $row);

        return $row;
    }

    /**
     * The list joins the translation of the category: one without a title is not in it.
     *
     * @param array<string, mixed> $overrides
     */
    private function titled(array $overrides = []): Category
    {
        $category = $this->factory->category($overrides);
        foreach (['en_US', 'fr_FR'] as $locale) {
            $category->setLocale($locale)->setTitle('Category '.$category->getId());
        }
        $category->save($this->getPropelConnection());

        return $category;
    }
}
