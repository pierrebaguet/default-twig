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

use BackOfficeDefaultTwigBundle\Repository\CompanyRepository;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Company\DTO\CompanyData;
use Thelia\Model\Address;
use Thelia\Model\AddressQuery;
use Thelia\Model\Company;
use Thelia\Model\CompanyQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\AddressTableMap;
use Thelia\Model\Map\CompanyTableMap;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The billing address of a company on its sheet: without one its buyers cannot order.
 */
final class CompanyBillingAddressBackOfficeTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private CompanyFacade $companies;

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
        $this->companies = $this->getService(CompanyFacade::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testSavingTheSheetKeepsABillingAddressBeyondTheFirstOnesListed(): void
    {
        [$company, $addresses] = $this->companyWithSharedAddresses(CompanyRepository::ADDRESS_LIMIT + 1);
        $billing = end($addresses);
        $company->setBillingAddressId($billing->getId())->save($this->getPropelConnection());

        $page = $this->client->request('GET', '/admin/companies/'.$company->getId().'?tab=infos');
        $form = $page->filter('[data-testid="company-edit-form"]')->form();
        $form['internal_note'] = 'Another field';
        $this->client->submit($form);
        self::assertSame(302, $this->client->getResponse()->getStatusCode());

        self::assertSame((int) $billing->getId(), (int) $this->reload($company)->getBillingAddressId());
    }

    public function testAnAddressOfABuyerIsSharedFromTheSheetThenChosenAsTheBillingAddress(): void
    {
        [$company] = $this->companyWithSharedAddresses(0);
        $address = $this->factory->address($this->buyerOf($company));
        $sheet = '/admin/companies/'.$company->getId();

        $page = $this->client->request('GET', $sheet.'?tab=addresses');
        $form = $page->filter('[data-testid="company-address-share-form"]');
        self::assertCount(1, $form, 'The addresses tab offers to share an address of a buyer.');
        $share = $form->form();
        $share['address_id'] = (string) $address->getId();
        $this->client->submit($share);
        self::assertSame(302, $this->client->getResponse()->getStatusCode());

        $page = $this->client->request('GET', $sheet.'?tab=infos');
        $infos = $page->filter('[data-testid="company-edit-form"]')->form();
        $infos['billing_address_id'] = (string) $address->getId();
        $this->client->submit($infos);

        self::assertSame((int) $address->getId(), (int) $this->reload($company)->getBillingAddressId());
    }

    public function testOnlyAnAddressOfABuyerOfTheCompanyIsShared(): void
    {
        [$company] = $this->companyWithSharedAddresses(0);
        $this->factory->address($this->buyerOf($company));
        $stranger = $this->factory->address($this->factory->customer($this->factory->customerTitle()));

        $page = $this->client->request('GET', '/admin/companies/'.$company->getId().'?tab=addresses');
        self::assertCount(0, $page->filter('[data-testid="company-address-share-form"] option[value="'.$stranger->getId().'"]'));

        $token = (string) $page->filter('[data-testid="company-address-share-form"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/companies/'.$company->getId().'/addresses/share', ['_token' => $token, 'address_id' => (string) $stranger->getId()]);

        AddressTableMap::clearInstancePool();
        self::assertNull(AddressQuery::create()->findPk($stranger->getId())?->getCompanyId());
    }

    /**
     * @return array{Company, list<Address>}
     */
    private function companyWithSharedAddresses(int $count): array
    {
        $company = $this->companies->create(new CompanyData(name: 'Acme Billing'));
        $buyer = $this->factory->customer($this->factory->customerTitle());
        $this->companies->attach($company, $buyer, 'company_admin', null, null, null);

        $addresses = [];
        for ($i = 0; $i < $count; ++$i) {
            $address = $this->factory->address($buyer);
            $address->setCompanyId($company->getId())->save($this->getPropelConnection());
            $addresses[] = $address;
        }

        return [$company, $addresses];
    }

    private function buyerOf(Company $company): Customer
    {
        return CustomerQuery::create()
            ->useCompanyCustomerQuery()->filterByCompanyId($company->getId())->endUse()
            ->findOne();
    }

    private function reload(Company $company): Company
    {
        CompanyTableMap::clearInstancePool();

        return CompanyQuery::create()->findPk($company->getId());
    }
}
