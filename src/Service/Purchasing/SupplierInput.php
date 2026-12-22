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

namespace BackOfficeDefaultTwigBundle\Service\Purchasing;

use Symfony\Component\HttpFoundation\Request;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Supplier\SupplierContactData;
use Thelia\Domain\Purchasing\Supplier\SupplierData;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkData;

/**
 * Reads the fields of the supplier screens. Every value is checked again by the supplier
 * services: a field the screen disables is still read and checked here, never trusted.
 */
final class SupplierInput
{
    /**
     * The minimum order and the free shipping amount are purchase figures: they are only read when
     * the administrator may see them (the sheet does not post them otherwise), else the stored ones are kept.
     * The sending time is read only on a core that has it; an empty one keeps the stored hour.
     */
    public static function supplier(Request $request, bool $active = true, bool $mayWriteAmounts = true, ?string $storedMinimum = null, ?string $storedFreeShipping = null, bool $withSendingTime = false): SupplierData
    {
        $input = $request->request;

        $arguments = [
            'name' => (string) $input->get('name', ''),
            'active' => $active,
            'orderEmail' => self::text($input->get('order_email')),
            'address1' => self::text($input->get('address1')),
            'address2' => self::text($input->get('address2')),
            'zipcode' => self::text($input->get('zipcode')),
            'city' => self::text($input->get('city')),
            'countryId' => self::positiveInt($input->get('country_id')),
            'phone' => self::text($input->get('phone')),
            'currencyId' => self::positiveInt($input->get('currency_id')),
            'leadTimeDays' => self::wholeNumber($input->get('lead_time_days'), 'leadTimeDays'),
            'minimumOrderAmount' => $mayWriteAmounts && $input->has('minimum_order_amount') ? self::text($input->get('minimum_order_amount')) : $storedMinimum,
            'freeShippingAmount' => $mayWriteAmounts && $input->has('free_shipping_amount') ? self::text($input->get('free_shipping_amount')) : $storedFreeShipping,
            'paymentTerms' => self::text($input->get('payment_terms')),
            'note' => self::text($input->get('note')),
            'sendingMode' => SupplierSendingMode::fromStored((string) $input->get('sending_mode', SupplierSendingMode::Manual->value)),
        ];

        // The argument only exists on a core that sends the sales once a day: the analysis against
        // the published core would name it unknown, so the arguments are handed over untyped.
        if ($withSendingTime) {
            $arguments['sendingTime'] = self::text($input->get('sending_time'));
        }

        return new SupplierData(...self::untyped($arguments));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private static function untyped(array $arguments): array
    {
        return $arguments;
    }

    public static function contact(Request $request): SupplierContactData
    {
        $input = $request->request;

        return new SupplierContactData(
            name: (string) $input->get('contact_name', ''),
            role: self::text($input->get('contact_role')),
            email: self::text($input->get('contact_email')),
            phone: self::text($input->get('contact_phone')),
        );
    }

    public static function date(Request $request, string $field): \DateTimeImmutable
    {
        $value = (string) $request->request->get($field, '');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new InvalidSupplierDataException('A closure needs a first and a last day.', $field);
        }

        return $date;
    }

    /**
     * The fields of one link, named `<field>[<key>]`. The price is only read when the
     * administrator may write the purchase prices and the form sent it (a profile that may not see
     * the field does not get it); otherwise the one already stored is kept.
     */
    public static function link(Request $request, string $key, ?string $storedPrice, bool $mayWritePrice): SupplierLinkData
    {
        $value = static function (string $field) use ($request, $key): mixed {
            $values = $request->request->all($field);

            return $values[$key] ?? null;
        };

        return new SupplierLinkData(
            supplierRef: self::text($value('supplier_ref')),
            price: $mayWritePrice && \array_key_exists($key, $request->request->all('price')) ? self::text($value('price')) : $storedPrice,
            packQuantity: self::decimal($value('pack_quantity'), 'packQuantity'),
            minimumQuantity: self::decimal($value('minimum_quantity'), 'minimumQuantity'),
            leadTimeDays: self::wholeNumber($value('lead_time_days'), 'leadTimeDays'),
            doNotReorder: \in_array((string) $value('do_not_reorder'), ['1', 'on'], true),
        );
    }

    private static function text(mixed $value): ?string
    {
        $value = \is_scalar($value) ? trim((string) $value) : '';

        return '' === $value ? null : $value;
    }

    private static function positiveInt(mixed $value): ?int
    {
        $value = (int) (\is_scalar($value) ? $value : 0);

        return $value > 0 ? $value : null;
    }

    private static function wholeNumber(mixed $value, string $field): ?int
    {
        $text = self::text($value);

        if (null === $text) {
            return null;
        }

        if (1 === preg_match('/^-\d+$/', $text)) {
            throw new InvalidSupplierDataException('A lead time cannot be negative.', $field);
        }

        if (!ctype_digit($text)) {
            throw new InvalidSupplierDataException('A number of days is a whole number.', $field);
        }

        return (int) $text;
    }

    private static function decimal(mixed $value, string $field): ?float
    {
        $text = self::text($value);

        if (null === $text) {
            return null;
        }

        $text = str_replace(',', '.', $text);

        if (!is_numeric($text)) {
            throw new InvalidSupplierDataException('A quantity must be a number.', $field);
        }

        return (float) $text;
    }
}
