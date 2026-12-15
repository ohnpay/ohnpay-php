<?php

declare(strict_types=1);

namespace OhnPay\Http;

use OhnPay\Exception\ConnectionException;

/**
 * Sends one HTTP request. `CurlTransport` is the default; write your own to use
 * the HTTP client of your platform, such as `wp_remote_request` on WordPress.
 *
 * An implementation must send the URL and body byte for byte, because both are
 * signed, must verify TLS certificates, and must never follow redirects.
 */
interface Transport
{
    /**
     * @param array<string, string> $headers
     *
     * @throws ConnectionException when no answer came back. An HTTP error status is an answer, not an exception.
     */
    public function send(string $method, string $url, array $headers, string $body, int $timeoutMs): HttpResponse;
}
