<?php

declare(strict_types=1);

namespace OhnPay;

use OhnPay\Exception\InvalidRequestException;
use OhnPay\Http\ApiClient;
use OhnPay\Http\CurlTransport;
use OhnPay\Http\Transport;

/**
 * Client of the Ohnpay Merchant API. It signs every request with the store's
 * secret key, so it belongs on your server only.
 *
 *     $ohnpay = new Client($apiKey, $secretKey);
 *     $order = $ohnpay->orders->create(['orderId' => 'A001', 'amount' => '500.00']);
 */
final class Client
{
    private const BASE_URLS = [
        'live_' => 'https://api.ohnpay.com/v1',
        'test_' => 'https://sandbox-api.ohnpay.com/v1',
    ];

    private const DEFAULT_TIMEOUT_MS = 10000;

    private const DEFAULT_MAX_RETRIES = 2;

    public Orders $orders;

    public PayOptions $payOptions;

    public SiteConnection $siteConnection;

    /**
     * Options:
     *
     * - `baseUrl`: another server, such as a local merchant-api. Include `/v1`.
     * - `timeoutMs`: per attempt, default 10000.
     * - `maxRetries`: extra attempts after a network error, 5xx or 429, for reads,
     *   `orders->create` and `orders->refunds->create` only. Default 2.
     * - `transport`: your own `OhnPay\Http\Transport`.
     * - `sleep`: waits the given milliseconds between attempts, for tests.
     *
     * @param string $apiKey `live_…` for Live, `test_…` for Sandbox. The prefix picks the server.
     * @param array{baseUrl?: string, timeoutMs?: int, maxRetries?: int, transport?: Transport, sleep?: callable(int): void} $options
     */
    public function __construct(string $apiKey, string $secretKey, array $options = [])
    {
        // Also keeps a pasted line break out of the request headers.
        if (preg_match('/^[\x21-\x7e]+$/D', $apiKey) !== 1) {
            throw new InvalidRequestException('apiKey must be a non-empty key without spaces');
        }
        if ($secretKey === '') {
            throw new InvalidRequestException('secretKey is required');
        }

        $api = new ApiClient(
            $apiKey,
            $secretKey,
            $options['baseUrl'] ?? self::baseUrlForKey($apiKey),
            $options['timeoutMs'] ?? self::DEFAULT_TIMEOUT_MS,
            $options['maxRetries'] ?? self::DEFAULT_MAX_RETRIES,
            $options['transport'] ?? new CurlTransport(),
            $options['sleep'] ?? static function (int $ms): void {
                usleep($ms * 1000);
            }
        );

        $this->orders = new Orders($api);
        $this->payOptions = new PayOptions($api);
        $this->siteConnection = new SiteConnection($api);
    }

    private static function baseUrlForKey(string $apiKey): string
    {
        $baseUrl = self::BASE_URLS[substr($apiKey, 0, 5)] ?? null;
        if ($baseUrl === null) {
            throw new InvalidRequestException(
                'apiKey must start with live_ or test_; pass baseUrl to use another server'
            );
        }

        return $baseUrl;
    }
}
