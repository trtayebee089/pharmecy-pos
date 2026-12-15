<?php

namespace App\Tenancy;

use Illuminate\Cache\RateLimiter;

/** Rate-limit keys carry the pharmacy, so user #5 of one pharmacy never shares a limit with user #5 of another. */
class TenantRateLimiter extends RateLimiter
{
    public function cleanRateLimiterKey($key)
    {
        $tenant = tenant();

        return parent::cleanRateLimiterKey(($tenant ? "t{$tenant->id}:" : 'central:').$key);
    }
}
