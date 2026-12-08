<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AaaBackend extends Model
{
    public const MODES = [
        'mikrotik_local' => 'MikroTik Local',
        'user_manager' => 'MikroTik User Manager',
        'freeradius' => 'FreeRADIUS',
    ];

    protected $hidden = ['password'];
    protected $casts = ['password' => 'encrypted', 'enabled' => 'boolean', 'last_success_at' => 'datetime'];

    public function localWriter(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(AaaLocalWriter::class);
    }

    public function autoRefreshActor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auto_refresh_by');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
