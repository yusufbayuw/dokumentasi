<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FingerprintDeviceSnapshot extends Model
{
    protected $casts = [
        'protocol_ok' => 'boolean', 'protocol_checked_at' => 'datetime',
        'clock_checked_at' => 'datetime', 'time_drift_seconds' => 'integer',
        'clock_ready' => 'boolean', 'clock_probe_at' => 'datetime',
        'information_synced_at' => 'datetime', 'users_synced_at' => 'datetime',
        'attendance_synced_at' => 'datetime',
    ];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
