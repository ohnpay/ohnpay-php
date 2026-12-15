<?php

declare(strict_types=1);

namespace OhnPay\Tests;

use OhnPay\Http\HttpResponse;
use OhnPay\Http\Transport;

/** Records each request and answers from a list in order; the last answer repeats. */
final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    public array $requests = [];

    /** @var list<HttpResponse|\Exception> */
    private array $answers;

    /** @param HttpResponse|\Exception ...$answers */
    public function __construct(...$answers)
    {
        $this->answers = $answers;
    }

    public function send(string $method, string $url, array $headers, string $body, int $timeoutMs): HttpResponse
    {
        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
        ];

        $answer = $this->answers[min(count($this->requests), count($this->answers)) - 1];
        if ($answer instanceof \Exception) {
            throw $answer;
        }

        return $answer;
    }

    /** @param array<mixed> $data */
    public static function ok(array $data): HttpResponse
    {
        return new HttpResponse(200, [], (string) json_encode(['success' => true, 'data' => $data]));
    }

    /** @param array<string, string> $headers */
    public static function fail(int $status, string $code, array $headers = []): HttpResponse
    {
        $error = ['code' => $code, 'message' => "{$code} message", 'requestId' => 'req_test'];

        return new HttpResponse($status, $headers, (string) json_encode(['success' => false, 'error' => $error]));
    }
}
