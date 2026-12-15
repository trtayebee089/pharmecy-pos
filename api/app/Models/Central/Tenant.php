<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A pharmacy on the platform. Lives in the central database. */
class Tenant extends Model
{
    public const STATUSES = ['provisioning', 'trial', 'active', 'past_due', 'suspended', 'cancelled', 'provisioning_failed'];

    /** Statuses whose scheduled tasks and migrations run. */
    public const RUNNABLE = ['trial', 'active', 'past_due'];

    protected $connection = 'central';

    protected $guarded = ['id'];

    protected $casts = ['trial_ends_at' => 'datetime'];

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function logins(): HasMany
    {
        return $this->hasMany(TenantLogin::class);
    }

    public function scopeRunnable(Builder $q): Builder
    {
        return $q->whereIn('status', self::RUNNABLE);
    }
}
