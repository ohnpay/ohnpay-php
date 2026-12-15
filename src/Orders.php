<?php

declare(strict_types=1);

namespace OhnPay;

use OhnPay\Exception\InvalidRequestException;
use OhnPay\Http\ApiClient;

/**
 * Orders of the Merchant API: `$ohnpay->orders`.
 *
 * Every method returns the API's data as an array. Ohnpay adds fields and enum
 * values without a new API version, so ignore the ones you do not know.
 */
final class Orders
{
    public OrderRefunds $refunds;

    public OrderWebhooks $webhooks;

    private ApiClient $api;

    /** @internal */
    public function __construct(ApiClient $api)
    {
        $this->api = $api;
        $this->refunds = new OrderRefunds($api);
        $this->webhooks = new OrderWebhooks($api);
    }

    /**
     * Create an Order and its `paymentUrl`. Sending the same `orderId` with the same
     * body returns the same Order, which is why this call retries safely; a
     * different body throws `ConflictException` with `ORDER_ID_CONFLICT`.
     *
     * @param array<string, mixed> $params `orderId`, and `amount` or `products`. Amounts are 2-decimal strings.
     *
     * @return array<string, mixed>
     */
    public function create(array $params): array
    {
        Amount::assertOrder($params);

        return $this->api->post('/orders', $params, true);
    }

    /**
     * Read an Order by Transaction ID. Confirm payment with this before you ship.
     *
     * @return array<string, mixed>
     */
    public function retrieve(string $transactionId): array
    {
        return $this->api->get(self::path($transactionId));
    }

    /**
     * Read an Order by your own Order ID, when the Transaction ID was lost.
     *
     * @return array<string, mixed>
     */
    public function retrieveByOrderId(string $orderId): array
    {
        if ($orderId === '') {
            throw new InvalidRequestException('orderId must be a non-empty string');
        }

        return $this->api->get('/orders', ['orderId' => $orderId]);
    }

    /**
     * Cancel an Order in `PENDING` or `REVIEW`. Cancelling in `REVIEW` means the
     * customer already transferred: refund them outside Ohnpay.
     *
     * @return array<string, mixed>
     */
    public function cancel(string $transactionId): array
    {
        return $this->api->post(self::path($transactionId) . '/cancel', null, false);
    }

    /**
     * Decide an Order in `REVIEW`: a real slip whose amount did not match.
     *
     * @param array<string, mixed> $params `decision` (`APPROVE` or `REJECT`) and an optional `note`.
     *
     * @return array<string, mixed>
     */
    public function review(string $transactionId, array $params): array
    {
        return $this->api->post(self::path($transactionId) . '/review', $params, false);
    }

    /** @internal Path of one Order. */
    public static function path(string $transactionId): string
    {
        // `.` and `..` survive encoding, and a server or proxy would resolve them to another route.
        if (in_array($transactionId, ['', '.', '..'], true)) {
            throw new InvalidRequestException('transactionId must be an ID such as txn_…');
        }

        return '/orders/' . rawurlencode($transactionId);
    }
}
