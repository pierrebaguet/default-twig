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

namespace BackOfficeDefaultTwigBundle\Form\Product;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Model\ProductQuery;

/**
 * A product reference is the one of a single product: said before the write, which would
 * otherwise fail on the unique index as an internal error.
 */
final class FreeProductReference
{
    public const string MESSAGE = 'Another product already uses the reference "%ref%": choose another one.';

    public static function constraint(TranslatorInterface $translator): Callback
    {
        return new Callback(static function (mixed $value, ExecutionContextInterface $context) use ($translator): void {
            $reference = trim((string) $value);
            if ('' === $reference) {
                return;
            }

            // The product being modified keeps its own reference; a creation and a clone have none.
            $form = $context->getRoot();
            $productId = $form instanceof FormInterface && $form->has('id') ? (int) $form->get('id')->getData() : 0;

            $query = ProductQuery::create()->filterByRef($reference, Criteria::EQUAL);
            if ($productId > 0) {
                $query->filterById($productId, Criteria::NOT_EQUAL);
            }

            if ($query->exists()) {
                $context->addViolation($translator->trans(self::MESSAGE, ['%ref%' => $reference]));
            }
        });
    }
}
