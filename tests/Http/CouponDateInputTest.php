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

use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CouponQuery;
use Thelia\Model\LangQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The dates of the coupon form: a date the merchant typed and the shop cannot read is
 * refused with a message, never replaced by another one.
 */
final class CouponDateInputTest extends WebIntegrationTestCase
{
    private const CREATE_URL = '/admin/coupon/create';

    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        Propel::disableInstancePooling();

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        Propel::enableInstancePooling();

        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testAnExpirationDateTheShopCannotReadIsRefusedWithAMessageAndNothingIsSaved(): void
    {
        $format = $this->dateFormat();
        $unreadable = $format === 'Y-m-d H:i:s' ? '31/12/2026' : '2026-12-31';

        $response = $this->submit('B1DATEEXP', ['expirationDate' => $unreadable, 'startDate' => '']);

        self::assertNull(CouponQuery::create()->findOneByCode('B1DATEEXP'), 'The coupon is not created.');
        self::assertSame(200, $response->getStatusCode(), 'The form is shown again.');
        self::assertStringContainsString('alert-danger', (string) $response->getContent());
        self::assertStringContainsString('expiration date', (string) $response->getContent());
        self::assertStringContainsString('value="'.$unreadable.'"', (string) $response->getContent(), 'What the merchant typed is given back.');
    }

    public function testAStartDateTheShopCannotReadIsRefusedWithAMessageAndNothingIsSaved(): void
    {
        $format = $this->dateFormat();
        $unreadable = $format === 'Y-m-d H:i:s' ? '31/12/2026' : '2026-12-31';
        $readable = (new \DateTime('+1 month'))->format($format);

        $response = $this->submit('B1DATESTART', ['expirationDate' => $readable, 'startDate' => $unreadable]);

        self::assertNull(CouponQuery::create()->findOneByCode('B1DATESTART'), 'The coupon is not created.');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('start date', (string) $response->getContent());
    }

    public function testADayThatIsNotOnTheCalendarIsRefused(): void
    {
        // Every part is written by its own letter, so that 31 February can be written in any format.
        $impossible = strtr($this->dateFormat(), ['Y' => (string) ((int) date('Y') + 1), 'm' => '02', 'd' => '31', 'H' => '10', 'i' => '00', 's' => '00']);

        $response = $this->submit('B1DATEFEB', ['expirationDate' => $impossible, 'startDate' => '']);

        self::assertNull(CouponQuery::create()->findOneByCode('B1DATEFEB'), 'The coupon is not created.');
        self::assertStringContainsString('alert-danger', (string) $response->getContent());
    }

    public function testReadableDatesAreStillSaved(): void
    {
        $format = $this->dateFormat();
        $expiration = new \DateTime('+3 months');
        $start = new \DateTime('+1 day');

        $response = $this->submit('B1DATEOK', [
            'expirationDate' => $expiration->format($format),
            'startDate' => $start->format($format),
        ]);

        self::assertTrue($response->isRedirect(), 'The coupon is saved and the merchant goes back to the list. '.(preg_match('/alert-danger[^>]*>([^<]*)/', (string) $response->getContent(), $m) ? $m[1] : ''));
        $coupon = CouponQuery::create()->findOneByCode('B1DATEOK');
        self::assertNotNull($coupon);
        self::assertSame($expiration->format('Y-m-d'), $coupon->getExpirationDate('Y-m-d'));
        self::assertSame($start->format('Y-m-d'), $coupon->getStartDate('Y-m-d'));
    }

    /**
     * @param array<string, string> $dates
     */
    private function submit(string $code, array $dates): \Symfony\Component\HttpFoundation\Response
    {
        $crawler = $this->client->request('GET', self::CREATE_URL);
        $token = $crawler->filter('input[name="_token"]');
        self::assertGreaterThan(0, $token->count(), 'The coupon form carries its token.');

        $this->client->request('POST', self::CREATE_URL, [
            '_token' => (string) $token->attr('value'),
            'locale' => 'en_US',
            'trigger_mode' => 'code',
            'code' => $code,
            'title' => 'Date test',
            'type' => 'thelia.coupon.type.remove_x_amount',
            'coupon_specific' => ['amount' => '5'],
            'isEnabled' => '1',
            'maxUsage' => '10',
        ] + $dates);

        return $this->client->getResponse();
    }

    private function dateFormat(): string
    {
        return LangQuery::create()->findOneByByDefault(1)?->getDatetimeFormat() ?? 'Y-m-d H:i:s';
    }
}
