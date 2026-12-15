<?php

declare(strict_types=1);

namespace OhnPay;

use OhnPay\Exception\InvalidRequestException;
use OhnPay\Http\ApiClient;

/**
 * Refunds of an Order: `$ohnpay->orders->refunds`. Read them on the Order
 * (`refunds`, `refundedAmount`); this asks for a new one.
 */
final class OrderRefunds
{
    private ApiClient $api;

    /** @internal */
    public function __construct(ApiClient $api)
    {
        $this->api = $api;
    }

    /**
     * Ask the store's own Payment provider to give a payment back. Never works for a
     * slip, and needs an API key the Owner turned refunds on for.
     *
     * Answers the Refund as `PENDING`. Learn the result from a verified
     * `order.refunded` webhook or `orders->retrieve`.
     *
     * The same idempotency key with the same body returns the same Refund, so derive
     * it from your own record of the refund and reuse it on every retry. Left out,
     * the SDK makes one that covers only its own retries of this one call.
     *
     * @param array<string, mixed> $params `amount` and an optional `paymentReference`.
     *
     * @return array<string, mixed>
     */
    public function create(string $transactionId, array $params, ?string $idempotencyKey = null): array
    {
        Amount::assertRefund($params);

        $key = $idempotencyKey ?? bin2hex(random_bytes(16));
        if (preg_match('/^[\x21-\x7e]{1,255}$/D', $key) !== 1) {
            throw new InvalidRequestException('idempotencyKey must be 1 to 255 visible ASCII characters');
        }

        return $this->api->post(
            Orders::path($transactionId) . '/refunds',
            $params,
            true,
            ['Idempotency-Key' => $key]
        );
    }
}
