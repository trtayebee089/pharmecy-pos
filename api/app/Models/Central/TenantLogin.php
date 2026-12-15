<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Platform-wide login directory: one phone or email → one pharmacy's user or rider. */
class TenantLogin extends Model
{
    protected $connection = 'central';

    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
