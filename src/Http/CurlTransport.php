<?php

declare(strict_types=1);

namespace OhnPay\Http;

use OhnPay\Exception\ConnectionException;

/** The default `Transport`, on PHP's curl extension. */
final class CurlTransport implements Transport
{
    public function send(string $method, string $url, array $headers, string $body, int $timeoutMs): HttpResponse
    {
        $handle = curl_init();
        $responseHeaders = [];

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => self::headerLines($headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            // Without this, timeouts under a second fail at once on some systems.
            CURLOPT_NOSIGNAL => true,
            // Never carry signed headers to another address; a 3xx becomes an error.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ];
        if ($body !== '') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        // @phpstan-ignore argument.type (curl itself refuses an empty URL or method)
        curl_setopt_array($handle, $options);
        $responseBody = curl_exec($handle);

        if (!is_string($responseBody)) {
            throw new ConnectionException(
                'Could not reach Ohnpay: ' . curl_error($handle),
                curl_errno($handle)
            );
        }

        return new HttpResponse(
            (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            $responseHeaders,
            $responseBody
        );
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<string>
     */
    private static function headerLines(array $headers): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return $lines;
    }
}
