<?php

declare(strict_types=1);

namespace OhnPay\Exception;

/**
 * The request never got an answer: network failure or timeout. Ohnpay may still
 * have handled it, so read the Order before you decide it failed.
 */
class ConnectionException extends OhnPayException
{
}
