<?php

declare(strict_types=1);

namespace OhnPay\Http;

use OhnPay\Exception\ApiException;
use OhnPay\Exception\AuthenticationException;
use OhnPay\Exception\ConflictException;
use OhnPay\Exception\ConnectionException;
use OhnPay\Exception\InvalidRequestException;
use OhnPay\Exception\PermissionException;
use OhnPay\Exception\RateLimitException;
use OhnPay\Exception\RefundLimitException;
use OhnPay\Version;

/**
 * Signs, sends and retries Merchant API requests, and turns the answer into data
 * or an exception.
 *
 * @internal Use `OhnPay\Client`.
 */
final class ApiClient
{
    /** Longest `Retry-After` the SDK waits for itself; a longer one is the caller's decision. */
    private const MAX_RETRY_AFTER_SECONDS = 60;

    private const BASE_RETRY_DELAY_MS = 500;

    private ?string $apiKey;

    private ?string $secretKey;

    private string $baseUrl;

    private int $timeoutMs;

    private int $maxRetries;

    private Transport $transport;

    /** @var callable(int): void */
    private $sleep;

    /**
     * @param string|null $apiKey Null with a null `$secretKey` sends requests unsigned, for the one route that takes them.
     * @param callable(int): void $sleep Waits the given milliseconds.
     */
    public function __construct(
        ?string $apiKey,
        ?string $secretKey,
        string $baseUrl,
        int $timeoutMs,
        int $maxRetries,
        Transport $transport,
        callable $sleep
    ) {
        $this->apiKey = $apiKey;
        $this->secretKey = $secretKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeoutMs = $timeoutMs;
        $this->maxRetries = $maxRetries;
        $this->transport = $transport;
        $this->sleep = $sleep;
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<mixed>
     */
    public function get(string $path, array $query = []): array
    {
        $suffix = $query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $this->request('GET', $path . $suffix, '', [], true);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     * @param bool $retryable Only for requests the API dedupes: creating an Order or a Refund.
     *
     * @return array<mixed>
     */
    public function post(string $path, ?array $body, bool $retryable, array $headers = []): array
    {
        return $this->request('POST', $path, $body === null ? '' : self::encode($body), $headers, $retryable);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, string $rawBody, array $headers, bool $retryable): array
    {
        $url = $this->baseUrl . $path;

        for ($attempt = 0; ; $attempt++) {
            try {
                return $this->send($method, $url, $rawBody, $headers);
            } catch (ConnectionException | ApiException $error) {
                $retriesLeft = $retryable && $attempt < $this->maxRetries;
                $delayMs = $retriesLeft ? self::retryDelayMs($error, $attempt) : null;

                if ($delayMs === null) {
                    throw $error;
                }
            }

            ($this->sleep)($delayMs);
        }
    }

    /**
     * @param array<string, string> $extraHeaders
     *
     * @return array<mixed>
     */
    private function send(string $method, string $url, string $rawBody, array $extraHeaders): array
    {
        $headers = $extraHeaders + [
            'Accept' => 'application/json',
            'User-Agent' => 'ohnpay-php/' . Version::CURRENT,
        ];
        if ($this->apiKey !== null && $this->secretKey !== null) {
            // A new timestamp per attempt: a retry signs again instead of replaying an old signature.
            $timestamp = (string) time();
            $headers += [
                'X-Api-Key' => $this->apiKey,
                'X-Timestamp' => $timestamp,
                'X-Signature' => self::sign($this->secretKey, $timestamp, $method, $url, $rawBody),
            ];
        }
        if ($rawBody !== '') {
            $headers['Content-Type'] = 'application/json';
        }

        return self::readAnswer($this->transport->send($method, $url, $headers, $rawBody, $this->timeoutMs));
    }

    /** `X-Signature` of the API: HMAC-SHA256 hex of `{timestamp}.{METHOD}.{path with query}.{rawBody}`. */
    private static function sign(
        string $secretKey,
        string $timestamp,
        string $method,
        string $url,
        string $rawBody
    ): string {
        $query = parse_url($url, PHP_URL_QUERY);
        $path = parse_url($url, PHP_URL_PATH) . (is_string($query) ? '?' . $query : '');

        return hash_hmac('sha256', "{$timestamp}.{$method}.{$path}.{$rawBody}", $secretKey);
    }

    /** @return array<mixed> */
    private static function readAnswer(HttpResponse $response): array
    {
        $envelope = json_decode($response->getBody(), true);
        $status = $response->getStatus();

        $succeeded = $status >= 200 && $status < 300
            && is_array($envelope)
            && ($envelope['success'] ?? null) === true
            && is_array($envelope['data'] ?? null);
        if ($succeeded) {
            return $envelope['data'];
        }

        throw self::apiException($response, $envelope);
    }

    /**
     * The exception that fits the status. An answer without our envelope, such as a proxy's page, gets one too.
     *
     * @param mixed $envelope
     */
    private static function apiException(HttpResponse $response, $envelope): ApiException
    {
        $status = $response->getStatus();
        $error = is_array($envelope) && is_array($envelope['error'] ?? null) ? $envelope['error'] : [];
        $code = is_string($error['code'] ?? null) ? $error['code'] : self::fallbackCode($status);

        $class = self::exceptionClass($status, $code);

        return new $class(
            is_string($error['message'] ?? null) ? $error['message'] : "Ohnpay answered HTTP {$status}",
            $status,
            $code,
            is_string($error['requestId'] ?? null) ? $error['requestId'] : null,
            $error['details'] ?? null,
            self::retryAfterSeconds($response)
        );
    }

    /** @return class-string<ApiException> */
    private static function exceptionClass(int $status, string $code): string
    {
        switch ($status) {
            case 401:
                return AuthenticationException::class;
            case 403:
                return PermissionException::class;
            case 409:
                return ConflictException::class;
            case 429:
                return $code === 'REFUND_LIMIT_EXCEEDED' ? RefundLimitException::class : RateLimitException::class;
            default:
                return ApiException::class;
        }
    }

    private static function fallbackCode(int $status): string
    {
        switch ($status) {
            case 401:
                return 'INVALID_SIGNATURE';
            case 404:
                return 'NOT_FOUND';
            case 429:
                return 'RATE_LIMITED';
            default:
                return 'INTERNAL_ERROR';
        }
    }

    private static function retryAfterSeconds(HttpResponse $response): ?int
    {
        $header = $response->getHeader('retry-after');

        return $header !== null && preg_match('/^\d{1,9}$/D', $header) === 1 ? (int) $header : null;
    }

    /**
     * How long to wait before the next attempt, or null when this failure is not worth retrying.
     *
     * @param ConnectionException|ApiException $error
     */
    private static function retryDelayMs(\Throwable $error, int $attempt): ?int
    {
        if ($error instanceof ApiException) {
            // Refunding once the day turns is the caller's decision, never the SDK's.
            if ($error instanceof RefundLimitException) {
                return null;
            }
            if ($error->getStatus() < 500 && $error->getStatus() !== 429) {
                return null;
            }

            $retryAfter = $error->getRetryAfterSeconds();
            if ($retryAfter !== null) {
                return $retryAfter > self::MAX_RETRY_AFTER_SECONDS ? null : $retryAfter * 1000;
            }
        }

        // Backoff with jitter, so many clients failing together do not retry together.
        $backoff = self::BASE_RETRY_DELAY_MS * (2 ** $attempt);

        return random_int(intdiv($backoff, 2), $backoff);
    }

    /** @param array<string, mixed> $body */
    private static function encode(array $body): string
    {
        // PHP cannot tell an empty object from an empty list; the API wants objects here.
        foreach (['metadata', 'customer'] as $field) {
            if (($body[$field] ?? null) === []) {
                $body[$field] = new \stdClass();
            }
        }

        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new InvalidRequestException('The request cannot be written as JSON: ' . json_last_error_msg());
        }

        return $json;
    }
}
