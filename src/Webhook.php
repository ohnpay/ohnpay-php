<?php

declare(strict_types=1);

namespace OhnPay;

use OhnPay\Exception\SignatureException;

/** Checks that a webhook came from Ohnpay. Needs no `Client`. */
final class Webhook
{
    private const DEFAULT_TOLERANCE_SECONDS = 300;

    /**
     * Check `X-Ohnpay-Signature: t=…,v1=…` against the raw body and return the Event.
     *
     *     $event = Webhook::verify(
     *         file_get_contents('php://input'),
     *         $_SERVER['HTTP_X_OHNPAY_SIGNATURE'] ?? null,
     *         $webhookSecret
     *     );
     *
     * Passing proves the Event came from Ohnpay. You still dedupe on `eventId`, and
     * confirm with `orders->retrieve` before you ship.
     *
     * Options: `expectedMode` (`live` or `test`) refuses an Event of the other mode;
     * `toleranceSeconds` is the largest gap between `t` and now, default 300; `now`
     * is the current Unix time, for tests.
     *
     * @param string $rawBody The request body exactly as received, not decoded JSON.
     * @param string $webhookSecret The webhook secret, not the API secret key.
     * @param array{expectedMode?: string, toleranceSeconds?: int, now?: int} $options
     *
     * @return array<string, mixed>
     *
     * @throws SignatureException
     */
    public static function verify(
        string $rawBody,
        ?string $signatureHeader,
        string $webhookSecret,
        array $options = []
    ): array {
        // An empty secret would accept a signature anyone can compute.
        if ($webhookSecret === '') {
            throw new SignatureException('webhookSecret is empty');
        }

        [$timestamp, $signatures] = self::parseHeader($signatureHeader ?? '');

        $now = $options['now'] ?? time();
        $tolerance = $options['toleranceSeconds'] ?? self::DEFAULT_TOLERANCE_SECONDS;
        if (abs($now - (int) $timestamp) > $tolerance) {
            throw new SignatureException('Webhook timestamp is outside the tolerance');
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $webhookSecret);
        if (!self::anyMatches($signatures, $expected)) {
            throw new SignatureException('Webhook signature does not match');
        }

        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new SignatureException('Webhook body is not a JSON object');
        }

        $expectedMode = $options['expectedMode'] ?? null;
        if ($expectedMode !== null && ($event['mode'] ?? null) !== $expectedMode) {
            throw new SignatureException("Webhook is not for mode {$expectedMode}");
        }

        return $event;
    }

    /**
     * Parse `t=…,v1=…`. Unknown parts are skipped, so a future scheme can be added beside `v1`.
     *
     * @return array{string, list<string>}
     */
    private static function parseHeader(string $header): array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $part = trim($part);

            if (preg_match('/^t=(\d{1,12})$/D', $part, $match) === 1) {
                $timestamp = $match[1];
            }
            if (preg_match('/^v1=([0-9a-f]{64})$/D', $part, $match) === 1) {
                $signatures[] = $match[1];
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw new SignatureException('Missing or malformed X-Ohnpay-Signature header');
        }

        return [$timestamp, $signatures];
    }

    /** @param list<string> $signatures */
    private static function anyMatches(array $signatures, string $expected): bool
    {
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
