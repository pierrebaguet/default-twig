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

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Export\Type\DuePaymentsExport;
use Thelia\Model\Admin;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Export;
use Thelia\Model\ExportCategoryQuery;
use Thelia\Model\ExportQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\ReportMailing;
use Thelia\Model\ReportMailingQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The export of the due payments lists what customers owe: it is listed, opened and launched only by
 * an administrator who holds the credit resource as well as the right on the exports, and its launch
 * is entered in the admin log. The scheduled reports run an export too: the same holds for them.
 */
final class DuePaymentsExportAccessTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private Export $export;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());

        // The export of the shop, registered when the configuration is loaded; written here when this base was prepared before it existed.
        $this->export = ExportQuery::create()->filterByHandleClass(DuePaymentsExport::class)->findOne() ?? $this->register();
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testAnAdministratorWithoutTheCreditResourceDoesNotSeeTheExportAndCannotOpenOrLaunchIt(): void
    {
        $this->loginAs($this->factory->restrictedAdmin([AdminResources::EXPORT => [AccessManager::VIEW]]));
        $id = $this->export->getId();

        $list = $this->client->request('GET', '/admin/export');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('/admin/export/'.$id.'"', $list->html(), 'The export is not listed.');
        self::assertStringContainsString('/admin/export/'.$this->otherExport()->getId().'"', $list->html(), 'The other exports are.');

        $this->client->request('GET', '/admin/export/'.$id);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', '/admin/export/'.$id, ['_token' => 'x', 'serializer' => 'thelia.csv', 'language' => (string) LangQuery::create()->findOneByByDefault(1)->getId()]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/admin/export/'.$this->otherExport()->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The other exports stay open.');
    }

    public function testAnAdministratorWhoHoldsBothRunsTheExportAndTheLaunchIsLogged(): void
    {
        $admin = $this->factory->restrictedAdmin([AdminResources::EXPORT => [AccessManager::VIEW], AdminResources::CUSTOMER_CREDIT => [AccessManager::VIEW]]);
        $this->loginAs($admin);
        $customer = $this->customer();
        $order = $this->factory->order($customer);
        $this->factory->orderProduct($order, ['price' => '120', 'promoPrice' => '120']);
        $order->setOutstanding(1)->setDueDate(new \DateTimeImmutable('-20 days'))->save($this->getPropelConnection());
        $id = $this->export->getId();

        $list = $this->client->request('GET', '/admin/export');
        self::assertStringContainsString('/admin/export/'.$id.'"', $list->html());
        $form = $this->client->request('GET', '/admin/export/'.$id);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', (string) $form->html(), $matches));

        $this->client->request('POST', '/admin/export/'.$id, ['_token' => $matches[1], 'serializer' => 'thelia.csv', 'language' => (string) LangQuery::create()->findOneByByDefault(1)->getId()]);

        $response = $this->client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response, 'The file is served: '.$response->getStatusCode());
        $file = (string) file_get_contents($response->getFile()->getPathname());
        self::assertStringContainsString($order->getRef(), $file, 'The file lists the order still due.');
        self::assertStringContainsString('120.00', $file, 'With its exact amount.');

        $log = AdminLogQuery::create()->filterByResource(AdminResources::CUSTOMER_CREDIT)->filterByMessage('Export %launched%', Criteria::LIKE)->findOne();
        self::assertNotNull($log, 'The launch is in the admin log.');
        self::assertSame($admin->getLogin(), $log->getAdminLogin());
    }

    public function testAnAdministratorWithoutTheCreditResourceCannotScheduleTheExport(): void
    {
        $this->loginAs($this->factory->restrictedAdmin([AdminResources::EXPORT => [AccessManager::VIEW, AccessManager::CREATE]]));

        $form = $this->client->request('GET', '/admin/scheduled-reports/new');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('value="'.$this->export->getRef().'"', $form->html(), 'The export is not offered.');
        self::assertStringContainsString('value="'.$this->otherExport()->getRef().'"', $form->html(), 'The other exports are.');

        $this->client->request('POST', '/admin/scheduled-reports/create', ['thelia_scheduled_report' => [
            '_token' => (string) $form->filter('input[name="thelia_scheduled_report[_token]"]')->attr('value'),
            'title' => 'Due payments for an outsider',
            'export_ref' => (string) $this->export->getRef(),
            'period' => 'yesterday',
            'frequency' => 'daily',
            'day_of_week' => '1',
            'day_of_month' => '1',
            'send_hour' => '7',
            'locale' => 'en_US',
            'other_recipients' => 'outsider@example.com',
            'confirm_external' => '1',
            'enabled' => '1',
        ]]);

        self::assertNull(ReportMailingQuery::create()->findOneByTitle('Due payments for an outsider'), 'The report is not saved.');
    }

    public function testAnAdministratorWithoutTheCreditResourceCannotOpenOrSendAReportOfTheExport(): void
    {
        $this->loginAs($this->factory->restrictedAdmin([AdminResources::EXPORT => [AccessManager::VIEW, AccessManager::UPDATE]]));
        $report = (new ReportMailing())
            ->setTitle('Due payments')
            ->setExportRef((string) $this->export->getRef())
            ->setPeriod('yesterday')
            ->setFrequency('daily')
            ->setSendHour(7)
            ->setLocale('en_US')
            ->setRecipients('accounting@example.com')
            ->setEnabled(0);
        $report->save($this->getPropelConnection());

        $this->client->request('GET', '/admin/scheduled-reports/'.$report->getId());
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', '/admin/scheduled-reports/'.$report->getId(), ['thelia_scheduled_report' => ['title' => 'Changed']]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    private function loginAs(Admin $admin): void
    {
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    private function customer(): Customer
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $customer->setEnable(1)->save($this->getPropelConnection());

        return $customer;
    }

    private function otherExport(): Export
    {
        return ExportQuery::create()->filterByRef('thelia.export.prices')->findOne() ?? throw new \LogicException('The prices export is missing.');
    }

    private function register(): Export
    {
        $export = new Export();
        $export
            ->setRef('thelia.export.due_payments')
            ->setHandleClass(DuePaymentsExport::class)
            ->setExportCategoryId(ExportCategoryQuery::create()->findOneByRef('thelia.export.orders')->getId())
            ->setPosition(99)
            ->setLocale('en_US')->setTitle('Due payments')->setDescription('The orders still to be settled.')
            ->save($this->getPropelConnection());

        return $export;
    }
}
