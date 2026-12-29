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

namespace BackOfficeDefaultTwigBundle\Service\Product;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Exception\PropelException;
use Thelia\Model\Currency;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;

/**
 * Whether the prices of a combination in a currency other than the default one are converted
 * from it: a combination without a price row in that currency is, like one flagged so.
 */
final readonly class CombinationExchangeRate
{
    /**
     * @param list<int> $saleElementIds
     */
    public function allFollow(array $saleElementIds, int $currencyId): bool
    {
        return !ProductPriceQuery::create()
            ->filterByProductSaleElementsId($saleElementIds, Criteria::IN)
            ->filterByCurrencyId($currencyId)
            ->filterByFromDefaultCurrency(false)
            ->exists();
    }

    /**
     * The flag a save of the grid writes for a combination, the box left as it was shown: a
     * combination that followed the rate keeps following it unless its amounts were retyped.
     *
     * @param mixed $price     what the grid posted for the price
     * @param mixed $salePrice what the grid posted for the sale price
     */
    public function kept(ProductSaleElements $saleElements, Currency $currency, mixed $price, mixed $salePrice): bool
    {
        $stored = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($saleElements->getId())
            ->filterByCurrencyId($currency->getId())
            ->findOne();

        if (null !== $stored && !$stored->getFromDefaultCurrency()) {
            return false;
        }

        // The amounts the grid showed: the converted ones.
        try {
            $shown = $saleElements->getPricesByCurrency($currency);
        } catch (PropelException $databaseFailure) {
            throw $databaseFailure;
        } catch (\RuntimeException) {
            return self::isBlank($price) && self::isBlank($salePrice);
        }

        return self::isUnchanged($price, (float) $shown->getPrice()) && self::isUnchanged($salePrice, (float) $shown->getPromoPrice());
    }

    private static function isBlank(mixed $posted): bool
    {
        return !\is_scalar($posted) || '' === trim((string) $posted);
    }

    private static function isUnchanged(mixed $posted, float $shown): bool
    {
        return self::isBlank($posted) || abs((float) $posted - $shown) < 0.000001;
    }
}
