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

namespace BackOfficeDefaultTwigBundle\Service\Sales;

use BackOfficeDefaultTwigBundle\Repository\CustomerRepository;

/**
 * A list of customers a sales, a price rule or a coupon targets, edited by a sales representative:
 * the pickers offer their portfolio only, so what they post never says anything about the others.
 */
final readonly class PortfolioAudience
{
    public function __construct(
        private PortfolioAccess $portfolio,
        private CustomerRepository $customers,
    ) {
    }

    /**
     * The customers of a stored list the administrator of the request does not reach.
     *
     * @param list<int> $stored
     *
     * @return list<int>
     */
    public function outOfReach(array $stored): array
    {
        if ([] === $stored || !$this->portfolio->isRestricted()) {
            return [];
        }

        return array_values(array_diff($stored, $this->reached($stored)));
    }

    /**
     * What a save writes: the posted customers the administrator reaches, and the stored ones they do not.
     *
     * @param list<int> $posted
     * @param list<int> $stored
     *
     * @return list<int>
     */
    public function written(array $posted, array $stored): array
    {
        if (!$this->portfolio->isRestricted()) {
            return $posted;
        }

        return array_values(array_unique([...array_intersect($posted, $this->reached($posted)), ...$this->outOfReach($stored)]));
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function reached(array $ids): array
    {
        $reached = [];
        foreach ($this->customers->findByIds($ids) as $customer) {
            $reached[] = (int) $customer->getId();
        }

        return $reached;
    }
}
