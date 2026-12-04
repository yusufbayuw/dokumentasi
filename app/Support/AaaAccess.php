<?php

namespace App\Support;

use App\Models\User;

final class AaaAccess
{
    public static function allowed(?User $user): bool
    {
        return (bool) config('aaa.enabled', false) && $user !== null
            && $user->is_active !== false && $user->hasRole('super_admin');
    }
}
