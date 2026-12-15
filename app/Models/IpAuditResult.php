<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IpAuditResult extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['checked_at' => 'datetime', 'latency_ms' => 'float', 'device_count' => 'integer'];

    public const CLASSES = [
        'known_active' => 'Merespons, ada device',
        'known_no_reply' => 'Tidak merespons, ada device',
        'unknown_active' => 'Merespons, tanpa device',
        'unassigned_no_reply' => 'Tidak merespons, tanpa device (kandidat tersedia)',
        'pending' => 'Belum dipindai',
        'error' => 'Error pemeriksaan',
        'not_allowed' => 'Di luar CIDR yang diizinkan',
    ];
    public const PING = ['reply' => 'Merespons', 'no_reply' => 'Tidak merespons', 'pending' => 'Belum dipindai', 'error' => 'Error', 'not_allowed' => 'Tidak diizinkan'];

    public static function classify(string $status, int $deviceCount): string
    {
        return match ($status) {
            'reply' => $deviceCount > 0 ? 'known_active' : 'unknown_active',
            'no_reply' => $deviceCount > 0 ? 'known_no_reply' : 'unassigned_no_reply',
            'pending', 'not_allowed' => $status,
            default => 'error',
        };
    }
}
