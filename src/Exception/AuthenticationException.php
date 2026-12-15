<?php

declare(strict_types=1);

namespace OhnPay\Exception;

/**
 * `401 INVALID_SIGNATURE`. The API does not say which part is wrong: the API key,
 * the secret key, a key of the other mode, or a clock more than 5 minutes off.
 */
class AuthenticationException extends ApiException
{
}
