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

use BackOfficeDefaultTwigBundle\Tests\Support\Coupon\ModuleAmountCondition;
use BackOfficeDefaultTwigBundle\Tests\Support\Coupon\NoteCondition;
use BackOfficeDefaultTwigBundle\Tests\Support\Coupon\PlainAmountCondition;
use BackOfficeDefaultTwigBundle\Tests\Support\Coupon\TwoFieldsCouponType;
use BackOfficeDefaultTwigBundle\Tests\Support\Kernel\CouponModuleKernel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Condition\ConditionFactory;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Coupon;
use Thelia\Model\CouponQuery;
use Thelia\Model\LangQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;
use Thelia\Tools\TokenProvider;

/**
 * A module declares a coupon type and coupon conditions with their fields: the screen draws them,
 * saves them and reads them back.
 */
final class CouponModuleWiringTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    protected static function getKernelClass(): string
    {
        return CouponModuleKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped(
                'The Twig back-office is not the active admin template of the test shop: its routes are not registered.',
            );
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
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheTwoFieldsOfAModuleTypeAreDrawnSavedAndReadBack(): void
    {
        $this->client->request('GET', '/admin/coupon/draw/inputs/'.TwoFieldsCouponType::SERVICE_ID);
        $drawn = (string) json_decode((string) $this->client->getResponse()->getContent(), true)[0];
        self::assertStringContainsString('name="coupon_specific[label]"', $drawn);
        self::assertStringContainsString('name="coupon_specific[bonus]"', $drawn);
        self::assertStringNotContainsString('coupon_specific[amount]', $drawn);

        $coupon = $this->createCoupon('MODULETYPE', ['label' => 'First label', 'bonus' => '7']);
        $this->assertFieldsReadBack($coupon, 'First label', '7');

        $this->save('/admin/coupon/update/'.$coupon->getId(), 'MODULETYPE', ['label' => 'Second label', 'bonus' => '9']);
        $this->assertFieldsReadBack($coupon, 'Second label', '9');
    }

    public function testAModuleConditionIsSavedThenEditedInPlace(): void
    {
        $coupon = $this->createCoupon('MODULENOTE', ['label' => 'Note', 'bonus' => '1']);
        $before = \count($this->conditionsOf($coupon));

        $this->saveCondition($coupon, NoteCondition::SERVICE_ID, ['note' => ['operator' => '==', 'value' => 'first note']]);
        self::assertCount($before + 1, $this->conditionsOf($coupon));
        self::assertStringContainsString('value="first note"', $this->editedCondition($coupon, $before));

        $this->saveCondition($coupon, NoteCondition::SERVICE_ID, ['note' => ['operator' => '==', 'value' => 'second note'], 'conditionIndex' => (string) $before]);
        self::assertCount($before + 1, $this->conditionsOf($coupon), 'The edit replaces the condition.');
        $edited = $this->editedCondition($coupon, $before);
        self::assertStringContainsString('value="second note"', $edited);
        self::assertStringContainsString('name="conditionIndex" type="hidden" value="'.$before.'"', $edited);
        self::assertStringContainsString('name="conditionServiceId" type="hidden" value="'.NoteCondition::SERVICE_ID.'"', $edited);
    }

    public function testAConditionExtendingACoreOneGetsTheFieldsOfTheModuleWhenItHasSome(): void
    {
        $this->client->request('GET', '/admin/coupon/draw/read/conditionInputs/'.ModuleAmountCondition::SERVICE_ID);
        $withFragment = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-module-fragment="'.ModuleAmountCondition::SERVICE_ID.'"', $withFragment);
        self::assertStringNotContainsString('name="price[value]"', $withFragment);

        $this->client->request('GET', '/admin/coupon/draw/read/conditionInputs/'.PlainAmountCondition::SERVICE_ID);
        $withoutFragment = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('name="price[value]"', $withoutFragment, 'Without fields of its own it keeps those of the condition it extends.');

        $this->client->request('GET', '/admin/coupon/draw/read/conditionInputs/thelia.condition.match_for_total_amount');
        self::assertStringContainsString('name="price[value]"', (string) $this->client->getResponse()->getContent());
    }

    /** @param array<string, string> $fields */
    private function createCoupon(string $code, array $fields): Coupon
    {
        $this->save('/admin/coupon/create', $code, $fields);

        $coupon = CouponQuery::create()->findOneByCode($code);
        self::assertNotNull($coupon);

        return $coupon;
    }

    /** @param array<string, string> $fields */
    private function save(string $url, string $code, array $fields): void
    {
        $format = LangQuery::create()->findOneByByDefault(1)?->getDatetimeFormat() ?? 'Y-m-d H:i:s';

        $this->client->request('POST', $url, [
            '_token' => $this->getService(TokenProvider::class)->assignToken(),
            'locale' => 'en_US',
            'trigger_mode' => 'code',
            'code' => $code,
            'title' => 'Module coupon',
            'type' => TwoFieldsCouponType::SERVICE_ID,
            'coupon_specific' => $fields,
            'isEnabled' => '1',
            'maxUsage' => '10',
            'expirationDate' => (new \DateTime('+3 months'))->format($format),
        ]);

        $response = $this->client->getResponse();
        self::assertTrue($response->isRedirect(), (string) mb_substr(strip_tags((string) $response->getContent()), 0, 2000));
    }

    private function assertFieldsReadBack(Coupon $coupon, string $label, string $bonus): void
    {
        $this->client->request('GET', '/admin/coupon/update/'.$coupon->getId());
        $page = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('name="coupon_specific[label]" value="'.$label.'"', $page);
        self::assertStringContainsString('name="coupon_specific[bonus]" value="'.$bonus.'"', $page);
    }

    /** @param array<string, mixed> $fields */
    private function saveCondition(Coupon $coupon, string $serviceId, array $fields): void
    {
        $this->client->request('POST', '/admin/coupon/'.$coupon->getId().'/condition/save', [
            '_token' => $this->getService(TokenProvider::class)->assignToken(),
            'categoryCondition' => $serviceId,
        ] + $fields);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) mb_substr((string) $this->client->getResponse()->getContent(), 0, 2000));
    }

    private function editedCondition(Coupon $coupon, int $index): string
    {
        $this->client->request('GET', '/admin/coupon/draw/update/conditionInputs/'.$coupon->getId().'/'.$index);

        return (string) $this->client->getResponse()->getContent();
    }

    /** @return iterable<mixed> */
    private function conditionsOf(Coupon $coupon): iterable
    {
        $coupon->reload();

        return $this->getService(ConditionFactory::class)->unserializeConditionCollection((string) $coupon->getSerializedConditions());
    }
}
