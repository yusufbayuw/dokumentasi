<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AaaInventoryEntry extends Model
{
    public const HOTSPOT_SESSION = 'hotspot_session';
    public const PPP_SESSION = 'ppp_session';
    public const LOCAL_SESSION_CATEGORIES = [self::HOTSPOT_SESSION, self::PPP_SESSION];
    public const UM_SESSION = 'um_session';
    public const RADIUS_ACCOUNTING_OPEN = 'radius_accounting_open';

    public const CATEGORIES = [
        'hotspot_user' => 'Hotspot Users',
        'hotspot_profile' => 'Hotspot Profiles',
        'ppp_secret' => 'PPP Secrets',
        'ppp_profile' => 'PPP Profiles',
        'system_user' => 'System Users (administrasi router)',
        'system_group' => 'System Groups',
        self::HOTSPOT_SESSION => 'Sesi HotSpot',
        self::PPP_SESSION => 'Sesi PPP',
        'um_user' => 'User Manager Users',
        'um_group' => 'User Manager Groups',
        'um_profile' => 'User Manager Profiles',
        'um_limitation' => 'User Manager Limitations',
        'um_assignment' => 'User Manager User Profiles',
        'um_profile_limitation' => 'User Manager Profile Limitations',
        self::UM_SESSION => 'Sesi User Manager',
        'radius_user' => 'RADIUS SQL Users',
        'radius_group' => 'RADIUS SQL Groups',
        'radius_membership' => 'RADIUS Group Memberships',
        self::RADIUS_ACCOUNTING_OPEN => 'Terbuka menurut accounting',
    ];

    protected $casts = ['disabled' => 'boolean', 'um_details' => 'array'];

    public function backend(): BelongsTo
    {
        return $this->belongsTo(AaaBackend::class, 'aaa_backend_id');
    }
}
