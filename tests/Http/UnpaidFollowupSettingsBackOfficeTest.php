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

use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Propel;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupSettings;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderHistoryQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The screen of the unpaid order follow-up: what it shows of the stored settings, what it
 * writes, and what it refuses.
 */
final class UnpaidFollowupSettingsBackOfficeTest extends WebIntegrationTestCase
{
    private const URL = '/admin/configuration/unpaid-followup';

    private const FORM = 'thelia_unpaid_followup_settings';

    private const MESSAGE = 'order_unpaid_reminder';

    private const STORED = '[{"delay_hours":48,"type":"reminder","message":"order_unpaid_reminder"}]';

    private const ROWS = '[data-bo-unpaid-followup-target="list"] [data-testid="unpaid-followup-step"]';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        ConfigQuery::resetCache();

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

        ConfigQuery::resetCache();
    }

    public function testTheStepsAreSavedInHoursSortedByDelay(): void
    {
        $this->store('', '');
        $module = (string) ModuleQuery::create()->filterByType(BaseModule::PAYMENT_MODULE_TYPE)->findOne()?->getCode();

        $this->submit([['3', 'days'], ['36', 'hours'], ['1', 'days']], ['7', 'days'], [$module]);

        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertSame(
            '[{"delay_hours":24,"type":"reminder","message":"order_unpaid_reminder"},{"delay_hours":36,"type":"reminder","message":"order_unpaid_reminder"},{"delay_hours":72,"type":"reminder","message":"order_unpaid_reminder"},{"delay_hours":168,"type":"cancel"}]',
            $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY),
        );
        self::assertSame($module, $this->stored(UnpaidFollowupSettings::EXCLUDED_PAYMENT_MODULES_CONFIG_KEY));
        self::assertSame([$module], $this->client->request('GET', self::URL)->filter('input[name="'.self::FORM.'[excluded_modules][]"][checked]')->extract(['value']));
        self::assertSame(1, $this->client->request('GET', '/admin/configuration')->filter('[data-testid="configuration-link-admin.unpaid-followup-settings.default"]')->count());
    }

    public function testStoredHoursAreShownInDaysWhenTheyMakeWholeOnes(): void
    {
        $stored = '[{"delay_hours":36,"type":"reminder","message":"order_unpaid_reminder"},{"delay_hours":48,"type":"reminder","message":"order_unpaid_reminder"},{"delay_hours":168,"type":"cancel"}]';
        $this->store($stored, '');

        $crawler = $this->client->request('GET', self::URL);

        self::assertSame([['36', 'hours'], ['2', 'days']], $this->shownReminders($crawler));
        self::assertSame(['7', 'days'], $this->shownCancellation($crawler));
        self::assertCount(1, $crawler->filter($this->field('cancel_enabled').'[checked]'));
        $this->client->submit($crawler->filter('[data-testid="unpaid-followup-form"]')->form());
        self::assertSame($stored, $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));
    }

    public function testTheLongestDelayIsAccepted(): void
    {
        $this->store('', '');

        $this->submit([['8759', 'hours']], ['365', 'days'], []);

        self::assertSame(
            '[{"delay_hours":8759,"type":"reminder","message":"order_unpaid_reminder"},{"delay_hours":8760,"type":"cancel"}]',
            $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY),
        );
    }

    /**
     * @return iterable<string, array{list<array{string, string}>, ?array{string, string}, string}>
     */
    public static function refusedSteps(): iterable
    {
        $tooLong = 'the delay is a whole number, from 1 hour to 8760 hours (365 days).';
        $last = 'Cancellation: it comes after the last reminder, not before it nor at the same time.';

        yield 'a reminder after the cancellation' => [[['3', 'days']], ['1', 'days'], $last];
        yield 'a reminder with the cancellation' => [[['1', 'days']], ['24', 'hours'], $last];
        yield 'one delay written twice' => [[['1', 'days'], ['24', 'hours']], null, 'Reminder 2: another reminder already has this delay.'];
        yield 'a reminder whose delay was cleared' => [[['1', 'days'], ['', 'days']], null, 'Reminder 2: '.$tooLong];
        yield 'a zero delay' => [[['0', 'days']], null, 'Reminder 1: '.$tooLong];
        yield 'a negative delay' => [[['1', 'days'], ['-5', 'hours']], null, 'Reminder 2: '.$tooLong];
        yield 'more than a year in hours' => [[['8761', 'hours']], null, 'Reminder 1: '.$tooLong];
        yield 'more than a year in days' => [[['366', 'days']], null, 'Reminder 1: '.$tooLong];
        yield 'a fraction' => [[['1.5', 'days']], null, 'Reminder 1: '.$tooLong];
        yield 'a cancellation without a delay' => [[['1', 'days']], ['', 'days'], 'Cancellation: '.$tooLong];
        yield 'a cancellation of more than a year' => [[], ['9000', 'hours'], 'Cancellation: '.$tooLong];
    }

    /**
     * @param list<array{string, string}> $reminders
     * @param ?array{string, string}      $cancellation
     */
    #[DataProvider('refusedSteps')]
    public function testRefusedStepsAreShownAgainAndNothingIsWritten(array $reminders, ?array $cancellation, string $refusal): void
    {
        $this->store(self::STORED, 'Stored');

        $crawler = $this->submit($reminders, $cancellation, []);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString($refusal, $crawler->filter('[data-testid="unpaid-followup-errors"]')->text());
        self::assertSame(1, substr_count($crawler->text(), $refusal), 'said once');
        self::assertSame($reminders, $this->shownReminders($crawler));
        if (null !== $cancellation) {
            self::assertSame($cancellation, $this->shownCancellation($crawler));
        }
        self::assertSame(self::STORED, $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));
        self::assertSame('Stored', $this->stored(UnpaidFollowupSettings::EXCLUDED_PAYMENT_MODULES_CONFIG_KEY));
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function forgedChoices(): iterable
    {
        yield 'an e-mail the shop does not have' => [0, 'message', 'Reminder 1: choose an existing e-mail.'];
        yield 'a unit that does not exist' => [0, 'unit', 'Reminder 1: choose days or hours.'];
        yield 'an e-mail deleted before its reminder was added' => [1, 'message', 'Reminder 2: choose an existing e-mail.'];
        yield 'a unit that does not exist on an added reminder' => [1, 'unit', 'Reminder 2: choose days or hours.'];
    }

    #[DataProvider('forgedChoices')]
    public function testAForgedChoiceIsRefused(int $line, string $field, string $refusal): void
    {
        $this->store(self::STORED, '');
        $form = $this->client->request('GET', self::URL)->filter('[data-testid="unpaid-followup-form"]')->form();
        $values = $form->getPhpValues();
        $values[self::FORM]['reminders'][1] = ['message' => self::MESSAGE, 'delay' => '5', 'unit' => 'days'];
        $values[self::FORM]['reminders'][$line][$field] = 'forged';

        $crawler = $this->client->request('POST', $form->getUri(), $values);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame(1, substr_count($crawler->text(), $refusal));
        self::assertSame(self::STORED, $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));
    }

    public function testTheSpareLineLeftEmptyIsNotAReminder(): void
    {
        $this->store(self::STORED, '');
        $form = $this->client->request('GET', self::URL)->filter('[data-testid="unpaid-followup-form"]')->form();
        $values = $form->getPhpValues();
        $values[self::FORM]['reminders'][1] = ['message' => '', 'delay' => '', 'unit' => 'days'];

        $this->client->request('POST', $form->getUri(), $values);

        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertSame(self::STORED, $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));
    }

    public function testARefusedFieldIsTiedToItsRefusal(): void
    {
        $this->store('', '');

        $crawler = $this->submit([['1', 'days'], ['x', 'days']], ['y', 'days'], []);

        foreach (['[name="'.self::FORM.'[reminders][1][delay]"]' => 'Reminder 2: ', $this->field('cancel_delay') => 'Cancellation: '] as $field => $refusal) {
            $shown = $crawler->filter($field);
            self::assertSame('true', $shown->attr('aria-invalid'));
            self::assertStringStartsWith($refusal, trim($crawler->filter('#'.$shown->attr('aria-describedby'))->text()));
        }
        self::assertCount(2, $crawler->filter('[aria-invalid]'));
    }

    public function testAnUntickedCancellationCancelsNothing(): void
    {
        $this->store('[{"delay_hours":168,"type":"cancel"}]', '');
        $form = $this->client->request('GET', self::URL)->filter('[data-testid="unpaid-followup-form"]')->form();
        $values = $form->getPhpValues();
        unset($values[self::FORM]['cancel_enabled']);
        $values[self::FORM]['cancel_delay'] = 'ignored';
        $values[self::FORM]['reminders'] = [['message' => self::MESSAGE, 'delay' => '1', 'unit' => 'days']];

        $this->client->request('POST', $form->getUri(), $values);

        self::assertSame('[{"delay_hours":24,"type":"reminder","message":"order_unpaid_reminder"}]', $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));
    }

    public function testRemovingEveryReminderTurnsTheFollowUpOff(): void
    {
        $this->store(self::STORED, '');

        $this->submit([], null, []);

        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertSame('', $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));
        $crawler = $this->client->followRedirect();
        self::assertSame('off', $crawler->filter('[data-testid="unpaid-followup-state"]')->attr('data-state'));
        self::assertCount(0, $crawler->filter('[data-testid="unpaid-followup-next-run"]'));
    }

    public function testAShopWithoutASettingIsProposedNothingButASevenDayCancellationUnticked(): void
    {
        $this->store('', '');

        $crawler = $this->client->request('GET', self::URL);

        self::assertCount(0, $crawler->filter(self::ROWS));
        self::assertCount(0, $crawler->filter($this->field('cancel_enabled').'[checked]'));
        self::assertSame(['7', 'days'], $this->shownCancellation($crawler));
        self::assertCount(1, $crawler->filter('[data-testid="unpaid-followup-old-orders"]'));
    }

    public function testASpareLineStandsForTheMissingScript(): void
    {
        $this->store(self::STORED, '');

        $this->client->request('GET', self::URL);
        preg_match('#<noscript>(.*?)</noscript>\s*<template#s', (string) $this->client->getResponse()->getContent(), $spare);

        self::assertStringContainsString('name="'.self::FORM.'[reminders][1][delay]"', $spare[1] ?? '');
        self::assertStringContainsString('aria-label="Reminder 2"', $spare[1] ?? '');
        self::assertStringNotContainsString('__n', $spare[1] ?? '__n');
        self::assertStringNotContainsString('value="'.self::MESSAGE.'" selected', $spare[1] ?? '');
    }

    public function testTheTimelineFollowsTheDelays(): void
    {
        $this->store('[{"delay_hours":24,"type":"reminder","message":"order_unpaid_reminder"},{"delay_hours":36,"type":"reminder","message":"order_unpaid_reminder"},{"delay_hours":168,"type":"cancel"}]', '');

        $crawler = $this->client->request('GET', self::URL);

        self::assertSame(['Order placed', '1 day: e-mail', '36 hours: e-mail', '7 days: cancellation'], $this->timeline($crawler));
        self::assertSame('active', $crawler->filter('[data-testid="unpaid-followup-state"]')->attr('data-state'));

        $crawler = $this->submit([['3', 'days'], ['3', 'days'], ['1', 'hours']], null, []);

        self::assertSame(['Order placed', '1 hour: e-mail', '3 days: e-mail', '3 days: e-mail'], $this->timeline($crawler));
    }

    public function testTheNextRunIsAnnouncedWithoutTouchingAnyOrder(): void
    {
        // Nothing but the orders below is old enough for any step.
        Propel::getConnection()->exec('UPDATE `order` SET created_at = NOW()');
        $orders = [$this->orderPlacedHoursAgo(30), $this->orderPlacedHoursAgo(40), $this->orderPlacedHoursAgo(200)];
        $statuses = array_map(static fn (Order $order): int => (int) $order->getStatusId(), $orders);
        $history = OrderHistoryQuery::create()->count();
        $this->store('[{"delay_hours":24,"type":"reminder","message":"order_unpaid_reminder"},{"delay_hours":168,"type":"cancel"}]', '');

        $crawler = $this->client->request('GET', self::URL);

        self::assertSame('At the next run: 2 customers reminded and 1 order cancelled.', trim($crawler->filter('[data-testid="unpaid-followup-next-run"]')->text()));
        foreach ($orders as $index => $order) {
            $order->reload();
            self::assertSame($statuses[$index], (int) $order->getStatusId());
        }
        self::assertSame($history, OrderHistoryQuery::create()->count());

        $this->store('[{"delay_hours":168,"type":"cancel"}]', '');
        self::assertSame('At the next run: 1 order cancelled.', trim($this->client->request('GET', self::URL)->filter('[data-testid="unpaid-followup-next-run"]')->text()));

        $this->store('[{"delay_hours":720,"type":"cancel"}]', '');
        self::assertSame('At the next run: no order is concerned.', trim($this->client->request('GET', self::URL)->filter('[data-testid="unpaid-followup-next-run"]')->text()));
    }

    public function testEveryConcernedOrderIsCountedPastWhatOneRunFollowsUp(): void
    {
        // Nothing but the orders below is old enough for any step.
        Propel::getConnection()->exec('UPDATE `order` SET created_at = NOW()');

        for ($placed = 0; $placed < 101; ++$placed) {
            $this->orderPlacedHoursAgo(200);
        }

        $this->store('[{"delay_hours":168,"type":"cancel"}]', '');

        self::assertSame(
            'Orders concerned now: 101 orders cancelled. The scheduled task follows up 100 orders at a time: 2 runs are needed.',
            preg_replace('/\s+/', ' ', trim($this->client->request('GET', self::URL)->filter('[data-testid="unpaid-followup-next-run"]')->text())),
        );
    }

    public function testAShopWithoutAScheduleIsToldHowManyOrdersAreUnpaid(): void
    {
        Propel::getConnection()->exec('UPDATE `order` SET outstanding = 1');
        $this->orderPlacedHoursAgo(1);
        $this->orderPlacedHoursAgo(400);
        $this->store('', '');

        $crawler = $this->client->request('GET', self::URL);

        self::assertStringStartsWith('Unpaid orders today: 2.', trim($crawler->filter('[data-testid="unpaid-followup-unpaid-orders"]')->text()));
    }

    public function testASettingThatIsNotJsonIsShownWithItsReasonAndKept(): void
    {
        $stored = '[{"delay_hours":';
        $this->store($stored, '');

        $crawler = $this->client->request('GET', self::URL);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $banner = $crawler->filter('[data-testid="unpaid-followup-unreadable"]')->text();
        self::assertStringContainsString('not valid JSON', $banner);
        self::assertStringContainsString($stored, $banner);
        self::assertSame('stopped', $crawler->filter('[data-testid="unpaid-followup-state"]')->attr('data-state'));
        self::assertCount(0, $crawler->filter('[data-testid="unpaid-followup-next-run"]'));
        $this->client->submit($crawler->filter('[data-testid="unpaid-followup-form"]')->form());
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame($stored, $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadableSteps(): iterable
    {
        $delay = 'Reminder 1: the delay is a whole number';
        $email = 'Reminder 1: choose an existing e-mail.';

        yield 'a deleted e-mail' => ['[{"delay_hours":24,"type":"reminder","message":"deleted_message"}]', $email];
        yield 'an unknown action' => ['[{"delay_hours":168,"type":"cancelled","message":"order_unpaid_reminder"}]', $email];
        yield 'a step without its delay' => ['[{"delay":168,"type":"cancel"}]', $delay];
        yield 'a step that is a number' => ['[12]', $delay];
        yield 'a second cancellation' => ['[{"delay_hours":24,"type":"cancel"},{"delay_hours":72,"type":"cancel"}]', $email];
        yield 'a setting that is not a list' => ['{"delay_hours":24}', 'must be a list of steps'];
    }

    #[DataProvider('unreadableSteps')]
    public function testAStoredStepThatCannotBeReadIsNeverDroppedByASave(string $stored, string $reason): void
    {
        $this->store($stored, '');

        $crawler = $this->client->request('GET', self::URL);

        self::assertStringContainsString($reason, $crawler->filter('[data-testid="unpaid-followup-unreadable"]')->text());
        self::assertGreaterThan(0, $crawler->filter(self::ROWS)->count());
        $this->client->submit($crawler->filter('[data-testid="unpaid-followup-form"]')->form());
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame($stored, $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));
    }

    public function testADelayStoredAsTextIsExplainedAndCorrectedByASave(): void
    {
        $this->store('[{"delay_hours":"24","type":"cancel"}]', '');

        $crawler = $this->client->request('GET', self::URL);

        self::assertStringContainsString('A step is not written as expected.', $crawler->filter('[data-testid="unpaid-followup-unreadable"]')->text());
        $this->client->submit($crawler->filter('[data-testid="unpaid-followup-form"]')->form());
        self::assertSame('[{"delay_hours":24,"type":"cancel"}]', $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));
    }

    public function testACodeWithoutAnInstalledModuleIsKept(): void
    {
        $this->store(self::STORED, 'GoneModule');

        $this->client->submit($this->client->request('GET', self::URL)->filter('[data-testid="unpaid-followup-form"]')->form());

        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertSame('GoneModule', $this->stored(UnpaidFollowupSettings::EXCLUDED_PAYMENT_MODULES_CONFIG_KEY));
    }

    public function testMoreRemindersThanAHandfulAreAllKept(): void
    {
        $steps = array_map(static fn (int $hours): array => ['delay_hours' => $hours, 'type' => 'reminder', 'message' => self::MESSAGE], range(1, 7));
        $stored = json_encode($steps, \JSON_THROW_ON_ERROR);
        $this->store($stored, '');

        $crawler = $this->client->request('GET', self::URL);

        self::assertCount(7, $crawler->filter(self::ROWS));
        $this->client->submit($crawler->filter('[data-testid="unpaid-followup-form"]')->form());
        self::assertSame($stored, $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));
    }

    public function testNothingIsWrittenWithoutTheTokenOrTheRightToUpdate(): void
    {
        $this->store(self::STORED, '');
        $form = $this->client->request('GET', self::URL)->filter('[data-testid="unpaid-followup-form"]')->form();
        $values = $form->getPhpValues();
        $values[self::FORM]['reminders'][0]['delay'] = '12';

        $withoutToken = $values;
        unset($withoutToken[self::FORM]['_token']);
        $this->client->request('POST', $form->getUri(), $withoutToken);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame(self::STORED, $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));

        $this->injector->setAdmin($this->restricted([AdminResources::CONFIG => [AccessManager::VIEW]]));
        $this->client->request('GET', self::URL);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', $form->getUri(), $values);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame(self::STORED, $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));

        $this->injector->setAdmin($this->restricted([AdminResources::CONFIG => [AccessManager::VIEW, AccessManager::UPDATE]]));
        $values = $this->client->request('GET', self::URL)->filter('[data-testid="unpaid-followup-form"]')->form()->getPhpValues();
        $values[self::FORM]['reminders'][0]['delay'] = '12';
        $this->client->request('POST', $form->getUri(), $values);
        self::assertStringContainsString('"delay_hours":288', $this->stored(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY));
    }

    public function testThePageIsNotShownWithoutTheRightToView(): void
    {
        $this->injector->setAdmin($this->restricted([AdminResources::STORE => [AccessManager::VIEW]]));

        $this->client->request('GET', self::URL);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @param list<array{string, string}> $reminders    delay and unit
     * @param ?array{string, string}      $cancellation delay and unit, null to leave it unticked
     * @param list<string>                $modules
     */
    private function submit(array $reminders, ?array $cancellation, array $modules): Crawler
    {
        $form = $this->client->request('GET', self::URL)->filter('[data-testid="unpaid-followup-form"]')->form();
        $values = $form->getPhpValues();

        $values[self::FORM]['reminders'] = array_map(
            static fn (array $reminder): array => ['message' => self::MESSAGE, 'delay' => $reminder[0], 'unit' => $reminder[1]],
            $reminders,
        );
        unset($values[self::FORM]['cancel_enabled']);

        if (null !== $cancellation) {
            $values[self::FORM]['cancel_enabled'] = '1';
            [$values[self::FORM]['cancel_delay'], $values[self::FORM]['cancel_unit']] = $cancellation;
        }

        $values[self::FORM]['excluded_modules'] = $modules;

        return $this->client->request('POST', $form->getUri(), $values);
    }

    /**
     * @return list<array{string, string}> delay and unit of each reminder on screen
     */
    private function shownReminders(Crawler $crawler): array
    {
        return $crawler->filter(self::ROWS)->each(static fn (Crawler $row): array => [
            (string) $row->filter('input[name$="[delay]"]')->attr('value'),
            (string) $row->filter('select[name$="[unit]"] option[selected]')->attr('value'),
        ]);
    }

    /**
     * @return array{string, string}
     */
    private function shownCancellation(Crawler $crawler): array
    {
        return [
            (string) $crawler->filter($this->field('cancel_delay'))->attr('value'),
            (string) $crawler->filter($this->field('cancel_unit').' option[selected]')->attr('value'),
        ];
    }

    /**
     * @return list<string>
     */
    private function timeline(Crawler $crawler): array
    {
        return $crawler->filter('[data-testid="unpaid-followup-timeline"] .badge')->each(static fn (Crawler $badge): string => trim($badge->text()));
    }

    private function orderPlacedHoursAgo(int $hours): Order
    {
        $order = $this->factory->order($this->factory->customer($this->factory->customerTitle()));
        $order->setCreatedAt(new \DateTime('-'.$hours.' hours'))->save($this->getPropelConnection());

        return $order;
    }

    private function store(string $schedule, string $excluded): void
    {
        ConfigQuery::write(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY, $schedule, false);
        ConfigQuery::write(UnpaidFollowupSettings::EXCLUDED_PAYMENT_MODULES_CONFIG_KEY, $excluded, false);
    }

    private function stored(string $key): string
    {
        ConfigQuery::resetCache();

        return (string) ConfigQuery::read($key);
    }

    private function field(string $name): string
    {
        return \sprintf('[name="%s[%s]"]', self::FORM, $name);
    }

    private function restricted(array $grants): Admin
    {
        $admin = $this->factory->restrictedAdmin($grants);
        $admin->eraseCredentials();

        return $admin;
    }
}
