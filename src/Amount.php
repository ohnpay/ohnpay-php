<?php

declare(strict_types=1);

namespace OhnPay;

use OhnPay\Exception\InvalidRequestException;

/**
 * Checks amounts before they are sent. An amount is a 2-decimal string such as
 * `"1500.00"`, never an int or a float, and the SDK never rounds one.
 *
 * @internal
 */
final class Amount
{
    /** @param array<string, mixed> $params */
    public static function assertOrder(array $params): void
    {
        self::assertOptional('amount', $params['amount'] ?? null);
        self::assertOptional('fee', $params['fee'] ?? null);

        $products = $params['products'] ?? [];
        if (!is_array($products)) {
            throw new InvalidRequestException('products must be a list');
        }
        foreach ($products as $index => $product) {
            $price = is_array($product) ? $product['pricePerUnit'] ?? null : null;
            self::assertOptional("products[{$index}].pricePerUnit", $price);
        }
    }

    /** @param array<string, mixed> $params */
    public static function assertRefund(array $params): void
    {
        if (!isset($params['amount'])) {
            throw new InvalidRequestException('amount is required, such as "200.00"');
        }

        self::assertOptional('amount', $params['amount']);
    }

    /** @param mixed $value */
    private static function assertOptional(string $field, $value): void
    {
        if ($value === null) {
            return;
        }
        if (is_string($value) && preg_match('/^\d+\.\d{2}$/D', $value) === 1) {
            return;
        }

        throw new InvalidRequestException(
            "{$field} must be a string with 2 decimals, such as \"1500.00\"; got " . json_encode($value)
        );
    }
}
