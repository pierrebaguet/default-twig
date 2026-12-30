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
use Thelia\Domain\DataTransfer\Export\ExportStorage;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ExportJob;
use Thelia\Model\ExportQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * A superadministrator marked a sales representative is bounded to their portfolio: the files the
 * other administrators exported, which hold the whole shop, are not theirs to download.
 */
final class SalesRepresentativeExportJobTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private ?string $file = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
    }

    protected function tearDown(): void
    {
        if (null !== $this->file) {
            @unlink($this->file);
        }

        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testASuperAdministratorDownloadsTheExportOfAnotherAdministratorUnlessMarkedARepresentative(): void
    {
        $job = $this->exportJobOf($this->factory->admin());
        $superAdministrator = $this->factory->admin();
        $superAdministrator->eraseCredentials();
        $this->injector->setAdmin($superAdministrator);

        $this->client->request('GET', '/admin/export/job/'.$job->getId().'/download');
        self::assertResponseStatusCodeSame(200);

        $this->getService(SalesRepPortfolioService::class)->markSalesRep((int) $superAdministrator->getId(), true);
        $superAdministrator->setIsSalesRep(1);
        $this->getService(PortfolioResolver::class)->reset();
        $this->client->request('GET', '/admin/export/job/'.$job->getId().'/download');
        self::assertResponseStatusCodeSame(403);
    }

    private function exportJobOf(Admin $author): ExportJob
    {
        $this->file = ExportStorage::newPrivateFile('representative-'.bin2hex(random_bytes(4)).'.csv');
        file_put_contents($this->file, 'email');

        $job = new ExportJob();
        $job
            ->setExportId(ExportQuery::create()->findOne()?->getId())
            ->setAdminId($author->getId())
            ->setStatus('done')
            ->setSerializer('thelia.csv')
            ->setFileName('customers.csv')
            ->setFilePath($this->file)
            ->save($this->getPropelConnection());

        return $job;
    }
}
