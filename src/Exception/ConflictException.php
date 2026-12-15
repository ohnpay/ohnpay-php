<?php

declare(strict_types=1);

namespace OhnPay\Exception;

/**
 * `409`: the request clashes with what Ohnpay already has, such as
 * `ORDER_ID_CONFLICT`, `INVALID_STATE`, `MERCHANT_CLOSED` or
 * `IDEMPOTENCY_KEY_CONFLICT`. Sending it again unchanged will not help.
 */
class ConflictException extends ApiException
{
}
