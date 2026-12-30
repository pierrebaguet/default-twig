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

namespace BackOfficeDefaultTwigBundle\Repository;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLine;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Model\SupplierOrderReception;
use Thelia\Model\SupplierOrderReceptionLineQuery;
use Thelia\Model\SupplierOrderReceptionQuery;

/**
 * Reads of the supplier orders: one page of the list at a time with its totals summed in SQL, the
 * lines and receptions of one order, and the search of an article to add to a draft.
 */
final readonly class SupplierOrderRepository
{
    public const PAGE_SIZE = 20;

    public const SEARCH_LIMIT = 20;

    public const SORTABLE_FIELDS = ['id', 'ref', 'state', 'sent_at', 'expected_on', 'total'];

    /** A line still expected after its date: the order is late. Same threshold as ExpectedQuantityReader::NOTHING. */
    private const LATE_SQL = "o.`state` IN ('sent', 'partially_received') AND EXISTS (
        SELECT 1 FROM `supplier_order_line` late_line
        WHERE late_line.`supplier_order_id` = o.`id`
          AND GREATEST(0, COALESCE(late_line.`confirmed_quantity`, late_line.`quantity`) - late_line.`received_quantity`) > 0.000001
          AND COALESCE(late_line.`confirmed_on`, late_line.`expected_on`) < CURDATE()
    )";

    public function find(int $id): ?SupplierOrder
    {
        return $id > 0 ? SupplierOrderQuery::create()->findPk($id) : null;
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, lastPage: int}
     */
    public function search(?int $supplierId, ?string $state, bool $lateOnly, string $sortField, string $direction, int $page): array
    {
        $where = ['1 = 1'];
        $parameters = [];

        if (null !== $supplierId && $supplierId > 0) {
            $where[] = 'o.`supplier_id` = :supplier_id';
            $parameters['supplier_id'] = $supplierId;
        }

        if (null !== $state && '' !== $state) {
            $where[] = 'o.`state` = :state';
            $parameters['state'] = $state;
        }

        if ($lateOnly) {
            $where[] = '('.self::LATE_SQL.')';
        }

        $connection = Propel::getReadConnection(SupplierOrderTableMap::DATABASE_NAME);
        $clause = implode(' AND ', $where);

        $count = $connection->prepare('SELECT COUNT(*) FROM `supplier_order` o WHERE '.$clause);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $lastPage = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $lastPage);
        $field = \in_array($sortField, self::SORTABLE_FIELDS, true) ? $sortField : 'id';
        $orderBy = 'total' === $field ? '`total`' : 'o.`'.$field.'`';

        $statement = $connection->prepare(
            'SELECT o.`id`, o.`ref`, o.`state`, o.`sent_at`, o.`expected_on`, o.`supplier_id`, s.`name` AS supplier_name, c.`code` AS currency_code,
                (SELECT COALESCE(SUM(l.`quantity` * COALESCE(l.`unit_price`, 0)), 0) FROM `supplier_order_line` l WHERE l.`supplier_order_id` = o.`id`) AS total,
                (SELECT COUNT(*) FROM `supplier_order_line` l WHERE l.`supplier_order_id` = o.`id`) AS line_count,
                ('.self::LATE_SQL.') AS late
             FROM `supplier_order` o
             JOIN `supplier` s ON s.`id` = o.`supplier_id`
             JOIN `currency` c ON c.`id` = o.`currency_id`
             WHERE '.$clause.'
             ORDER BY '.$orderBy.' '.('desc' === $direction ? 'DESC' : 'ASC').', o.`id` DESC
             LIMIT '.self::PAGE_SIZE.' OFFSET '.(($page - 1) * self::PAGE_SIZE),
        );
        $statement->execute($parameters);

        return ['rows' => $statement->fetchAll(\PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'lastPage' => $lastPage];
    }

    /**
     * The lines of an order in their order, with what the sale element of each is now: its EAN
     * code and its stock, read once for all the lines.
     *
     * @return list<array{line: SupplierOrderLine, ean: ?string, stock: ?float}>
     */
    public function lines(int $orderId): array
    {
        $lines = SupplierOrderLineQuery::create()->filterBySupplierOrderId($orderId)->orderByPosition()->orderById()->find();

        $saleElementIds = [];
        foreach ($lines as $line) {
            if (null !== $line->getProductSaleElementsId()) {
                $saleElementIds[] = (int) $line->getProductSaleElementsId();
            }
        }

        $known = [];
        if ([] !== $saleElementIds) {
            foreach (ProductSaleElementsQuery::create()->filterById($saleElementIds, Criteria::IN)->select(['Id', 'EanCode', 'Quantity'])->find() as $row) {
                $known[(int) $row['Id']] = ['ean' => '' === trim((string) $row['EanCode']) ? null : (string) $row['EanCode'], 'stock' => (float) $row['Quantity']];
            }
        }

        $rows = [];
        foreach ($lines as $line) {
            $saleElement = $known[(int) $line->getProductSaleElementsId()] ?? null;
            $rows[] = ['line' => $line, 'ean' => $saleElement['ean'] ?? null, 'stock' => $saleElement['stock'] ?? null];
        }

        return $rows;
    }

    /**
     * The customer orders that asked for each line, for the lines of one supplier order, in one
     * query: the reference and the quantity each asked, never anything about the customer. Only
     * on a core that links the lines to the customer orders.
     *
     * @param list<int> $lineIds
     *
     * @return array<int, list<array{id: int, ref: string, quantity: float}>> by supplier order line id
     */
    public function customerOrdersOfLines(array $lineIds): array
    {
        if ([] === $lineIds) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, \count($lineIds), '?'));
        $statement = Propel::getReadConnection(SupplierOrderTableMap::DATABASE_NAME)->prepare(
            'SELECT lo.`supplier_order_line_id` AS line_id, o.`id` AS order_id, o.`ref`, lo.`quantity`
             FROM `supplier_order_line_order` lo
             INNER JOIN `order` o ON o.`id` = lo.`order_id`
             WHERE lo.`supplier_order_line_id` IN ('.$placeholders.')
             ORDER BY o.`id`',
        );
        $statement->execute($lineIds);

        $byLine = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $byLine[(int) $row['line_id']][] = ['id' => (int) $row['order_id'], 'ref' => (string) $row['ref'], 'quantity' => (float) $row['quantity']];
        }

        return $byLine;
    }

    /** The orders passed to a supplier; null on a core without the supplier orders. */
    public function countOfSupplier(int $supplierId): ?int
    {
        if (!class_exists(SupplierOrderQuery::class)) {
            return null;
        }

        return SupplierOrderQuery::create()->filterBySupplierId($supplierId)->count();
    }

    /**
     * The lines of the open orders (drafts included) that bring in a combination of the product,
     * in one query, the soonest expected first.
     *
     * @return list<array{order_id: int, ref: string, state: string, product_sale_elements_ref: string, still_expected: float, expected_on: ?string}>
     */
    public function openLinesOfProduct(int $productId): array
    {
        if (!class_exists(SupplierOrderQuery::class)) {
            return [];
        }

        $statement = Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME)->prepare(
            "SELECT o.`id` AS order_id, o.`ref`, o.`state`, l.`product_sale_elements_ref`,
                    GREATEST(0, COALESCE(l.`confirmed_quantity`, l.`quantity`) - l.`received_quantity`) AS still_expected,
                    COALESCE(l.`confirmed_on`, l.`expected_on`) AS due_on
             FROM `supplier_order_line` l
             INNER JOIN `supplier_order` o ON o.`id` = l.`supplier_order_id`
             INNER JOIN `product_sale_elements` pse ON pse.`id` = l.`product_sale_elements_id`
             WHERE pse.`product_id` = :product_id
               AND o.`state` IN ('draft', 'sent', 'partially_received')
               AND COALESCE(l.`confirmed_quantity`, l.`quantity`) - l.`received_quantity` > 0.000001
             ORDER BY due_on IS NULL, due_on, o.`id`, l.`position`, l.`id`",
        );
        $statement->bindValue(':product_id', $productId, \PDO::PARAM_INT);
        $statement->execute();

        $rows = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'order_id' => (int) $row['order_id'],
                'ref' => (string) $row['ref'],
                'state' => (string) $row['state'],
                'product_sale_elements_ref' => (string) $row['product_sale_elements_ref'],
                'still_expected' => (float) $row['still_expected'],
                'expected_on' => null === $row['due_on'] ? null : (string) $row['due_on'],
            ];
        }

        return $rows;
    }

    /** The price a line carries now, as stored: what a write that does not touch the price must give back. */
    public function unitPriceOfLine(int $lineId): ?string
    {
        $price = SupplierOrderLineQuery::create()->findPk($lineId)?->getUnitPrice();

        return null === $price ? null : (string) $price;
    }

    /** Whether the line belongs to the order, read from the database. */
    public function hasLine(int $orderId, int $lineId): bool
    {
        return SupplierOrderLineQuery::create()->filterById($lineId)->filterBySupplierOrderId($orderId)->exists();
    }

    /**
     * @return list<SupplierOrderReception> the latest first
     */
    public function receptions(int $orderId): array
    {
        return iterator_to_array(SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($orderId)->orderById(Criteria::DESC)->find(), false);
    }

    /** The reception a cancellation would undo: the latest one not cancelled yet. */
    public function lastStandingReceptionId(int $orderId): ?int
    {
        $reception = SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($orderId)->filterByCancelledAt(null, Criteria::ISNULL)->orderById(Criteria::DESC)->findOne();

        return null === $reception ? null : (int) $reception->getId();
    }

    /**
     * What a reception brought in, by line.
     *
     * @return array<int, float> by supplier order line id
     */
    public function receptionQuantities(int $receptionId): array
    {
        $quantities = [];

        foreach (SupplierOrderReceptionLineQuery::create()->filterBySupplierOrderReceptionId($receptionId)->find() as $receptionLine) {
            $lineId = (int) $receptionLine->getSupplierOrderLineId();
            $quantities[$lineId] = ($quantities[$lineId] ?? 0.0) + (float) $receptionLine->getQuantity();
        }

        return $quantities;
    }

    /**
     * The article of an EAN code, exactly: what a scanner reads.
     */
    public function saleElementIdByEan(string $ean): ?int
    {
        $ean = trim($ean);
        if ('' === $ean) {
            return null;
        }

        $saleElements = ProductSaleElementsQuery::create()->filterByEanCode($ean)->findOne();

        return null === $saleElements ? null : (int) $saleElements->getId();
    }

    /**
     * Articles to add to a draft, by the start of a reference (of the combination or of the
     * product), of a product name or of an EAN code. The reference and the price of the supplier
     * of the order come with each, and its price for who may see the purchase prices. A bundle is
     * not offered: its stock is the one of its components.
     *
     * @return list<array{id: int, ref: string, title: string, ean: string, supplier_ref: string, price?: ?string, in_order: bool}>
     */
    public function searchSaleElements(int $orderId, int $supplierId, string $term, string $locale, bool $withPrice): array
    {
        $term = trim($term);
        if ('' === $term) {
            return [];
        }

        $prefix = addcslashes($term, '%_\\').'%';

        $statement = Propel::getReadConnection(SupplierOrderTableMap::DATABASE_NAME)->prepare(
            'SELECT pse.`id`, pse.`ref`, pse.`ean_code`, p.`ref` AS product_ref, pi.`title`, link.`supplier_ref`, link.`price`,
                EXISTS (SELECT 1 FROM `supplier_order_line` l WHERE l.`supplier_order_id` = :order_id AND l.`product_sale_elements_id` = pse.`id`) AS in_order
             FROM `product_sale_elements` pse
             JOIN `product` p ON p.`id` = pse.`product_id`
             LEFT JOIN `product_i18n` pi ON pi.`id` = p.`id` AND pi.`locale` = :locale
             LEFT JOIN `product_sale_elements_supplier` link ON link.`product_sale_elements_id` = pse.`id` AND link.`supplier_id` = :supplier_id
             WHERE p.`is_bundle` = 0 AND (pse.`ref` LIKE :prefix OR p.`ref` LIKE :prefix OR pi.`title` LIKE :prefix OR pse.`ean_code` LIKE :prefix)
             ORDER BY pse.`ref`
             LIMIT '.self::SEARCH_LIMIT,
        );
        $statement->execute(['order_id' => $orderId, 'locale' => $locale, 'supplier_id' => $supplierId, 'prefix' => $prefix]);

        $results = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $result = [
                'id' => (int) $row['id'],
                'ref' => (string) $row['ref'],
                'title' => (string) ($row['title'] ?? $row['product_ref']),
                'ean' => (string) $row['ean_code'],
                'supplier_ref' => (string) $row['supplier_ref'],
                'in_order' => 1 === (int) $row['in_order'],
            ];

            if ($withPrice) {
                $result['price'] = null === $row['price'] ? null : (string) $row['price'];
            }

            $results[] = $result;
        }

        return $results;
    }
}
