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

namespace BackOfficeDefaultTwigBundle\Service\Configuration;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\Admin\CurrentAdministrator;
use BackOfficeDefaultTwigBundle\Service\Sales\PortfolioAccess;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Propel;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;

/**
 * Renders a message for an administrator with the data they may read, and no other.
 *
 * Neither the names of the variables nor their absence tell what a message shows: a module
 * names its own, a stored text runs the loops its author wrote, and a loop given an empty
 * id returns every row. So the tables the rendering reads decide: a table needs the right
 * of the screen that shows it, and one that is not listed here a superadministrator.
 */
final readonly class MessageDataGuard
{
    private const CONNECTION = 'TheliaMain';

    /** What any message reads to be laid out and sent: the settings of the shop, about nobody. */
    private const OPEN_TABLES = [
        'config', 'config_i18n', 'country', 'country_i18n', 'currency', 'currency_i18n',
        'customer_title', 'customer_title_i18n', 'hook', 'hook_i18n', 'ignored_module_hook', 'lang',
        'message', 'message_i18n', 'module', 'module_hook', 'module_i18n',
        'order_status', 'order_status_i18n', 'sale_unit', 'sale_unit_config', 'sale_unit_i18n', 'state', 'state_i18n',
    ];

    /** Rows that belong to a customer, a company or a sale unit, each with the rights any one of which opens it. */
    private const SCOPED_TABLES = [
        'address' => [AdminResources::CUSTOMER],
        // Read along with every order, for the company it was placed for.
        'company' => [AdminResources::COMPANY, AdminResources::ORDER],
        'customer' => [AdminResources::CUSTOMER],
        'customer_group' => [AdminResources::CUSTOMER],
        'customer_group_i18n' => [AdminResources::CUSTOMER],
        // Read along with every customer, for their subscription.
        'newsletter' => [AdminResources::CUSTOMER, 'admin.newsletter'],
        'order' => [AdminResources::ORDER],
        'order_address' => [AdminResources::ORDER],
        'order_coupon' => [AdminResources::ORDER],
        'order_product' => [AdminResources::ORDER],
        'order_product_attribute_combination' => [AdminResources::ORDER],
        'order_product_tax' => [AdminResources::ORDER],
        'order_return' => [AdminResources::ORDER_RETURN],
        'order_return_line' => [AdminResources::ORDER_RETURN],
        'subscription' => [AdminResources::SUBSCRIPTION],
        'subscription_order' => [AdminResources::SUBSCRIPTION],
    ];

    private const CATALOG_TABLES = [
        'product' => [AdminResources::PRODUCT],
        'product_i18n' => [AdminResources::PRODUCT],
        'product_price' => [AdminResources::PRODUCT],
        // Read along with every line of an order.
        'product_sale_elements' => [AdminResources::PRODUCT, AdminResources::ORDER],
    ];

    public function __construct(
        private AdminAccessChecker $access,
        private CurrentAdministrator $administrator,
        private AdminSaleUnitScope $saleUnits,
        private PortfolioAccess $portfolio,
        private AdminLogger $adminLogger,
    ) {
    }

    /**
     * @template TResult
     *
     * @param callable(): TResult $render
     *
     * @return TResult
     *
     * @throws MessageDataRefused before the first row out of the rights is handed to the message
     */
    public function render(callable $render): mixed
    {
        $restrictedToSomeRows = $this->saleUnits->isRestricted() || $this->portfolio->isRestricted();

        if ($this->administrator->isSuperAdministrator() && !$restrictedToSomeRows) {
            return $render();
        }

        $connection = Propel::getConnection(self::CONNECTION);

        if (!$connection instanceof ConnectionWrapper) {
            throw new MessageDataRefused('The reads of the message cannot be followed.');
        }

        $watcher = new MessageDataWatcher($this->refusedTables($connection, $restrictedToSomeRows));
        $logger = $connection->getLogger();
        $logMethods = $connection->getLogMethods();
        $debug = $connection->isInDebugMode();

        $connection->setLogger($watcher);
        // The statements as they are written: with their values, a customer called "Order" would read as a table.
        $connection->setLogMethods(['prepare', 'query', 'exec']);
        $connection->useDebug(true);

        try {
            $result = $render();
        } catch (\Throwable $exception) {
            throw $watcher->refusal() ?? $exception;
        } finally {
            $connection->useDebug($debug);
            $connection->setLogMethods($logMethods);
            $connection->setLogger($logger);

            if (null !== $refusal = $watcher->refusal()) {
                $this->adminLogger->log(AdminResources::MESSAGE, AccessManager::VIEW, $refusal->getMessage());
            }
        }

        // A hook or a template may have swallowed the refusal.
        return null === $refusal ? $result : throw $refusal;
    }

    /**
     * @return list<string>
     */
    private function refusedTables(ConnectionWrapper $connection, bool $restrictedToSomeRows): array
    {
        $allowed = self::OPEN_TABLES;

        // Nothing tells whose rows a message reads: an administrator restricted to some of them reads none here.
        foreach ($restrictedToSomeRows ? self::CATALOG_TABLES : self::SCOPED_TABLES + self::CATALOG_TABLES as $table => $resources) {
            if ([] !== array_filter($resources, $this->access->canView(...))) {
                $allowed[] = $table;
            }
        }

        // A table can be written after the name of its database: that name is refused too.
        $statement = $connection->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() UNION SELECT DATABASE()');
        $statement->execute();
        $names = $statement->fetchAll(\PDO::FETCH_COLUMN);

        return array_values(array_diff(array_map(strtolower(...), $names), $allowed));
    }
}
