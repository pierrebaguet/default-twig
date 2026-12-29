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
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Domain\Taxation\Enum\VatRegime;
use Thelia\Domain\Taxation\OneStopShop\OneStopShopLedger;
use Thelia\Domain\Taxation\OneStopShop\OneStopShopThreshold;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\CountryQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderAddressQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * Configuration > One-stop shop: the threshold of the year, the VAT of a period by country
 * and its CSV file, the warning of the home page, and the regime in the store settings.
 */
final class OneStopShopScreenTest extends WebIntegrationTestCase
{
    private const string PAGE = '/admin/configuration/one-stop-shop';

    private ?AdminSessionInjector $injector = null;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!class_exists(OneStopShopLedger::class)) {
            self::markTestSkipped('The core of this checkout predates the one-stop shop.');
        }

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->signIn($this->factory->admin());

        ConfigQuery::write('store_country', (string) $this->countryOf('FR')->getId());
        ConfigQuery::write(VatRegime::CONFIG_KEY, VatRegime::NATIONAL->value);
        ConfigQuery::write(OneStopShopThreshold::CONFIG_KEY, '100');
        // The sales of the year are kept in cache.app, which outlives the rollback of a test.
        $this->forgetTheSalesOfTheYear();
    }

    protected function tearDown(): void
    {
        if (null !== $this->injector) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
            $this->forgetTheSalesOfTheYear();
        }

        ConfigQuery::resetCache();
        parent::tearDown();
    }

    public function testTheScreenGivesTheSalesOfThePeriodByCountryAndTheThresholdOfTheYear(): void
    {
        $this->line($this->invoicedOrder('DE'), 150.0, '19', 'DE');

        $crawler = $this->client->request('GET', self::PAGE, $this->thisYear());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('crossed', $crawler->filter('[data-testid="one-stop-shop-threshold"]')->attr('data-state'));
        self::assertStringContainsString('150', $crawler->filter('[data-testid="one-stop-shop-sales"]')->text());
        $row = $crawler->filter('[data-testid="datatable-one-stop-shop-table"] tbody tr')->reduce(static fn ($row): bool => str_contains($row->text(), 'DE'));
        self::assertCount(1, $row);
        self::assertStringContainsString('19 %', $row->text());
        self::assertStringContainsString('28', $row->text(), 'The VAT of 150.00 at 19%: 28.50.');
        // The totals sit in the columns of the amounts they add up.
        self::assertCount(2, $crawler->filter('[data-testid="datatable-one-stop-shop-footer"]'));
        self::assertStringContainsString('150', $crawler->filter('[data-testid="datatable-one-stop-shop-footer-taxable"]')->first()->text());
        self::assertStringContainsString('28', $crawler->filter('[data-testid="datatable-one-stop-shop-footer-tax"]')->first()->text());
    }

    public function testThePeriodFallsBackOnTheLastWholeQuarterWhenItCannotBeRead(): void
    {
        $crawler = $this->client->request('GET', self::PAGE, ['from' => '2031-02-30', 'to' => 'tomorrow']);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $start = (new \DateTimeImmutable('first day of this month'))->setDate((int) date('Y'), intdiv((int) date('n') - 1, 3) * 3 + 1, 1)->modify('-3 months');
        self::assertSame($start->format('Y-m-d'), $crawler->filter('#oss-from')->attr('value'));
        self::assertSame($start->modify('+3 months -1 day')->format('Y-m-d'), $crawler->filter('#oss-to')->attr('value'));
    }

    public function testTheFileGivesTheRowsOfTheScreen(): void
    {
        $this->line($this->invoicedOrder('DE'), 150.0, '19', 'DE');

        $this->client->request('GET', self::PAGE.'/export', $this->thisYear());
        $response = $this->client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        $lines = explode("\n", trim((string) $this->client->getInternalResponse()->getContent()));
        self::assertSame('scope,country,rate,taxable_amount,tax_amount,invoices,credit_notes,reconstituted', $lines[0]);
        self::assertContains('other_member_state,DE,19.00,150.00,28.50,1,0,0', $lines);
    }

    public function testTheHomePageWarnsOnlyOnceTheThresholdIsApproachedAndUntilTheShopIsUnderTheOneStopShop(): void
    {
        $this->line($this->invoicedOrder('DE'), 150.0, '19', 'DE');

        $crawler = $this->client->request('GET', '/admin');
        self::assertSame('crossed', $crawler->filter('[data-testid="one-stop-shop-notice"]')->attr('data-state'));

        ConfigQuery::write(OneStopShopThreshold::CONFIG_KEY, '1000');
        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('[data-testid="one-stop-shop-notice"]'), '150.00 of 1000.00 is below the threshold.');

        ConfigQuery::write(OneStopShopThreshold::CONFIG_KEY, '100');
        ConfigQuery::write(VatRegime::CONFIG_KEY, VatRegime::ONE_STOP_SHOP->value);
        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('[data-testid="one-stop-shop-notice"]'), 'Already under the one-stop shop: nothing to warn about.');
    }

    public function testAThresholdCrossedLastYearIsStillSaidCrossed(): void
    {
        $lastYear = (int) date('Y') - 1;
        $order = $this->invoicedOrder('DE');
        $order->setInvoiceDate(new \DateTime($lastYear.'-11-15 10:00:00'))->save();
        $this->line($order, 150.0, '19', 'DE');

        $crawler = $this->client->request('GET', self::PAGE);
        self::assertSame('crossed', $crawler->filter('[data-testid="one-stop-shop-threshold"]')->attr('data-state'));
        self::assertStringContainsString('150', $crawler->filter('[data-testid="one-stop-shop-last-year"]')->text());

        $crawler = $this->client->request('GET', '/admin');
        self::assertStringContainsString((string) $lastYear, $crawler->filter('[data-testid="one-stop-shop-notice"]')->text());
    }

    public function testAChangeOfOrderStatusMakesTheHomePageReadTheSalesAgain(): void
    {
        ConfigQuery::write(OneStopShopThreshold::CONFIG_KEY, '200');
        $this->line($this->invoicedOrder('DE'), 150.0, '19', 'DE');
        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('[data-testid="one-stop-shop-notice"]'), '150.00 of 200.00 is below 80%.');

        $order = $this->invoicedOrder('BE');
        $this->line($order, 20.0, '21', 'BE');
        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('[data-testid="one-stop-shop-notice"]'), 'The sales of the year are kept a few minutes.');

        $this->getService(EventDispatcherInterface::class)->dispatch(
            (new OrderEvent($order))->setStatus((int) OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_PROCESSING)->getId()),
            TheliaEvents::ORDER_UPDATE_STATUS,
        );

        $crawler = $this->client->request('GET', '/admin');
        self::assertSame('approaching', $crawler->filter('[data-testid="one-stop-shop-notice"]')->attr('data-state'), '170.00 of 200.00, read again.');
    }

    public function testAnAdministratorWithoutTheTaxPermissionIsRefusedTheScreenTheFileAndTheWarning(): void
    {
        $this->line($this->invoicedOrder('DE'), 150.0, '19', 'DE');
        // The home page asks for its own resource: the administrator may see it, not the taxes.
        $this->signIn($this->factory->restrictedAdmin([AdminResources::ORDER => [AccessManager::VIEW], 'admin.home' => [AccessManager::VIEW]]));

        $this->client->request('GET', self::PAGE);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', self::PAGE.'/export');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $crawler = $this->client->request('GET', '/admin');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('div[data-testid="dashboard"]'));
        self::assertCount(0, $crawler->filter('[data-testid="one-stop-shop-notice"]'));
    }

    public function testASalesRepresentativeIsNotGivenTheSalesOfTheWholeShop(): void
    {
        $this->line($this->invoicedOrder('DE'), 150.0, '19', 'DE');
        $rights = [AdminResources::TAX => [AccessManager::VIEW], AdminResources::CONFIG => [AccessManager::VIEW], 'admin.home' => [AccessManager::VIEW]];

        $admin = $this->factory->restrictedAdmin($rights);
        $this->signIn($admin);
        $this->client->request('GET', self::PAGE);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'An administrator who is not a representative reads it.');

        $rep = $this->factory->restrictedAdmin($rights);
        $this->getService(SalesRepPortfolioService::class)->markSalesRep((int) $rep->getId(), true);
        $rep->setIsSalesRep(1);
        $this->getService(PortfolioResolver::class)->reset();
        $this->signIn($rep);

        foreach ([self::PAGE, self::PAGE.'/export'] as $url) {
            $this->client->request('GET', $url, $this->thisYear());
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $url);
        }

        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('[data-testid="one-stop-shop-notice"]'));
        $crawler = $this->client->request('GET', '/admin/configuration');
        self::assertCount(0, $crawler->filter('a[href*="one-stop-shop"]'), 'No entry leads to a screen that does not exist.');
    }

    public function testUnderTheOneStopShopATaxRuleThatLeavesAMemberStateUntaxedIsNamed(): void
    {
        $crawler = $this->client->request('GET', self::PAGE);
        self::assertCount(0, $crawler->filter('[data-testid="one-stop-shop-uncovered"]'), 'Under the national regime, the rules are not checked.');

        ConfigQuery::write(VatRegime::CONFIG_KEY, VatRegime::ONE_STOP_SHOP->value);
        $crawler = $this->client->request('GET', self::PAGE);

        // The rules of the demonstration shop tax France alone.
        self::assertStringContainsString('DE', $crawler->filter('[data-testid="one-stop-shop-uncovered"]')->text(''));
        self::assertStringNotContainsString('FR', $crawler->filter('[data-testid="one-stop-shop-uncovered"] li')->first()->text(''), 'The shop country is not another member state.');
    }

    public function testTheRegimeAndTheThresholdAreSavedFromTheStoreSettings(): void
    {
        $this->submitStore(VatRegime::ONE_STOP_SHOP->value, '12500', (string) $this->countryOf('FR')->getId());

        self::assertSame(302, $this->client->getResponse()->getStatusCode(), 'A 400 means the form was rejected.');
        self::assertSame('one_stop_shop', $this->storedValue(VatRegime::CONFIG_KEY));
        self::assertSame('12500', $this->storedValue(OneStopShopThreshold::CONFIG_KEY));
    }

    public function testTheOneStopShopIsRefusedToAShopOutsideTheUnion(): void
    {
        $this->submitStore(VatRegime::ONE_STOP_SHOP->value, '10000', (string) $this->countryOf('CH')->getId());

        self::assertNotSame(302, $this->client->getResponse()->getStatusCode());
        self::assertSame('national', $this->storedValue(VatRegime::CONFIG_KEY));
        // The refusal sits under the regime, not only in the banner at the top of the page.
        $regime = (new Crawler((string) $this->client->getResponse()->getContent()))->filter('select[data-testid="store-vat-regime"]');
        self::assertStringContainsString('is-invalid', (string) $regime->attr('class'));
        self::assertStringContainsString('European Union', $regime->ancestors()->first()->filter('.invalid-feedback')->text());
    }

    private function forgetTheSalesOfTheYear(): void
    {
        $this->getService('cache.app')->delete('bo_one_stop_shop_sales_'.date('Y'));
        $this->getService('cache.app')->delete('bo_one_stop_shop_sales_'.((int) date('Y') - 1));
    }

    private function signIn(Admin $admin): void
    {
        $admin->eraseCredentials();
        $this->injector?->setAdmin($admin);
    }

    /**
     * @return array{from: string, to: string}
     */
    private function thisYear(): array
    {
        return ['from' => date('Y').'-01-01', 'to' => date('Y').'-12-31'];
    }

    private function invoicedOrder(string $country): Order
    {
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $order
            ->setCurrencyId((int) CurrencyQuery::create()->findOneByByDefault(1)->getId())
            ->setInvoiceRef('OSS-'.$order->getId())
            ->setInvoiceDate(new \DateTime('today 00:00:01'))
            ->setTaxCountry($country)
            ->save();

        foreach ([$order->getDeliveryOrderAddressId(), $order->getInvoiceOrderAddressId()] as $addressId) {
            OrderAddressQuery::create()->findPk($addressId)->setCountryId($this->countryOf($country)->getId())->save();
        }

        return $order;
    }

    private function line(Order $order, float $unitPrice, string $rate, string $country): void
    {
        $line = (new OrderProduct())
            ->setOrderId($order->getId())
            ->setProductRef('REF-'.uniqid())
            ->setProductSaleElementsRef('PSE-'.uniqid())
            ->setProductSaleElementsId(0)
            ->setTitle('Line')
            ->setQuantity(1)
            ->setPrice((string) $unitPrice)
            ->setPromoPrice((string) $unitPrice)
            ->setWasNew(0)
            ->setWasInPromo(0);
        $line->save();

        $unitTax = (string) round($unitPrice * (float) $rate / 100, 2);
        (new OrderProductTax())
            ->setOrderProductId($line->getId())
            ->setTitle('VAT')
            ->setAmount($unitTax)
            ->setPromoAmount($unitTax)
            ->setTaxRate($rate)
            ->setTaxCountry($country)
            ->save();
    }

    private function submitStore(string $regime, string $threshold, string $countryId): void
    {
        $crawler = $this->client->request('GET', '/admin/configuration/store');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $form = $crawler->filter('[data-testid="config-store-save-stay"]')->form([
            'thelia_configuration_store[store_name]' => 'Test Store',
            'thelia_configuration_store[store_email]' => 'store@test.com',
            'thelia_configuration_store[store_notification_emails]' => 'store@test.com',
            'thelia_configuration_store[store_address1]' => '1 Main Street',
            'thelia_configuration_store[store_zipcode]' => '75001',
            'thelia_configuration_store[store_city]' => 'Paris',
            'thelia_configuration_store[vat_regime]' => $regime,
            'thelia_configuration_store[oss_threshold]' => $threshold,
        ]);
        $form->disableValidation();
        $form->setValues(['thelia_configuration_store[store_country]' => $countryId]);

        $this->client->submit($form);
    }

    private function storedValue(string $name): ?string
    {
        ConfigQuery::resetCache();

        return ConfigQuery::create()->findOneByName($name)?->getValue();
    }

    private function countryOf(string $isoAlpha2): Country
    {
        return CountryQuery::create()->findOneByIsoalpha2($isoAlpha2)
            ?? throw new \RuntimeException(\sprintf('The country %s is not seeded.', $isoAlpha2));
    }
}
