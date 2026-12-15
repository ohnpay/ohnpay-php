<?php

declare(strict_types=1);

namespace OhnPay\Tests;

use OhnPay\Client;
use OhnPay\Exception\ApiException;
use OhnPay\Exception\ConnectionException;
use OhnPay\Exception\InvalidRequestException;
use OhnPay\Exception\SiteConnectException;
use OhnPay\SiteConnect;
use PHPUnit\Framework\TestCase;

final class SiteConnectTest extends TestCase
{
    private const PARAMS = [
        'platform' => 'woocommerce',
        'siteUrl' => 'https://shop.example',
        'returnUrl' => 'https://shop.example/wp-admin/admin.php?page=ohnpay&tab=a%20b',
    ];

    private const CREDENTIALS = [
        'apiKey' => 'live_abc',
        'secretKey' => 'secret',
        'webhookSecret' => 'whsec',
        'siteConnectionId' => 'sic_1',
        'merchantId' => 'mer_1',
        'mode' => 'live',
    ];

    public function testSendsTheAdminToTheDashboard(): void
    {
        $pending = (new SiteConnect('live'))->start(self::PARAMS);

        self::assertStringStartsWith('https://dashboard.ohnpay.com/connect/site?', $pending['url']);
        parse_str((string) parse_url($pending['url'], PHP_URL_QUERY), $query);
        self::assertEquals(self::PARAMS + [
            'mode' => 'live',
            'state' => $pending['state'],
            'codeChallenge' => rtrim(strtr(base64_encode(
                hash('sha256', $pending['codeVerifier'], true)
            ), '+/', '-_'), '='),
            'codeChallengeMethod' => 'S256',
        ], $query);

        // The rules of the connect page, and of PKCE (RFC 7636).
        self::assertMatchesRegularExpression('/^[A-Za-z][\x21-\x7e]{15,255}$/D', $pending['state']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $pending['codeVerifier']);
        self::assertStringNotContainsString($pending['codeVerifier'], $pending['url']);
    }

    public function testEveryStartIsNew(): void
    {
        $connect = new SiteConnect('test');
        $first = $connect->start(self::PARAMS);
        $second = $connect->start(self::PARAMS);

        self::assertNotSame($first['state'], $second['state']);
        self::assertNotSame($first['codeVerifier'], $second['codeVerifier']);
    }

    public function testExchangesTheCodeUnsigned(): void
    {
        $transport = new FakeTransport(FakeTransport::ok(self::CREDENTIALS + ['added' => 'later']));
        $connect = new SiteConnect('live', ['transport' => $transport]);
        $pending = $connect->start(self::PARAMS);

        $credentials = $connect->finish(['page' => 'ohnpay', 'code' => 'abc', 'state' => $pending['state']], $pending);

        self::assertSame(self::CREDENTIALS, $credentials);
        $request = $transport->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.ohnpay.com/v1/site-connections/exchange', $request['url']);
        self::assertSame([
            'code' => 'abc',
            'codeVerifier' => $pending['codeVerifier'],
            'returnUrl' => self::PARAMS['returnUrl'],
        ], json_decode($request['body'], true));
        self::assertSame(['Accept', 'User-Agent', 'Content-Type'], array_keys($request['headers']));
    }

    public function testTheModePicksTheServer(): void
    {
        $transport = new FakeTransport(FakeTransport::ok(['mode' => 'test'] + self::CREDENTIALS));
        $connect = new SiteConnect('test', ['transport' => $transport]);
        $pending = $connect->start(self::PARAMS);

        $connect->finish(['code' => 'abc', 'state' => $pending['state']], $pending);

        self::assertStringContainsString('mode=test', $pending['url']);
        self::assertSame(
            'https://sandbox-api.ohnpay.com/v1/site-connections/exchange',
            $transport->requests[0]['url']
        );
    }

    /**
     * @dataProvider unusableVisits
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $pendingChanges
     */
    public function testRefusesAVisitWithoutSendingTheCode(array $query, array $pendingChanges, string $reason): void
    {
        $transport = new FakeTransport(FakeTransport::ok(self::CREDENTIALS));
        $connect = new SiteConnect('live', ['transport' => $transport]);
        $pending = array_merge($connect->start(self::PARAMS), ['state' => 'the-right-state-123'], $pendingChanges);

        try {
            $connect->finish($query, $pending);
            self::fail('finish should have thrown');
        } catch (SiteConnectException $error) {
            self::assertSame($reason, $error->getReason());
        }

        self::assertSame([], $transport->requests);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, string}> */
    public function unusableVisits(): iterable
    {
        $good = ['code' => 'abc', 'state' => 'the-right-state-123'];

        yield 'another state' => [['state' => 'another'] + $good, [], 'state_mismatch'];
        yield 'no state' => [['code' => 'abc'], [], 'state_mismatch'];
        yield 'a state that is a list' => [['state' => ['the-right-state-123']] + $good, [], 'state_mismatch'];
        yield 'nothing was started' => [['state' => ''] + $good, ['state' => ''], 'state_mismatch'];
        yield 'a refusal with another state' => [['error' => 'access_denied', 'state' => 'x'], [], 'state_mismatch'];
        yield 'too late' => [$good, ['expiresAt' => time() - 1], 'expired'];
        yield 'no expiry kept' => [$good, ['expiresAt' => null], 'expired'];
        yield 'refused' => [['error' => 'access_denied', 'state' => 'the-right-state-123'], [], 'access_denied'];
        yield 'an error and a code' => [['error' => 'other'] + $good, [], 'invalid_response'];
        yield 'no code' => [['state' => 'the-right-state-123'], [], 'invalid_response'];
    }

    public function testNeverRetriesAnExchange(): void
    {
        foreach ([new ConnectionException('timeout'), FakeTransport::fail(503, 'INTERNAL_ERROR')] as $answer) {
            $transport = new FakeTransport($answer);
            $connect = new SiteConnect('live', ['transport' => $transport]);
            $pending = $connect->start(self::PARAMS);

            try {
                $connect->finish(['code' => 'abc', 'state' => $pending['state']], $pending);
                self::fail('finish should have thrown');
            } catch (ConnectionException | ApiException $error) {
                self::assertCount(1, $transport->requests);
            }
        }
    }

    /**
     * @dataProvider unusableCredentials
     *
     * @param array<string, mixed> $credentials
     */
    public function testRefusesCredentialsItCannotUse(array $credentials): void
    {
        $connect = new SiteConnect('live', ['transport' => new FakeTransport(FakeTransport::ok($credentials))]);
        $pending = $connect->start(self::PARAMS);

        $this->expectException(SiteConnectException::class);
        $connect->finish(['code' => 'abc', 'state' => $pending['state']], $pending);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public function unusableCredentials(): iterable
    {
        yield 'the other mode' => [['mode' => 'test'] + self::CREDENTIALS];
        yield 'no webhook secret' => [['webhookSecret' => ''] + self::CREDENTIALS];
        yield 'a secret that is not text' => [['secretKey' => 1] + self::CREDENTIALS];
    }

    public function testRefusesBadSettings(): void
    {
        foreach (['sandbox', ''] as $mode) {
            try {
                new SiteConnect($mode);
                self::fail('SiteConnect should have thrown');
            } catch (InvalidRequestException $error) {
                self::assertStringContainsString('mode', $error->getMessage());
            }
        }

        $this->expectException(InvalidRequestException::class);
        (new SiteConnect('live'))->start(['siteUrl' => ''] + self::PARAMS);
    }

    public function testDisconnectsOnceAndSigned(): void
    {
        $transport = new FakeTransport(FakeTransport::fail(503, 'INTERNAL_ERROR'));
        $client = new Client('live_abc', 'secret', ['transport' => $transport]);

        try {
            $client->siteConnection->disconnect();
            self::fail('disconnect should have thrown');
        } catch (ApiException $error) {
            self::assertCount(1, $transport->requests);
        }

        $request = $transport->requests[0];
        self::assertSame('https://api.ohnpay.com/v1/site-connections/disconnect', $request['url']);
        self::assertSame('', $request['body']);
        self::assertArrayHasKey('X-Signature', $request['headers']);
    }
}
