<?php

declare(strict_types=1);

namespace OhnPay;

use OhnPay\Http\ApiClient;

/** The connection behind a key that `SiteConnect` got: `$ohnpay->siteConnection`. */
final class SiteConnection
{
    private ApiClient $api;

    /** @internal */
    public function __construct(ApiClient $api)
    {
        $this->api = $api;
    }

    /**
     * Give up this site's key: it stops working at once, and so does its webhook
     * secret. Orders already made can still be paid. Only for a key from
     * `SiteConnect`; the store's own API key gets a `PermissionException`.
     *
     * An `AuthenticationException` means the key was revoked already, so the site
     * can forget it all the same.
     */
    public function disconnect(): void
    {
        $this->api->post('/site-connections/disconnect', null, false);
    }
}
