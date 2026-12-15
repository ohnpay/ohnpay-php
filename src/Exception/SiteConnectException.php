<?php

declare(strict_types=1);

namespace OhnPay\Exception;

/** A site was not connected, and no key was made. The admin can press "Connect" again. */
class SiteConnectException extends OhnPayException
{
    /** The store Owner chose not to allow it. */
    public const ACCESS_DENIED = 'access_denied';

    /** The browser came back with another `state`: an old tab, or a link someone else made. */
    public const STATE_MISMATCH = 'state_mismatch';

    /** The admin took longer than 15 minutes. */
    public const EXPIRED = 'expired';

    /** Ohnpay's answer lacks what the site needs. */
    public const INVALID_RESPONSE = 'invalid_response';

    private string $reason;

    public function __construct(string $message, string $reason)
    {
        parent::__construct($message);

        $this->reason = $reason;
    }

    /** One of this class's constants, to choose what to tell the admin. */
    public function getReason(): string
    {
        return $this->reason;
    }
}
