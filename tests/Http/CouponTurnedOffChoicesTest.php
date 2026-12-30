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
use Thelia\Condition\Implementation\AbstractMatchCountries;
use Thelia\Condition\Implementation\MatchDeliveryModules;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\CouponModule;
use Thelia\Model\CouponModuleQuery;
use Thelia\Model\Map\CountryTableMap;
use Thelia\Model\Map\ModuleTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * A coupon keeps the carriers and countries it names while they are turned off: an empty list
 * means every carrier, and a list saved without them would say so.
 */
final class CouponTurnedOffChoicesTest extends WebIntegrationTestCase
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
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testSavingACouponWhoseCarrierIsTurnedOffKeepsTheRestriction(): void
    {
        $carrier = ModuleQuery::create()->filterByType(BaseModule::DELIVERY_MODULE_TYPE)->findOne();
        $coupon = $this->factory->coupon();
        $coupon->setIsRemovingPostage(true)->save($this->getPropelConnection());
        (new CouponModule())->setCouponId($coupon->getId())->setModuleId($carrier->getId())->save($this->getPropelConnection());
        $this->turnOff((int) $carrier->getId());

        $page = $this->client->request('GET', '/admin/coupon/update/'.$coupon->getId());
        $this->client->submit($page->filter('[data-testid="coupon-edit-form"]')->form());
        self::assertTrue($this->client->getResponse()->isRedirect());

        self::assertSame(
            [(int) $carrier->getId()],
            array_map('intval', CouponModuleQuery::create()->filterByCouponId($coupon->getId())->select('ModuleId')->find()->getData()),
        );
    }

    public function testAConditionKeepsOfferingACarrierTurnedOff(): void
    {
        $carrier = ModuleQuery::create()->filterByType(BaseModule::DELIVERY_MODULE_TYPE)->findOne();
        $couponId = $this->couponWithCondition('thelia.condition.match_delivery_modules', MatchDeliveryModules::MODULES_LIST, (int) $carrier->getId());
        $this->turnOff((int) $carrier->getId());

        $this->assertStillSelected($couponId, (int) $carrier->getId());
    }

    public function testAConditionKeepsOfferingACountryTheShopHidesNow(): void
    {
        $country = CountryQuery::create()->findOneByVisible(1);
        $couponId = $this->couponWithCondition('thelia.condition.match_billing_countries', AbstractMatchCountries::COUNTRIES_LIST, (int) $country->getId());
        $this->getPropelConnection()->exec('UPDATE country SET visible = 0 WHERE id = '.(int) $country->getId());
        CountryTableMap::clearInstancePool();

        $this->assertStillSelected($couponId, (int) $country->getId());
    }

    private function turnOff(int $moduleId): void
    {
        $this->getPropelConnection()->exec('UPDATE module SET activate = 0 WHERE id = '.$moduleId);
        ModuleTableMap::clearInstancePool();
    }

    private function couponWithCondition(string $serviceId, string $field, int $id): int
    {
        $coupon = $this->factory->coupon();
        $html = (string) $this->client->request('GET', '/admin/coupon')->html();
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches));
        $this->client->request('POST', '/admin/coupon/'.$coupon->getId().'/condition/save', [
            'categoryCondition' => $serviceId,
            $field => ['operator' => 'in', 'value' => [(string) $id]],
            '_token' => $matches[1],
        ]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return (int) $coupon->getId();
    }

    private function assertStillSelected(int $couponId, int $id): void
    {
        $inputs = $this->client->request('GET', '/admin/coupon/draw/update/conditionInputs/'.$couponId.'/0');

        self::assertCount(1, $inputs->filter('option[value="'.$id.'"][selected]'), 'The choice stays in the list, selected, so a save sends it back.');
    }
}
