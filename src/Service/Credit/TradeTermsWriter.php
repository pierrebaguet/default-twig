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

namespace BackOfficeDefaultTwigBundle\Service\Credit;

use BackOfficeDefaultTwigBundle\Repository\CustomerGroupRepository;
use BackOfficeDefaultTwigBundle\Repository\TradeTermsRepository;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Model\CompanyQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\TradeTermsTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\TradeTerms;
use Thelia\Model\TradeTermsAssignment;
use Thelia\Model\TradeTermsAssignmentQuery;
use Thelia\Model\TradeTermsModule;
use Thelia\Model\TradeTermsModuleQuery;
use Thelia\Module\BaseModule;

/**
 * Writes the sets of trade terms, the modules they allow or deny and their assignments. The rules
 * the model states (a code once, one target per assignment, once per set) are checked here before the
 * database is asked.
 */
final readonly class TradeTermsWriter
{
    public function __construct(
        private TradeTermsRepository $sets,
        private CustomerGroupRepository $customerGroups,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CreditRefusedException
     */
    public function save(?TradeTerms $terms, TradeTermsData $data, string $locale): TradeTerms
    {
        $terms ??= new TradeTerms();

        if ($this->sets->isCodeTaken($data->code, $terms->isNew() ? null : (int) $terms->getId())) {
            throw new CreditRefusedException($this->translator->trans('This code is already used by another set of trade terms.'));
        }

        // A module the shop does not have is dropped rather than refused by the database.
        $known = [];
        if ([] !== $data->moduleAccess) {
            foreach (ModuleQuery::create()->filterById(array_keys($data->moduleAccess))->find() as $module) {
                $known[(int) $module->getId()] = $data->moduleAccess[(int) $module->getId()];
            }
        }

        $this->inTransaction(static function (ConnectionInterface $connection) use ($terms, $data, $locale, $known): void {
            $terms
                ->setCode($data->code)
                ->setPaymentDelayDays($data->paymentDelayDays)
                ->setPaymentDelayStart($data->paymentDelayStart)
                ->setEarlyPaymentDiscount($data->earlyPaymentDiscount)
                ->setFreeShippingFrom($data->freeShippingFrom)
                ->setCreditLimit($data->creditLimit)
                ->setPriority($data->priority)
                ->setActive($data->active ? 1 : 0)
                ->setLocale($locale)
                ->setTitle($data->title)
                ->save($connection);

            $current = [];
            foreach (TradeTermsModuleQuery::create()->filterByTradeTermsId($terms->getId())->find($connection) as $row) {
                $current[(int) $row->getModuleId()] = $row;
            }
            // The sheet offers the active modules only: the rules of the others are not on the form.
            $offered = ModuleQuery::create()->filterById(array_keys($current))->filterByActivate(BaseModule::IS_ACTIVATED)->select('Id')->find($connection)->getData();
            foreach ($current as $moduleId => $row) {
                if (!isset($known[$moduleId]) && \in_array($moduleId, $offered, false)) {
                    $row->delete($connection);
                }
            }
            foreach ($known as $moduleId => $access) {
                $row = $current[$moduleId] ?? (new TradeTermsModule())->setTradeTermsId($terms->getId())->setModuleId($moduleId);
                if ($row->isNew() || $row->getAccess() !== $access) {
                    $row->setAccess($access)->save($connection);
                }
            }
        });

        return $terms;
    }

    /**
     * The assignments go with the set (cascade in the database).
     */
    public function delete(TradeTerms $terms): void
    {
        $terms->delete();
    }

    /**
     * Makes the groups the set is assigned to exactly the given ones; the assignments to customers
     * and companies are left alone. A group that does not exist is dropped.
     *
     * @param list<int> $groupIds
     */
    public function syncGroups(TradeTerms $terms, array $groupIds): void
    {
        $wanted = $this->customerGroups->existingIds($groupIds);
        $current = $this->sets->groupIds((int) $terms->getId());

        $this->inTransaction(static function (ConnectionInterface $connection) use ($terms, $wanted, $current): void {
            foreach (array_diff($current, $wanted) as $groupId) {
                foreach (TradeTermsAssignmentQuery::create()->filterByTradeTermsId((int) $terms->getId())->filterByCustomerGroupId($groupId)->find($connection) as $assignment) {
                    $assignment->delete($connection);
                }
            }
            foreach (array_diff($wanted, $current) as $groupId) {
                (new TradeTermsAssignment())->setTradeTermsId((int) $terms->getId())->setCustomerGroupId($groupId)->save($connection);
            }
        });
    }

    /**
     * @throws CreditRefusedException
     */
    public function assignCustomer(TradeTerms $terms, int $customerId): TradeTermsAssignment
    {
        if (!CustomerQuery::create()->filterById($customerId)->exists()) {
            throw new CreditRefusedException($this->translator->trans('The customer does not exist.'));
        }
        if ($this->sets->isAssigned((int) $terms->getId(), 'customer', $customerId)) {
            throw new CreditRefusedException($this->translator->trans('These trade terms are already assigned to this customer.'));
        }

        $assignment = (new TradeTermsAssignment())->setTradeTermsId((int) $terms->getId())->setCustomerId($customerId);
        $assignment->save();

        return $assignment;
    }

    /**
     * @throws CreditRefusedException
     */
    public function assignCompany(TradeTerms $terms, int $companyId): TradeTermsAssignment
    {
        if (!CompanyQuery::create()->filterById($companyId)->exists()) {
            throw new CreditRefusedException($this->translator->trans('The company does not exist.'));
        }
        if ($this->sets->isAssigned((int) $terms->getId(), 'company', $companyId)) {
            throw new CreditRefusedException($this->translator->trans('These trade terms are already assigned to this company.'));
        }

        $assignment = (new TradeTermsAssignment())->setTradeTermsId((int) $terms->getId())->setCompanyId($companyId);
        $assignment->save();

        return $assignment;
    }

    public function unassign(TradeTermsAssignment $assignment): void
    {
        $assignment->delete();
    }

    /**
     * @param callable(ConnectionInterface): void $write
     */
    private function inTransaction(callable $write): void
    {
        $connection = Propel::getConnection(TradeTermsTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $write($connection);
            $connection->commit();
        } catch (\Throwable $failure) {
            $connection->rollBack();

            throw $failure;
        }
    }
}
