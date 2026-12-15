<?php

declare(strict_types=1);

namespace OhnPay\Exception;

/** A webhook did not pass `Webhook::verify`. Answer it with 400 and do not act on it. */
class SignatureException extends OhnPayException
{
}
