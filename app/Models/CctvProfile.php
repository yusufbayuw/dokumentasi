<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvProfile extends Model
{
    protected $primaryKey = 'device_id';
    public $incrementing = false;

    protected $fillable = [
        'device_id', 'enabled', 'scheme', 'port', 'verify_tls', 'live_enabled',
        'rtsp_port', 'channel', 'revision', 'summary', 'state', 'checked_at',
    ];

    protected $casts = [
        'enabled' => 'boolean', 'verify_tls' => 'boolean', 'live_enabled' => 'boolean',
        'port' => 'integer', 'rtsp_port' => 'integer', 'channel' => 'integer',
        'summary' => 'array', 'checked_at' => 'datetime',
    ];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
