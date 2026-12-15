<?php

declare(strict_types=1);

namespace OhnPay;

use OhnPay\Exception\ApiException;
use OhnPay\Exception\ConnectionException;
use OhnPay\Exception\InvalidRequestException;
use OhnPay\Exception\SiteConnectException;
use OhnPay\Http\ApiClient;
use OhnPay\Http\CurlTransport;
use OhnPay\Http\Transport;

/**
 * Connects a store plugin's site to an Ohnpay store with one button, so nobody
 * copies keys by hand. Two steps, on either side of a visit to the Ohnpay dashboard:
 *
 *     $connect = new SiteConnect('live');
 *
 *     // The admin pressed "Connect": keep $pending on the server, then redirect.
 *     $pending = $connect->start([
 *         'platform' => 'woocommerce',
 *         'siteUrl' => 'https://shop.example',
 *         'returnUrl' => 'https://shop.example/wp-admin/admin.php?page=ohnpay',
 *     ]);
 *     header('Location: ' . $pending['url']);
 *
 *     // The browser came back to returnUrl: forget $pending, then finish.
 *     $credentials = $connect->finish($_GET, $pending);
 *
 * To give the key up again, call `$client->siteConnection->disconnect()`.
 */
final class SiteConnect
{
    private const DASHBOARD_URL = 'https://dashboard.ohnpay.com';

    private const API_URLS = [
        'live' => 'https://api.ohnpay.com/v1',
        'test' => 'https://sandbox-api.ohnpay.com/v1',
    ];

    private const DEFAULT_TIMEOUT_MS = 10000;

    /** How long the admin may take on the dashboard. */
    private const PENDING_SECONDS = 900;

    private const CREDENTIAL_FIELDS = [
        'apiKey',
        'secretKey',
        'webhookSecret',
        'siteConnectionId',
        'merchantId',
        'mode',
    ];

    private string $mode;

    private string $dashboardUrl;

    private ApiClient $api;

    /**
     * Options:
     *
     * - `dashboardUrl` and `baseUrl`: another dashboard and API server, such as
     *   local ones. Include `/v1` in `baseUrl`. Set both or neither.
     * - `timeoutMs`: default 10000.
     * - `transport`: your own `OhnPay\Http\Transport`.
     *
     * @param string $mode `live` or `test`.
     * @param array{dashboardUrl?: string, baseUrl?: string, timeoutMs?: int, transport?: Transport} $options
     */
    public function __construct(string $mode, array $options = [])
    {
        if (!isset(self::API_URLS[$mode])) {
            throw new InvalidRequestException('mode must be live or test');
        }

        $this->mode = $mode;
        $this->dashboardUrl = rtrim($options['dashboardUrl'] ?? self::DASHBOARD_URL, '/');
        // Unsigned, as the site has no key yet. Never retried: a code sent twice ends the connection it made.
        $this->api = new ApiClient(
            null,
            null,
            $options['baseUrl'] ?? self::API_URLS[$mode],
            $options['timeoutMs'] ?? self::DEFAULT_TIMEOUT_MS,
            0,
            $options['transport'] ?? new CurlTransport(),
            static function (int $ms): void {
            }
        );
    }

    /**
     * Begin a connection. Redirect the admin to `url`, and keep the whole array on
     * the server, tied to the admin who pressed the button: `codeVerifier` proves
     * the exchange is yours, so never put it in a cookie, a form or a URL.
     *
     * @param array<string, mixed> $params `platform` (`woocommerce` or `whmcs`), `siteUrl` and `returnUrl`,
     *     which is on the same origin as `siteUrl` and may have a query.
     *
     * @return array{url: string, state: string, codeVerifier: string, returnUrl: string, expiresAt: int}
     */
    public function start(array $params): array
    {
        $platform = self::text($params, 'platform');
        $siteUrl = self::text($params, 'siteUrl');
        $returnUrl = self::text($params, 'returnUrl');
        foreach (['platform' => $platform, 'siteUrl' => $siteUrl, 'returnUrl' => $returnUrl] as $field => $value) {
            if ($value === '') {
                throw new InvalidRequestException("{$field} is required");
            }
        }

        // The dashboard wants a state that starts with a letter.
        $state = 's' . bin2hex(random_bytes(24));
        $codeVerifier = self::base64Url(random_bytes(32));

        $query = http_build_query([
            'platform' => $platform,
            'mode' => $this->mode,
            'siteUrl' => $siteUrl,
            'returnUrl' => $returnUrl,
            'state' => $state,
            'codeChallenge' => self::base64Url(hash('sha256', $codeVerifier, true)),
            'codeChallengeMethod' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        return [
            'url' => $this->dashboardUrl . '/connect/site?' . $query,
            'state' => $state,
            'codeVerifier' => $codeVerifier,
            'returnUrl' => $returnUrl,
            'expiresAt' => time() + self::PENDING_SECONDS,
        ];
    }

    /**
     * End a connection: check that the browser brings back the `state` of `start`,
     * then exchange the one-time code for the site's own credentials. Ohnpay
     * returns the secrets this once, so store them before anything else.
     *
     * Delete your copy of `$pending` before you call this, and never call it again
     * for the same visit. When it throws, the admin presses "Connect" again.
     *
     * @param array<mixed> $query The query of the request to `returnUrl`, such as `$_GET`.
     * @param array<mixed> $pending What `start` returned.
     *
     * @return array{apiKey: string, secretKey: string, webhookSecret: string, siteConnectionId: string, merchantId: string, mode: string}
     *
     * @throws SiteConnectException when the visit is not the one `start` began, took too long, or was refused.
     * @throws ApiException `INVALID_CODE` when Ohnpay does not take the code.
     * @throws ConnectionException when no answer came back.
     */
    public function finish(array $query, array $pending): array
    {
        $this->checkState($query, $pending);

        $error = self::text($query, 'error');
        if ($error === SiteConnectException::ACCESS_DENIED) {
            throw new SiteConnectException('The store Owner did not allow the connection', $error);
        }

        $code = self::text($query, 'code');
        if ($error !== '' || $code === '') {
            throw new SiteConnectException(
                'Ohnpay sent no code back',
                SiteConnectException::INVALID_RESPONSE
            );
        }

        return $this->checkCredentials($this->api->post('/site-connections/exchange', [
            'code' => $code,
            'codeVerifier' => self::text($pending, 'codeVerifier'),
            'returnUrl' => self::text($pending, 'returnUrl'),
        ], false));
    }

    /**
     * Without this, another person's link could connect the site to their store.
     *
     * @param array<mixed> $query
     * @param array<mixed> $pending
     */
    private function checkState(array $query, array $pending): void
    {
        $expected = self::text($pending, 'state');
        if ($expected === '' || !hash_equals($expected, self::text($query, 'state'))) {
            throw new SiteConnectException(
                'This is not the connection the site began',
                SiteConnectException::STATE_MISMATCH
            );
        }

        $expiresAt = $pending['expiresAt'] ?? null;
        if (!is_int($expiresAt) || $expiresAt <= time()) {
            throw new SiteConnectException('The connection took too long', SiteConnectException::EXPIRED);
        }
    }

    /**
     * @param array<mixed> $data
     *
     * @return array{apiKey: string, secretKey: string, webhookSecret: string, siteConnectionId: string, merchantId: string, mode: string}
     */
    private function checkCredentials(array $data): array
    {
        $credentials = [];
        foreach (self::CREDENTIAL_FIELDS as $field) {
            $credentials[$field] = self::text($data, $field);
        }

        // Taking a Sandbox key for a Live one would let an Order be paid with test slips.
        if (in_array('', $credentials, true) || $credentials['mode'] !== $this->mode) {
            throw new SiteConnectException(
                'Ohnpay answered with credentials this site cannot use',
                SiteConnectException::INVALID_RESPONSE
            );
        }

        return $credentials;
    }

    /**
     * A text field, or '' when it is missing or not text: `?state[]=` is an array in PHP.
     *
     * @param array<mixed> $values
     */
    private static function text(array $values, string $field): string
    {
        $value = $values[$field] ?? null;

        return is_string($value) ? $value : '';
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
