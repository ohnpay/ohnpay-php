<?php

declare(strict_types=1);

namespace OhnPay\Exception;

/**
 * `429 REFUND_LIMIT_EXCEEDED`: this Refund would take the key past the daily limit
 * the Owner set, counted per Thai calendar day. The SDK never retries it by itself.
 */
class RefundLimitException extends RateLimitException
{
}
