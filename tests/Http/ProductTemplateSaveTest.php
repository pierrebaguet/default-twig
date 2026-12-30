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

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Product;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The product template picked on the General tab of the product sheet is the one saved.
 */
final class ProductTemplateSaveTest extends WebIntegrationTestCase
{
    private const FORM = 'thelia_product_modification';

    private ?AdminSessionInjector $injector = null;

    private ?FixtureFactory $factory = null;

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
        if (null !== $this->injector) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheTemplatePickedOnTheGeneralTabIsApplied(): void
    {
        $current = $this->factory->template();
        $picked = $this->factory->template();
        $product = $this->productOf((int) $current->getId());

        $this->save($product, (string) $picked->getId());

        self::assertSame((int) $picked->getId(), (int) $this->fresh($product)->getTemplateId());
    }

    public function testNoTemplateClearsTheOneOfTheProduct(): void
    {
        $product = $this->productOf((int) $this->factory->template()->getId());

        $this->save($product, '');

        self::assertNull($this->fresh($product)->getTemplateId());
    }

    private function save(Product $product, string $templateId): void
    {
        $crawler = $this->client->request('GET', '/admin/products/update?product_id='.$product->getId());
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="'.self::FORM.'"]')->form();
        $values = $form->getPhpValues();
        $values[self::FORM]['template_id'] = $templateId;
        $values[self::FORM]['title'] = 'Template save';

        $this->client->request($form->getMethod(), $form->getUri(), $values);
        self::assertResponseRedirects();
        self::assertSame('Template save', $this->fresh($product)->setLocale((string) $values[self::FORM]['locale'])->getTitle(), 'The sheet was saved.');
    }

    private function productOf(int $templateId): Product
    {
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            CurrencyQuery::create()->findOneByByDefault(1) ?? $this->factory->currency(),
        );
        $product->setTemplateId($templateId)->save($this->getPropelConnection());

        return $product;
    }

    private function fresh(Product $product): Product
    {
        $product->reload(false, $this->getPropelConnection());

        return $product;
    }
}
