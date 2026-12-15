<?php

declare(strict_types=1);

namespace OhnPay\Exception;

/** `429 RATE_LIMITED`. `getRetryAfterSeconds()` says how long to wait. */
class RateLimitException extends ApiException
{
}
