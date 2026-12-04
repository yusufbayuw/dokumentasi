<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AaaInventoryRun extends Model
{
    public function backend(): BelongsTo
    {
        return $this->belongsTo(AaaBackend::class, 'aaa_backend_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
