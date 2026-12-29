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
use Thelia\Model\Map\ModuleTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\TradeTerms;
use Thelia\Model\TradeTermsModule;
use Thelia\Model\TradeTermsModuleQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The trade terms sheet offers the active modules only: saving it says nothing about the rules of
 * the ones turned off, which stay for the day they are turned on again.
 */
final class TradeTermsInactiveModuleBackOfficeTest extends WebIntegrationTestCase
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
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheSheetSaysThatTheLastAllowedModuleWasDeleted(): void
    {
        $connection = $this->getPropelConnection();
        $terms = (new TradeTerms())->setCode('deleted-module')->setPaymentDelayDays(30);
        $terms->setLocale('en_US')->setTitle('Deleted module')->save($connection);
        $module = (new FixtureFactory($connection))->paymentModule('DeletedPayment');
        (new TradeTermsModule())->setTradeTermsId($terms->getId())->setModuleId($module->getId())->setAccess('allow')->save($connection);
        $url = '/admin/configuration/trade-terms/'.$terms->getId();

        self::assertCount(0, $this->client->request('GET', $url)->filter('[data-testid="trade-terms-payment-closed"]'));

        ModuleQuery::create()->findPk($module->getId())->delete($connection);

        $page = $this->client->request('GET', $url);
        self::assertCount(1, $page->filter('[data-testid="trade-terms-payment-closed"]'));
        self::assertCount(0, $page->filter('[data-testid="trade-terms-delivery-closed"]'));

        $this->client->submit($page->filter('[data-testid="trade-terms-edit-form"]')->form());
        self::assertCount(1, $this->client->request('GET', $url)->filter('[data-testid="trade-terms-payment-closed"]'), 'Saving the sheet for another field opens nothing.');
    }

    public function testSavingTheSheetKeepsTheRuleOfAModuleTurnedOff(): void
    {
        $connection = $this->getPropelConnection();
        $cheque = ModuleQuery::create()->findOneByCode('Cheque');
        $freeOrder = ModuleQuery::create()->findOneByCode('FreeOrder');
        $terms = (new TradeTerms())->setCode('inactive-module')->setPaymentDelayDays(30);
        $terms->setLocale('en_US')->setTitle('Inactive module')->save($connection);
        (new TradeTermsModule())->setTradeTermsId($terms->getId())->setModuleId($cheque->getId())->setAccess('deny')->save($connection);
        (new TradeTermsModule())->setTradeTermsId($terms->getId())->setModuleId($freeOrder->getId())->setAccess('allow')->save($connection);

        $connection->exec('UPDATE module SET activate = 0 WHERE id = '.(int) $cheque->getId());
        ModuleTableMap::clearInstancePool();

        $page = $this->client->request('GET', '/admin/configuration/trade-terms/'.$terms->getId());
        $this->client->submit($page->filter('[data-testid="trade-terms-edit-form"]')->form());
        self::assertTrue($this->client->getResponse()->isRedirect());

        $rules = [];
        foreach (TradeTermsModuleQuery::create()->filterByTradeTermsId($terms->getId())->find() as $rule) {
            $rules[(int) $rule->getModuleId()] = $rule->getAccess();
        }
        self::assertEquals([(int) $cheque->getId() => 'deny', (int) $freeOrder->getId() => 'allow'], $rules);
    }
}
