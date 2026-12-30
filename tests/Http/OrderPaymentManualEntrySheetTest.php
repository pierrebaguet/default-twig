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
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\OrderHistoryTableMap;
use Thelia\Model\Map\OrderPaymentTransactionTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentTransaction;
use Thelia\Model\OrderPaymentTransactionQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * A movement an administrator recorded never reads like one the provider answered for.
 */
final class OrderPaymentManualEntrySheetTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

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
        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->signIn('journal-reader');
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testAnOrderMarkedPaidByHandSaysSoAndByWhom(): void
    {
        $this->signIn('jane-cashier');
        $order = $this->markedPaidByHand();

        $crawler = $this->sheet($order, 'en_US');
        $line = $crawler->filter('[data-testid="order-payment-line"]');

        self::assertCount(1, $line);
        self::assertSame('Recorded by hand', trim($line->filter('.badge')->text()));
        self::assertStringContainsString('Recorded by jane-cashier, not confirmed by the payment provider.', $line->text());
        self::assertStringContainsString('Reference not confirmed by the provider: REFUSED-42', $line->text());
        self::assertStringNotContainsString('Succeeded', $line->text());
        self::assertSame('Paid, recorded by hand', trim($crawler->filter('[data-testid="order-payment"] .card-header .badge')->text()));

        $french = $this->sheet($order, 'fr_FR');
        self::assertStringContainsString('Saisi à la main par jane-cashier, sans confirmation du prestataire de paiement.', $french->filter('[data-testid="order-payment-line"]')->text());
    }

    public function testTheLineStillSaysWhoOnceTheAdministratorIsDeleted(): void
    {
        $author = $this->signIn('gone-since');
        $order = $this->markedPaidByHand();

        $this->signIn('journal-reader-after');
        $author->delete($this->getPropelConnection());
        OrderPaymentTransactionTableMap::clearInstancePool();
        OrderHistoryTableMap::clearInstancePool();
        self::assertNull(OrderPaymentTransactionQuery::create()->findOneByOrderId($order->getId())?->getAdminId());

        $line = $this->sheet($order, 'en_US')->filter('[data-testid="order-payment-line"]');

        self::assertStringContainsString('Recorded by gone-since, not confirmed by the payment provider.', $line->text());
    }

    public function testAProviderLineAndACaptureAskedByAnAdministratorReadAsBefore(): void
    {
        $asking = $this->signIn('asks-the-capture');
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID, 'paymentModuleCode' => 'Cheque']);

        $provider = $this->line($order, 'capture', 'module', 'Cheque', null, 'PSP-1');
        $authorization = $this->line($order, 'authorization', 'module', 'Cheque', null, 'PSP-AUTH');
        $this->line($order, 'capture', 'admin', 'asks-the-capture', (int) $asking->getId(), 'PSP-2', (int) $authorization->getId());

        $crawler = $this->sheet($order, 'en_US');

        self::assertCount(3, $crawler->filter('[data-testid="order-payment-line"]'));
        self::assertCount(0, $crawler->filter('[data-testid="order-payment-line-by-hand"]'));
        self::assertCount(0, $crawler->filter('[data-testid="order-payment-paid-by-hand"]'));
        self::assertNotNull($provider->getId());
        self::assertStringContainsString('PSP-1', $crawler->filter('[data-testid="order-payment-journal"]')->text());
    }

    public function testAnOutcomeRecordedByHandOnAPendingLineNamesItsAuthor(): void
    {
        $order = $this->factory->order(null, ['paymentModuleCode' => 'Cheque']);
        $this->line($order, 'capture', 'admin', 'asked', null, 'PSP-3')
            ->setErrorCode('settled_by_hand')
            ->setErrorMessage('Outcome recorded by hand from the provider\'s back office. (recorded by jane-cashier)')
            ->save($this->getPropelConnection());

        $line = $this->sheet($order, 'en_US')->filter('[data-testid="order-payment-line"]');

        self::assertStringContainsString('Recorded by jane-cashier, not confirmed by the payment provider.', $line->text());
        self::assertStringNotContainsString('settled_by_hand', $line->text());
        self::assertCount(0, $line->filter('[data-testid="order-payment-line-error"]'));
    }

    public function testTheDefaultNoteOfARefundMadeOutsideTheProviderIsTranslated(): void
    {
        $order = $this->factory->order(null, ['paymentModuleCode' => 'Cheque']);
        $this->line($order, 'refund', 'admin', 'jane-cashier', null, 'offline-0a1b')
            ->setErrorCode('offline')
            ->setErrorMessage('Refunded outside the payment provider.')
            ->save($this->getPropelConnection());

        $line = $this->sheet($order, 'fr_FR')->filter('[data-testid="order-payment-line"]');

        self::assertStringContainsString('Remboursée hors du prestataire de paiement.', $line->text());
        self::assertStringContainsString('Saisi à la main par jane-cashier', $line->text());
        self::assertStringNotContainsString('Refunded outside', $line->text());
    }

    private function signIn(string $login): Admin
    {
        $admin = $this->factory->admin(['login' => $login, 'locale' => 'en_US']);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        return $admin;
    }

    private function markedPaidByHand(): Order
    {
        $order = $this->factory->order(null, ['paymentModuleCode' => 'Cheque']);
        $order->setTransactionRef('REFUSED-42')->save($this->getPropelConnection());

        $token = (string) $this->sheet($order, 'en_US')
            ->filter('[data-testid="order-status-form"] input[name="_token"]')
            ->attr('value');

        $this->client->request('POST', '/admin/order/update/'.$order->getId().'/status', [
            '_token' => $token,
            'status_id' => OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_PAID)?->getId(),
        ]);

        return $order;
    }

    private function line(Order $order, string $type, string $actorType, string $actorLabel, ?int $adminId, string $reference, ?int $parentId = null): OrderPaymentTransaction
    {
        $line = (new OrderPaymentTransaction())
            ->setOrderId($order->getId())
            ->setType($type)
            ->setState('succeeded')
            ->setAmount('10.00')
            ->setCurrencyId($order->getCurrencyId())
            ->setPaymentModuleId($order->getPaymentModuleId())
            ->setActorType($actorType)
            ->setActorLabel($actorLabel)
            ->setAdminId($adminId)
            ->setPspReference($reference)
            ->setParentId($parentId);
        $line->save($this->getPropelConnection());

        return $line;
    }

    private function sheet(Order $order, string $locale): Crawler
    {
        $crawler = $this->client->request('GET', '/admin/order/update/'.$order->getId().'?lang='.$locale);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return $crawler;
    }
}
