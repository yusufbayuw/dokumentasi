<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AaaLocalChange extends Model
{
    protected $hidden = ['secret'];
    protected $casts = ['secret' => 'encrypted', 'payload' => 'array', 'expires_at' => 'datetime'];

    public function backend(): BelongsTo
    {
        return $this->belongsTo(AaaBackend::class, 'aaa_backend_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
