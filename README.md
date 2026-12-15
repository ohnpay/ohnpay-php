# Ohnpay for PHP

PHP SDK for the [Ohnpay](https://ohnpay.com) Merchant API. Ohnpay verifies payments for Thai stores: the money goes straight to the store's own account, and Ohnpay reports the result.

Needs PHP 7.4 or later with `curl` and `json`. It has no other dependencies.

```bash
composer require ohnpay/ohnpay-php
```

## Create an Order

```php
use OhnPay\Client;

$ohnpay = new Client(getenv('OHNPAY_API_KEY'), getenv('OHNPAY_SECRET_KEY'));

$order = $ohnpay->orders->create([
    'orderId' => 'A001',
    'amount' => '500.00',
    'description' => 'เสื้อยืด 2 ตัว',
    'redirectUrl' => 'https://shop.example/orders/A001',
]);

header('Location: ' . $order['paymentUrl']);
```

- A `test_…` key uses Sandbox and a `live_…` key uses Live.
- Amounts are strings with 2 decimals. The SDK refuses `500` and `500.0`, and never rounds.
- Sending the same `orderId` with the same body returns the same Order.
- The secret key belongs on your server only.

## Receive webhooks

```php
use OhnPay\Exception\SignatureException;
use OhnPay\Webhook;

try {
    $event = Webhook::verify(
        file_get_contents('php://input'),
        $_SERVER['HTTP_X_OHNPAY_SIGNATURE'] ?? null,
        getenv('OHNPAY_WEBHOOK_SECRET'),
        ['expectedMode' => 'live']
    );
} catch (SignatureException $error) {
    http_response_code(400);
    exit;
}

// Skip an eventId you already handled, then confirm before you ship.
$order = $ohnpay->orders->retrieve($event['data']['order']['transactionId']);
if ($order['status'] === 'PAID') {
    // Mark your order paid.
}

http_response_code(200);
```

The webhook secret is not the API secret key. Answer `2xx` to event types you do not know.

The customer coming back to `redirectUrl` does not mean they paid. Always check the Order from your server.

## Methods

| Method | Does |
|---|---|
| `orders->create($params)` | Create an Order and its `paymentUrl` |
| `orders->retrieve($transactionId)` | Read an Order |
| `orders->retrieveByOrderId($orderId)` | Read an Order by your own ID |
| `orders->cancel($transactionId)` | Cancel an Order in `PENDING` or `REVIEW` |
| `orders->review($transactionId, ['decision' => 'APPROVE'])` | Decide an Order in `REVIEW` |
| `orders->refunds->create($transactionId, ['amount' => '200.00'], $idempotencyKey)` | Refund through the store's own provider |
| `orders->webhooks->list($transactionId)` | Delivery history |
| `orders->webhooks->resend($transactionId)` | Send the latest Event again |
| `payOptions->list()` | What the store accepts now, and its limits |

Each returns the API's data as an array. Ignore fields and values you do not know: Ohnpay adds them without a new version.

## Errors

Every exception extends `OhnPay\Exception\OhnPayException`.

| Exception | When |
|---|---|
| `InvalidRequestException` | Refused before sending, such as a bad amount |
| `ConnectionException` | No answer: network failure or timeout |
| `AuthenticationException` | 401: wrong key or secret, or a clock more than 5 minutes off |
| `PermissionException` | 403: the key may not do this |
| `ConflictException` | 409, such as `ORDER_ID_CONFLICT` |
| `RateLimitException` | 429 |
| `RefundLimitException` | 429: over the key's daily refund limit |
| `ApiException` | Any other error answer; parent of the five above |
| `SignatureException` | A webhook that did not verify |

`ApiException` has `getStatus()`, `getErrorCode()`, `getRequestId()`, `getDetails()` and `getRetryAfterSeconds()`.

Reads, `orders->create` and `refunds->create` retry network errors, 5xx and 429 up to 2 times. Nothing else is retried.

## Options

```php
new Client($apiKey, $secretKey, [
    'timeoutMs' => 10000,
    'maxRetries' => 2,
    'baseUrl' => 'http://localhost:3000/v1',
    'transport' => $transport, // your own OhnPay\Http\Transport
]);
```

## Development

```bash
composer install
composer test
composer analyse
```
