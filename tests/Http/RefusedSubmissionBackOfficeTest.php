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
use Symfony\Component\DomCrawler\Form;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Webhook\WebhookStatus;
use Thelia\Model\CatalogPriceRule;
use Thelia\Model\CatalogPriceRuleCriterion;
use Thelia\Model\CatalogPriceRuleQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Map\CatalogPriceRuleTableMap;
use Thelia\Model\Map\SaleTableMap;
use Thelia\Model\PriceList;
use Thelia\Model\ProductQuery;
use Thelia\Model\SaleQuery;
use Thelia\Model\WebhookSubscription;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * A refused write shows its screen again
 * with what was typed, with a 422, instead of emptying the form.
 */
final class RefusedSubmissionBackOfficeTest extends WebIntegrationTestCase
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

    public function testARefusedCompanyOpensTheCreationWindowAgainWithWhatWasTyped(): void
    {
        $page = $this->post('/admin/companies', '/admin/companies/create', ['name' => 'Typed Company', 'siret' => 'AB#12', 'vat_number' => 'FR00TYPED']);

        self::assertSame('Typed Company', $page->filter('#company-create-name')->attr('value'));
        self::assertSame('AB#12', $page->filter('#company-create-siret')->attr('value'));
        self::assertSame('FR00TYPED', $page->filter('#company-create-vat')->attr('value'));
        self::assertCount(1, $page->filter('[data-bo-auto-open-modal-target-value="#company-create-modal"]'), 'The window is opened again.');
        self::assertCount(1, $page->filter('[data-testid="bo-flash-danger"]'), 'The refusal is told on the same page.');
    }

    public function testARefusedSupplierSheetKeepsWhatWasTyped(): void
    {
        $this->post('/admin/suppliers', '/admin/suppliers/create', ['name' => 'Typed Supplier', 'currency_id' => CurrencyQuery::create()->findOneByByDefault(1)?->getId()]);
        $sheet = (string) $this->client->getResponse()->headers->get('Location');

        $page = $this->post($sheet, $sheet.'/save', ['name' => 'Renamed Supplier', 'city' => 'Typed city', 'note' => 'Typed note', 'lead_time_days' => '-3']);

        self::assertSame('Renamed Supplier', $page->filter('#supplier-name')->attr('value'));
        self::assertSame('Typed city', $page->filter('#supplier-city')->attr('value'));
        self::assertSame('-3', $page->filter('#supplier-lead-time')->attr('value'));
        self::assertSame('Typed note', $page->filter('#supplier-note')->text());
        self::assertSame('', (string) $page->filter('[data-testid="supplier-contact-form"] input[name="contact_name"]')->attr('value'), 'The other forms of the page are left alone.');
    }

    public function testARefusedTradeTermsCreationKeepsWhatWasTyped(): void
    {
        $page = $this->post('/admin/configuration/trade-terms', '/admin/configuration/trade-terms/create', ['code' => 'bad code!', 'title' => 'Typed title']);

        self::assertSame('bad code!', $page->filter('#trade-terms-create-code')->attr('value'));
        self::assertSame('Typed title', $page->filter('#trade-terms-create-title-input')->attr('value'));
        self::assertCount(1, $page->filter('[data-bo-auto-open-modal-target-value="#trade-terms-create-modal"]'));
    }

    public function testARefusedCustomerCreationKeepsWhatWasTyped(): void
    {
        $page = $this->submit('/admin/customers', '#customer-create-modal form', ['thelia_customer_create[firstname]' => 'Typed', 'thelia_customer_create[email]' => 'not-an-address']);

        self::assertSame('Typed', $page->filter('#customer-create-modal input[name="thelia_customer_create[firstname]"]')->attr('value'));
        self::assertSame('not-an-address', $page->filter('#customer-create-modal input[name="thelia_customer_create[email]"]')->attr('value'));
        self::assertCount(1, $page->filter('[data-bo-auto-open-modal-target-value="#customer-create-modal"]'));
    }

    public function testARefusedProductCreationKeepsWhatWasTyped(): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $factory->category();
        $page = $this->submit('/admin/products', '#product-create-modal form', ['thelia_product_creation[ref]' => 'TYPED-REF', 'thelia_product_creation[title]' => '']);

        self::assertSame('TYPED-REF', $page->filter('#product-create-modal input[name="thelia_product_creation[ref]"]')->attr('value'));
        self::assertCount(1, $page->filter('[data-bo-auto-open-modal-target-value="#product-create-modal"]'));
    }

    public function testARefusedPriceListKeepsWhatWasTypedAndSoDoesARefusedLine(): void
    {
        $page = $this->submit('/admin/pricing/price-lists', '#price-list-create-modal form', ['thelia_price_list_creation[code]' => 'bad code!', 'thelia_price_list_creation[title]' => 'Typed list']);

        self::assertSame('Typed list', $page->filter('input[name="thelia_price_list_creation[title]"]')->attr('value'));
        self::assertCount(1, $page->filter('[data-bo-auto-open-modal-target-value="#price-list-create-modal"]'));

        $list = (new PriceList())->setCode('typed-lines')->setCurrencyId((int) CurrencyQuery::create()->findOneByByDefault(1)?->getId())->setPriority(100)->setExclusive(0)->setActive(1);
        $list->save($this->getPropelConnection());
        $sheet = '/admin/pricing/price-lists/'.$list->getId();

        $page = $this->post($sheet.'?tab=lines', $sheet.'/lines/add', ['pse_ref' => 'NOPE-REF', 'min_quantity' => '3', 'price' => '9']);

        self::assertSame('NOPE-REF', $page->filter('#price-list-line-add-ref')->attr('value'));
        self::assertSame('3', $page->filter('#price-list-line-add-quantity')->attr('value'));
        self::assertSame('9', $page->filter('#price-list-line-add-price')->attr('value'));
    }

    public function testARefusedWebhookKeepsWhatWasTyped(): void
    {
        $page = $this->submit('/admin/configuration/webhooks', '#webhook-create-modal form', ['thelia_webhook_create[title]' => 'Typed hook', 'thelia_webhook_create[url]' => 'not an address']);

        self::assertSame('Typed hook', $page->filter('input[name="thelia_webhook_create[title]"]')->attr('value'));
        self::assertSame('not an address', $page->filter('input[name="thelia_webhook_create[url]"]')->attr('value'));
    }

    public function testARefusedWebhookWithoutAnyEventComesBackWithoutAnyEvent(): void
    {
        $webhook = (new WebhookSubscription())->setTitle('Receiver')->setUrl('https://hooks.example.com/in')->setSecret(bin2hex(random_bytes(32)))
            ->setEvents('["order.created","order.status_changed"]')->setPayloadMode(WebhookStatus::PAYLOAD_FULL)->setStatus(WebhookStatus::SUBSCRIPTION_ACTIVE);
        $webhook->save($this->getPropelConnection());
        $edit = 'form[action*="/webhooks/save"]';
        $form = $this->client->request('GET', '/admin/configuration/webhooks/update/'.$webhook->getId())->filter($edit)->form();
        $name = $form->getName();
        $values = $form->getPhpValues();
        self::assertSame(['order.created', 'order.status_changed'], array_values($values[$name]['events']));

        unset($values[$name]['events']);
        $values[$name]['title'] = 'Renamed';
        $shown = $this->client->request('POST', $form->getUri(), $values)->filter($edit)->form()->getPhpValues();

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Renamed', $shown[$name]['title']);
        self::assertArrayNotHasKey('events', $shown[$name]);
    }

    public function testAProductReferenceAlreadyTakenIsNamedInsteadOfAnInternalError(): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $category = $factory->category();
        $factory->product($category, $factory->taxRule(), Currency::getDefaultCurrency(), ['ref' => 'TAKEN-REF']);

        $page = $this->submit('/admin/products', '#product-create-modal form', ['thelia_product_creation[ref]' => 'TAKEN-REF', 'thelia_product_creation[title]' => 'Second one']);

        self::assertStringContainsString('already uses the reference', $page->filter('[data-testid="bo-flash-danger"]')->text());
        self::assertSame(1, ProductQuery::create()->filterByRef('TAKEN-REF')->count());
    }

    public function testADateOfAPriceRuleThatCannotBeReadSaysHowToWriteIt(): void
    {
        $form = $this->client->request('GET', '/admin/catalog-price-rule')->filter('#catalog-price-rule-create-modal form')->form();
        $this->client->submit($form, ['thelia_catalog_price_rule_creation[title]' => 'Dated rule']);
        $edit = (string) $this->client->getResponse()->headers->get('Location');

        // 05/01 is a day PHP reads month first: refused as well, never read as the first of May.
        foreach (['31/12/2031', '05/01/2031', '05/01/2031 08:00', '2031-02-31', 'tomorrow'] as $typed) {
            $page = $this->submit($edit, '[data-testid="catalog-price-rule-edit-form"]', ['thelia_catalog_price_rule[start_date]' => $typed]);

            self::assertStringContainsString('cannot be read', $page->filter('[data-testid="bo-flash-danger"]')->text(), $typed);
            self::assertSame($typed, $page->filter('input[name="thelia_catalog_price_rule[start_date]"]')->attr('value'));
        }
    }

    public function testADateOfASaleWrittenDayFirstIsRefusedAndNothingIsSaved(): void
    {
        $sale = (new FixtureFactory($this->getPropelConnection()))->sale(['startDate' => new \DateTime('2031-03-01 00:00:00')]);
        $form = $this->client->request('GET', '/admin/sale/update/'.$sale->getId())->filter('[data-testid="sale-edit-form"]')->form();
        $this->client->submit($form, ['thelia_sale[start_date]' => '05/01/2031']);

        SaleTableMap::clearInstancePool();
        self::assertSame('2031-03-01', SaleQuery::create()->findPk($sale->getId())?->getStartDate('Y-m-d'));
        self::assertStringContainsString('cannot be read', $this->client->followRedirect()->filter('[data-testid="bo-flash-danger"]')->text());
    }

    public function testADateWrittenAsTheFieldAsksIsSavedOnThatDay(): void
    {
        $rule = (new FixtureFactory($this->getPropelConnection()))->catalogPriceRule(['title' => 'Dated rule']);

        foreach (['2031-01-05' => '2031-01-05 00:00:00', '2031-01-05 08:00' => '2031-01-05 08:00:00', '2031-01-05T08:00:30' => '2031-01-05 08:00:30'] as $typed => $stored) {
            $form = $this->client->request('GET', '/admin/catalog-price-rule/update/'.$rule->getId())->filter('[data-testid="catalog-price-rule-edit-form"]')->form();
            $this->client->submit($form, ['thelia_catalog_price_rule[start_date]' => $typed, 'thelia_catalog_price_rule[percentage_value]' => '10']);
            self::assertResponseRedirects();
            CatalogPriceRuleTableMap::clearInstancePool();
            self::assertSame($stored, CatalogPriceRuleQuery::create()->findPk($rule->getId())?->getStartDate('Y-m-d H:i:s'), $typed);
        }
    }

    /**
     * A scope lost on the way would let the corrected rule price the whole catalogue.
     */
    public function testARefusedPriceRuleKeepsItsScopeAndSavesItOnceCorrected(): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $category = $factory->category();
        $product = $factory->product($category, $factory->taxRule(), Currency::getDefaultCurrency());
        $rule = $factory->catalogPriceRule(['title' => 'Draft']);
        $previous = $factory->category();
        $rule->addCatalogPriceRuleCriterion((new CatalogPriceRuleCriterion())->setType(CatalogPriceRule::CRITERION_CATEGORY)->setTargetId($previous->getId()))->save();

        $typed = ['criteria' => ['category' => [(string) $category->getId()]], 'products' => [(string) $product->getId()]];
        $again = $this->refuseRule($rule, ['effect_type' => (string) CatalogPriceRule::EFFECT_TYPE_PERCENTAGE, 'percentage_value' => '20', 'active' => '1', 'start_date' => '31/12/2031'], $typed);
        $shown = $again->getPhpValues();

        self::assertSame($typed, array_intersect_key($shown, $typed));

        $shown['thelia_catalog_price_rule']['start_date'] = '';
        $this->client->request('POST', $again->getUri(), $shown);
        self::assertResponseRedirects();
        CatalogPriceRuleTableMap::clearInstancePool();
        self::assertEquals(
            [CatalogPriceRule::CRITERION_CATEGORY => [$category->getId()], CatalogPriceRule::CRITERION_PRODUCT => [$product->getId()]],
            CatalogPriceRuleQuery::create()->findPk($rule->getId())?->getCriteriaByType(),
        );
    }

    public function testARefusedPriceRuleKeepsTheAmountsAndTheAudienceTyped(): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $customer = $factory->customer($factory->customerTitle());
        $currency = (string) Currency::getDefaultCurrency()->getId();

        $shown = $this->refuseRule($factory->catalogPriceRule(['title' => 'Draft']), [
            'effect_type' => (string) CatalogPriceRule::EFFECT_TYPE_AMOUNT,
            'audience_mode' => (string) CatalogPriceRule::AUDIENCE_MODE_CUSTOMERS,
            'start_date' => '31/12/2031',
        ], ['effect_value' => [$currency => '7.5'], 'rule_customers' => [(string) $customer->getId()]])->getPhpValues();

        self::assertSame('7.5', $shown['effect_value'][$currency]);
        self::assertSame([(string) $customer->getId()], $shown['rule_customers']);
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, mixed>  $lists  what the pickers post next to the form
     */
    private function refuseRule(CatalogPriceRule $rule, array $fields, array $lists): Form
    {
        $selector = '[data-testid="catalog-price-rule-edit-form"]';
        $form = $this->client->request('GET', '/admin/catalog-price-rule/update/'.$rule->getId())->filter($selector)->form();
        $values = $form->getPhpValues();
        $values['thelia_catalog_price_rule'] = $fields + $values['thelia_catalog_price_rule'];
        $page = $this->client->request('POST', $form->getUri(), $lists + $values);
        self::assertResponseStatusCodeSame(422);

        return $page->filter($selector)->form();
    }

    /**
     * Submits a Symfony form of the screen and returns the page a refusal answers with.
     *
     * @param array<string, string> $values
     */
    private function submit(string $screen, string $selector, array $values): Crawler
    {
        $form = $this->client->request('GET', $screen)->filter($selector)->form();
        $form->disableValidation();
        $page = $this->client->submit($form, $values);
        self::assertResponseStatusCodeSame(422);

        return $page;
    }

    /**
     * Posts a form of the screen with its token and returns the page a refusal answers with.
     *
     * @param array<string, mixed> $fields
     */
    private function post(string $screen, string $action, array $fields): Crawler
    {
        $html = (string) $this->client->request('GET', $screen)->html();
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $html, $matches), 'The screen renders the back-office token.');

        $page = $this->client->request('POST', $action, $fields + ['_token' => $matches[1]]);

        if (!$this->client->getResponse()->isRedirect()) {
            self::assertResponseStatusCodeSame(422);
        }

        return $page;
    }
}
