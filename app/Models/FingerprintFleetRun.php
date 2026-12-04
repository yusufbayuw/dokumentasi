<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FingerprintFleetRun extends Model
{
    protected $casts = ['configuration' => 'array'];

    public function items(): HasMany
    {
        return $this->hasMany(FingerprintFleetItem::class, 'run_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
