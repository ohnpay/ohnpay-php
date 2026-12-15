<?php

declare(strict_types=1);

namespace OhnPay\Tests;

use OhnPay\Exception\SignatureException;
use OhnPay\Webhook;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    private const SECRET = 'd2ViaG9vay1zZWNyZXQ';
    private const NOW = 1793520600;
    private const BODY = '{"mode":"test","note":"ไทย"}';

    /** From `openssl dgst -sha256 -hmac`, not from this SDK. */
    private const HEADER = 't=1793520600,v1=28bd2cb4cff6284fca54d050c14c1c920d6351ec10f7332bacf87a56cabb661b';

    public function testReturnsTheEvent(): void
    {
        $event = Webhook::verify(self::BODY, self::HEADER, self::SECRET, ['now' => self::NOW, 'expectedMode' => 'test']);

        self::assertSame(['mode' => 'test', 'note' => 'ไทย'], $event);
    }

    public function testAcceptsAnyMatchingV1AndSkipsUnknownParts(): void
    {
        $header = 'v2=future, v1=' . str_repeat('0', 64) . ', ' . self::HEADER;

        self::assertNotEmpty(Webhook::verify(self::BODY, $header, self::SECRET, ['now' => self::NOW]));
    }

    public function testAcceptsFiveMinutesEitherWay(): void
    {
        foreach ([-300, 300] as $gap) {
            self::assertNotEmpty(Webhook::verify(self::BODY, self::HEADER, self::SECRET, ['now' => self::NOW + $gap]));
        }
    }

    /** @return array<string, array{string, ?string, string, array<string, mixed>}> */
    public function refusals(): array
    {
        $notJson = 't=1793520600,v1=' . hash_hmac('sha256', '1793520600.hello', self::SECRET);
        $emptySecret = 't=1793520600,v1=' . hash_hmac('sha256', '1793520600.' . self::BODY, '');

        return [
            'changed body' => [self::BODY . ' ', self::HEADER, self::SECRET, []],
            'wrong secret' => [self::BODY, self::HEADER, 'other', []],
            'empty secret' => [self::BODY, $emptySecret, '', []],
            'too old' => [self::BODY, self::HEADER, self::SECRET, ['now' => self::NOW + 301]],
            'too new' => [self::BODY, self::HEADER, self::SECRET, ['now' => self::NOW - 301]],
            'no header' => [self::BODY, null, self::SECRET, []],
            'no v1' => [self::BODY, 't=1793520600', self::SECRET, []],
            'no t' => [self::BODY, 'v1=' . str_repeat('a', 64), self::SECRET, []],
            'uppercase' => [self::BODY, strtoupper(self::HEADER), self::SECRET, []],
            'other mode' => [self::BODY, self::HEADER, self::SECRET, ['expectedMode' => 'live']],
            'not JSON' => ['hello', $notJson, self::SECRET, []],
        ];
    }

    /**
     * @dataProvider refusals
     *
     * @param array<string, mixed> $options
     */
    public function testRefuses(string $body, ?string $header, string $secret, array $options): void
    {
        $this->expectException(SignatureException::class);

        Webhook::verify($body, $header, $secret, $options + ['now' => self::NOW]);
    }
}
