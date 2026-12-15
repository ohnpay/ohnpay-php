<?php

declare(strict_types=1);

namespace OhnPay\Tests;

use OhnPay\Exception\ConnectionException;
use OhnPay\Http\CurlTransport;
use PHPUnit\Framework\TestCase;

/** Sends real requests to PHP's built-in server. */
final class CurlTransportTest extends TestCase
{
    private const HOST = '127.0.0.1:8791';

    /** @var resource|null */
    private static $server;

    public static function setUpBeforeClass(): void
    {
        $null = ['file', '/dev/null', 'w'];
        $server = proc_open([PHP_BINARY, '-S', self::HOST, __DIR__ . '/server.php'], [1 => $null, 2 => $null], $pipes);
        self::assertIsResource($server);
        self::$server = $server;

        for ($try = 0; $try < 50; $try++) {
            $socket = @stream_socket_client('tcp://' . self::HOST, $code, $message, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(50000);
        }
        self::fail('The test server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
        }
    }

    public function testSendsUrlHeadersAndBodyByteForByte(): void
    {
        $body = '{"description":"เสื้อ"}';

        $response = $this->send('POST', '/echo?orderId=INV%2F1%20%26', $body);

        self::assertSame(200, $response->getStatus());
        self::assertSame([
            'method' => 'POST',
            'uri' => '/echo?orderId=INV%2F1%20%26',
            'signature' => 'abc',
            'body' => $body,
        ], json_decode($response->getBody(), true));
    }

    public function testDoesNotFollowRedirects(): void
    {
        self::assertSame(302, $this->send('GET', '/redirect')->getStatus());
    }

    public function testReadsHeadersOfAnErrorAnswer(): void
    {
        $response = $this->send('GET', '/limited');

        self::assertSame(429, $response->getStatus());
        self::assertSame('9', $response->getHeader('Retry-After'));
    }

    public function testTimesOut(): void
    {
        $this->expectException(ConnectionException::class);

        $this->send('GET', '/slow', '', 200);
    }

    public function testReportsAServerThatIsNotThere(): void
    {
        $this->expectException(ConnectionException::class);

        (new CurlTransport())->send('GET', 'http://127.0.0.1:1/', [], '', 1000);
    }

    private function send(string $method, string $path, string $body = '', int $timeoutMs = 5000): \OhnPay\Http\HttpResponse
    {
        return (new CurlTransport())->send(
            $method,
            'http://' . self::HOST . $path,
            ['X-Signature' => 'abc', 'Content-Type' => 'application/json'],
            $body,
            $timeoutMs
        );
    }
}
