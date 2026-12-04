<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FingerprintConnectionProfile extends Model
{
    protected $primaryKey = 'device_id';
    public $incrementing = false;
    protected $keyType = 'int';

    protected $hidden = ['comm_key'];
    protected $casts = ['port' => 'integer', 'comm_key' => 'encrypted'];

    public function hasCommKey(): bool
    {
        // Do not decrypt the credential merely to render a configured badge.
        return $this->getRawOriginal('comm_key') !== null;
    }
}
