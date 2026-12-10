<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvOperation extends Model
{
    protected $guarded = [];
    protected $casts = ['available_at'=>'datetime', 'started_at'=>'datetime', 'finished_at'=>'datetime'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
