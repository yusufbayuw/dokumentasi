<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CctvViewGroup extends Model
{
    protected $guarded = [];
    protected $casts = ['device_ids'=>'array'];

    public function getCameraIdsAttribute(): string
    {
        return implode(',', $this->device_ids ?? []);
    }
}
