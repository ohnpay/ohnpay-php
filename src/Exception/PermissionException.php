<?php

declare(strict_types=1);

namespace OhnPay\Exception;

/** `403`: this key may not do this, such as `REFUNDS_NOT_ALLOWED` until the Owner turns refunds on for it. */
class PermissionException extends ApiException
{
}
