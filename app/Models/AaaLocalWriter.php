<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AaaLocalWriter extends Model
{
    protected $primaryKey = 'aaa_backend_id';
    public $incrementing = false;
    protected $keyType = 'int';
    protected $hidden = ['password'];
    protected $casts = ['password' => 'encrypted', 'enabled' => 'boolean'];
}
