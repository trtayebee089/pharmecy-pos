<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A host (website subdomain or custom domain) that serves one pharmacy. */
class Domain extends Model
{
    protected $connection = 'central';

    protected $guarded = ['id'];

    protected $casts = ['is_primary' => 'boolean'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
