<?php

declare(strict_types=1);

namespace OhnPay\Exception;

/** The request was refused before it was sent, e.g. an amount that is not a 2-decimal string. */
class InvalidRequestException extends OhnPayException
{
}
