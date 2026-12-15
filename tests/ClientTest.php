<?php

declare(strict_types=1);

namespace OhnPay\Http {
    /** Fixes the clock of `ApiClient`, so its signatures can be compared with ones made by OpenSSL. */
    function time(): int
    {
        return \OhnPay\Tests\ClientTest::$now ?? \time();
    }
}

namespace OhnPay\Tests {

    use OhnPay\Client;
    use OhnPay\Exception\ApiException;
    use OhnPay\Exception\AuthenticationException;
    use OhnPay\Exception\ConflictException;
    use OhnPay\Exception\ConnectionException;
    use OhnPay\Exception\InvalidRequestException;
    use OhnPay\Exception\PermissionException;
    use OhnPay\Exception\RateLimitException;
    use OhnPay\Exception\RefundLimitException;
    use OhnPay\Http\HttpResponse;
    use PHPUnit\Framework\TestCase;

    final class ClientTest extends TestCase
    {
        private const SECRET = 'd2ViaG9vay1zZWNyZXQ';

        public static ?int $now = null;

        /** @var list<int> */
        private array $waits = [];

        protected function setUp(): void
        {
            self::$now = 1793520600;
        }

        protected function tearDown(): void
        {
            self::$now = null;
        }

        /** Expected values come from `openssl dgst -sha256 -hmac`, not from this SDK. */
        public function testSignsABody(): void
        {
            $transport = new FakeTransport(FakeTransport::ok(['transactionId' => 'txn_1']));

            $order = $this->client($transport)->orders->create(['orderId' => 'A001', 'amount' => '500.00']);

            $request = $transport->requests[0];
            self::assertSame('txn_1', $order['transactionId']);
            self::assertSame('https://sandbox-api.ohnpay.com/v1/orders', $request['url']);
            self::assertSame('{"orderId":"A001","amount":"500.00"}', $request['body']);
            self::assertSame('1793520600', $request['headers']['X-Timestamp']);
            self::assertSame(
                'a79ff11d405c47b5d436702046d2ecf60f9ddc4532e7254b532a3c9a77a57b07',
                $request['headers']['X-Signature']
            );
        }

        public function testSignsTheQueryExactlyAsSent(): void
        {
            $transport = new FakeTransport(FakeTransport::ok([]));

            $this->client($transport)->orders->retrieveByOrderId('INV/1 &');

            $request = $transport->requests[0];
            self::assertSame('https://sandbox-api.ohnpay.com/v1/orders?orderId=INV%2F1%20%26', $request['url']);
            self::assertSame(
                '2e047b0c6e22d213bb558ad127ef1ac612a4380fdbfbfda1d7b35c34e70aa13f',
                $request['headers']['X-Signature']
            );
            self::assertArrayNotHasKey('Content-Type', $request['headers']);
        }

        public function testEveryMethodCallsItsRoute(): void
        {
            $transport = new FakeTransport(FakeTransport::ok([]));
            $client = $this->client($transport);

            $client->orders->retrieve('txn_1');
            $client->orders->cancel('txn_1');
            $client->orders->review('txn_1', ['decision' => 'APPROVE']);
            $client->orders->refunds->create('txn_1', ['amount' => '1.00'], 'rf-1');
            $client->orders->webhooks->list('txn_1');
            $client->orders->webhooks->resend('txn_1');
            $client->payOptions->list();

            $calls = array_map(static function (array $request): string {
                return $request['method'] . ' ' . parse_url($request['url'], PHP_URL_PATH) . ' ' . $request['body'];
            }, $transport->requests);
            self::assertSame([
                'GET /v1/orders/txn_1 ',
                'POST /v1/orders/txn_1/cancel ',
                'POST /v1/orders/txn_1/review {"decision":"APPROVE"}',
                'POST /v1/orders/txn_1/refunds {"amount":"1.00"}',
                'GET /v1/orders/txn_1/webhooks ',
                'POST /v1/orders/txn_1/webhooks/resend ',
                'GET /v1/pay-options ',
            ], $calls);
            self::assertSame('rf-1', $transport->requests[3]['headers']['Idempotency-Key']);
        }

        public function testPicksLiveFromTheKey(): void
        {
            $transport = new FakeTransport(FakeTransport::ok([]));

            (new Client('live_key', self::SECRET, ['transport' => $transport]))->orders->retrieve('txn_1');

            self::assertSame('https://api.ohnpay.com/v1/orders/txn_1', $transport->requests[0]['url']);
        }

        public function testWritesThaiAndEmptyMetadata(): void
        {
            $transport = new FakeTransport(FakeTransport::ok([]));

            $this->client($transport)->orders->create(['orderId' => 'A', 'description' => 'เสื้อ', 'metadata' => []]);

            self::assertSame('{"orderId":"A","description":"เสื้อ","metadata":{}}', $transport->requests[0]['body']);
        }

        /** @return array<string, array{mixed}> */
        public function badAmounts(): array
        {
            return [
                'int' => [500],
                'float' => [500.0],
                'no decimals' => ['500'],
                'three decimals' => ['500.000'],
                'negative' => ['-1.00'],
                'line break' => ["500.00\n"],
                'separator' => ['1,500.00'],
            ];
        }

        /**
         * @dataProvider badAmounts
         *
         * @param mixed $amount
         */
        public function testRefusesABadAmountBeforeSending($amount): void
        {
            $transport = new FakeTransport(FakeTransport::ok([]));
            $orders = $this->client($transport)->orders;
            $calls = [
                static function () use ($orders, $amount): void {
                    $orders->create(['orderId' => 'A', 'amount' => $amount]);
                },
                static function () use ($orders, $amount): void {
                    $orders->create(['orderId' => 'A', 'products' => [['pricePerUnit' => $amount]]]);
                },
                static function () use ($orders, $amount): void {
                    $orders->refunds->create('txn_1', ['amount' => $amount]);
                },
            ];

            foreach ($calls as $call) {
                self::assertInstanceOf(InvalidRequestException::class, self::thrownBy($call));
            }
            self::assertSame([], $transport->requests);
        }

        public function testRefusesBadIdsAndKeys(): void
        {
            $client = $this->client(new FakeTransport(FakeTransport::ok([])));
            $calls = [
                static function () use ($client): void {
                    $client->orders->retrieve('');
                },
                static function () use ($client): void {
                    $client->orders->cancel('..');
                },
                static function () use ($client): void {
                    $client->orders->retrieveByOrderId('');
                },
                static function () use ($client): void {
                    $client->orders->refunds->create('txn_1', ['amount' => '1.00'], 'has space');
                },
                static function (): void {
                    new Client("test_key\r\nX: y", 'secret');
                },
                static function (): void {
                    new Client('other_key', 'secret');
                },
                static function (): void {
                    new Client('test_key', '');
                },
            ];

            foreach ($calls as $index => $call) {
                self::assertInstanceOf(InvalidRequestException::class, self::thrownBy($call), "call {$index}");
            }
        }

        public function testRetriesATransientFailureWithTheSameBody(): void
        {
            $transport = new FakeTransport(
                new ConnectionException('down'),
                FakeTransport::fail(503, 'INTERNAL_ERROR'),
                FakeTransport::ok(['refundId' => 'rfd_1'])
            );

            $refund = $this->client($transport)->orders->refunds->create('txn_1', ['amount' => '1.00']);

            $keys = array_column(array_column($transport->requests, 'headers'), 'Idempotency-Key');
            self::assertSame('rfd_1', $refund['refundId']);
            self::assertCount(3, $keys);
            self::assertCount(1, array_unique($keys));
            self::assertCount(2, $this->waits);
        }

        public function testGivesUpAfterMaxRetries(): void
        {
            $transport = new FakeTransport(new ConnectionException('down'));
            $client = $this->client($transport);

            $error = self::thrownBy(static function () use ($client): void {
                $client->orders->retrieve('txn_1');
            });

            self::assertInstanceOf(ConnectionException::class, $error);
            self::assertCount(3, $transport->requests);
        }

        public function testNeverRetriesAWriteTheApiDoesNotDedupe(): void
        {
            $transport = new FakeTransport(new ConnectionException('down'));
            $client = $this->client($transport);

            self::thrownBy(static function () use ($client): void {
                $client->orders->cancel('txn_1');
            });

            self::assertCount(1, $transport->requests);
        }

        public function testWaitsForRetryAfter(): void
        {
            $transport = new FakeTransport(
                FakeTransport::fail(429, 'RATE_LIMITED', ['Retry-After' => '7']),
                FakeTransport::ok([])
            );

            $this->client($transport)->payOptions->list();

            self::assertSame([7000], $this->waits);
        }

        public function testLeavesALongRetryAfterToTheCaller(): void
        {
            $transport = new FakeTransport(FakeTransport::fail(429, 'RATE_LIMITED', ['Retry-After' => '61']));
            $client = $this->client($transport);

            $error = self::thrownBy(static function () use ($client): void {
                $client->payOptions->list();
            });

            self::assertInstanceOf(RateLimitException::class, $error);
            self::assertSame(61, $error->getRetryAfterSeconds());
            self::assertCount(1, $transport->requests);
        }

        /** @return array<string, array{int, string, class-string}> */
        public function errors(): array
        {
            return [
                '400' => [400, 'VALIDATION_ERROR', ApiException::class],
                '401' => [401, 'INVALID_SIGNATURE', AuthenticationException::class],
                '403' => [403, 'REFUNDS_NOT_ALLOWED', PermissionException::class],
                '409' => [409, 'ORDER_ID_CONFLICT', ConflictException::class],
                '429 refund' => [429, 'REFUND_LIMIT_EXCEEDED', RefundLimitException::class],
                'unknown code' => [418, 'NEW_CODE', ApiException::class],
            ];
        }

        /**
         * @dataProvider errors
         *
         * @param class-string $class
         */
        public function testMapsAnErrorWithoutRetrying(int $status, string $code, string $class): void
        {
            $transport = new FakeTransport(FakeTransport::fail($status, $code));
            $client = $this->client($transport);

            $error = self::thrownBy(static function () use ($client): void {
                $client->orders->create(['orderId' => 'A', 'amount' => '1.00']);
            });

            self::assertSame($class, $error === null ? null : get_class($error));
            self::assertInstanceOf(ApiException::class, $error);
            self::assertSame($status, $error->getStatus());
            self::assertSame($code, $error->getErrorCode());
            self::assertSame('req_test', $error->getRequestId());
            self::assertCount(1, $transport->requests);
        }

        public function testAnAnswerWithoutTheEnvelopeIsAnError(): void
        {
            foreach ([200, 302, 404] as $status) {
                $client = $this->client(new FakeTransport(new HttpResponse($status, [], '<html>proxy</html>')));

                $error = self::thrownBy(static function () use ($client): void {
                    $client->orders->retrieve('txn_1');
                });

                self::assertInstanceOf(ApiException::class, $error);
                self::assertSame($status, $error->getStatus());
            }
        }

        private function client(FakeTransport $transport): Client
        {
            return new Client('test_key', self::SECRET, [
                'transport' => $transport,
                'sleep' => function (int $ms): void {
                    $this->waits[] = $ms;
                },
            ]);
        }

        private static function thrownBy(callable $call): ?\Throwable
        {
            try {
                $call();
            } catch (\Throwable $error) {
                return $error;
            }

            return null;
        }
    }
}
