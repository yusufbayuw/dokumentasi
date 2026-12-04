<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FingerprintAttendanceLog extends Model
{
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
