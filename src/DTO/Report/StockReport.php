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

namespace BackOfficeDefaultTwigBundle\DTO\Report;

use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;

/**
 * What the "Reports > Stock" screen shows: one of the valuation, the rotation or the dormant
 * stock, a page of rows and, for the valuation, the total of every row, not of the page only.
 */
final readonly class StockReport
{
    /**
     * @param list<array{key: string, label: string, url: string, active: bool}>   $tabs
     * @param list<array{value: string, label: string, active: bool, url: string}> $periodOptions empty on the valuation and the dormant stock, which have no period
     * @param list<array{value: string, label: string, active: bool, url: string}> $methodOptions empty on the rotation, which values nothing
     * @param list<array<string, mixed>>                                           $rows
     * @param array<string, mixed>                                                 $pagination
     * @param array<string, mixed>|null                                            $export
     */
    public function __construct(
        public string $tab,
        public DateRange $range,
        public array $tabs,
        public array $periodOptions,
        public string $method,
        public array $methodOptions,
        public string $formUrl,
        public array $rows,
        public array $pagination,
        public ?float $totalValue,
        public string $currencyCode,
        public string $direction,
        public ?string $sortUrl,
        public ?array $export,
        public ?float $totalSellingValue = null,
        public int $withoutCostCount = 0,
        public bool $withoutCostOnly = false,
        public ?string $withoutCostUrl = null,
    ) {
    }
}
