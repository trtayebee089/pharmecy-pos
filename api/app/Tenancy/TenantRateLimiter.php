<?php

namespace App\Tenancy;

use Illuminate\Cache\RateLimiter;

/**
 * Rate-limit keys carry the pharmacy, so user #5 of one pharmacy never shares a limit with user #5 of another.
 * A key that already starts with `central:` is platform-wide and is kept as it is, whichever pharmacy is selected
 * (the shared sign-in checks before it knows the pharmacy and counts after it has selected it).
 */
class TenantRateLimiter extends RateLimiter
{
    public const CENTRAL = 'central:';

    public function cleanRateLimiterKey($key)
    {
        if (str_starts_with((string) $key, self::CENTRAL)) {
            return parent::cleanRateLimiterKey($key);
        }
        $tenant = tenant();

        return parent::cleanRateLimiterKey(($tenant ? "t{$tenant->id}:" : self::CENTRAL).$key);
    }
}
