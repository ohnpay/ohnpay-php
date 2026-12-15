<?php

declare(strict_types=1);

namespace OhnPay;

use OhnPay\Http\ApiClient;

/** Webhook history of one Order: `$ohnpay->orders->webhooks`. */
final class OrderWebhooks
{
    private ApiClient $api;

    /** @internal */
    public function __construct(ApiClient $api)
    {
        $this->api = $api;
    }

    /**
     * Every delivery attempt of the Order's Events, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $transactionId): array
    {
        return array_values($this->api->get(Orders::path($transactionId) . '/webhooks'));
    }

    /**
     * Queue the Order's latest Event again (same `eventId`, same payload). The API
     * allows 5 per minute per Order, so the SDK does not retry it.
     *
     * @return array<string, mixed>
     */
    public function resend(string $transactionId): array
    {
        return $this->api->post(Orders::path($transactionId) . '/webhooks/resend', null, false);
    }
}
