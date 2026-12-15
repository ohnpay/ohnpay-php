<?php

declare(strict_types=1);

namespace OhnPay;

use OhnPay\Http\ApiClient;

/** What the store can take in a new Order: `$ohnpay->payOptions`. */
final class PayOptions
{
    private ApiClient $api;

    /** @internal */
    public function __construct(ApiClient $api)
    {
        $this->api = $api;
    }

    /**
     * `acceptingOrders`, the `totalAmount` `limits`, and each Pay option
     * `orders->create` accepts in `paymentMethods`. Caching it for a few minutes is fine.
     *
     * @return array<string, mixed>
     */
    public function list(): array
    {
        return $this->api->get('/pay-options');
    }
}
