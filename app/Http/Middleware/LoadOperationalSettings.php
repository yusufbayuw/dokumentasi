<?php

namespace App\Http\Middleware;

use App\Support\OperationalSettings;
use Closure;
use Illuminate\Http\Request;

class LoadOperationalSettings
{
    public function handle(Request $request, Closure $next)
    {
        $settings = app(OperationalSettings::class);
        try {
            $settings->enter();
        } catch (\RuntimeException) {
            abort(503, 'Konfigurasi operasional tidak tersedia.');
        }
        try {
            return $next($request);
        } finally {
            $settings->leave();
        }
    }
}
