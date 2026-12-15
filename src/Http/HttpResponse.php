<?php

declare(strict_types=1);

namespace OhnPay\Http;

/** What a `Transport` got back from the server. */
final class HttpResponse
{
    private int $status;

    /** @var array<string, string> */
    private array $headers;

    private string $body;

    /** @param array<string, string> $headers */
    public function __construct(int $status, array $headers, string $body)
    {
        $this->status = $status;
        $this->headers = array_change_key_case($headers, CASE_LOWER);
        $this->body = $body;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /** A header by name in any case, or null. */
    public function getHeader(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function getBody(): string
    {
        return $this->body;
    }
}
