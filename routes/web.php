<?php

use App\Http\Controllers\LaporanController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect('/app');
});

Route::get('/login', function () {
    return redirect('/app/login');
})->name('login');

Route::get('/laporan', [LaporanController::class, 'generatePDF'])
    ->middleware(['auth', 'can:view_any_device'])
    ->name('laporan');


// Public generated raster assets are served from a dedicated private folder.
// The route never accepts arbitrary paths or original upload filenames.
Route::get('/branding/{filename}', fn (string $filename) => \App\Support\BrandingAssets::response($filename))
    ->where('filename', '[a-f0-9]{32}\.png')->name('branding.asset');

// Same-origin CCTV media. Authorization is enforced on every request.
Route::middleware(['auth'])->prefix('cctv/{device}')->group(function (): void {
    Route::post('start/{quality}', [\App\Http\Controllers\CctvController::class, 'start'])
        ->where('quality', 'sd|hd')->middleware('throttle:32,1')->name('cctv.start');
    Route::get('snapshot', [\App\Http\Controllers\CctvController::class, 'snapshot'])
        ->middleware('throttle:30,1')->name('cctv.snapshot');
    Route::get('nvr-snapshot/{stream}', [\App\Http\Controllers\CctvController::class, 'recorderSnapshot'])
        ->where('stream', '[1-9][0-9]{2,5}')->middleware('throttle:30,1')->name('cctv.nvr-snapshot');
    Route::get('hls/{quality}/{revision}/{asset}', [\App\Http\Controllers\CctvController::class, 'hls'])
        ->where(['quality' => 'sd|hd', 'revision' => '[a-f0-9]{32}', 'asset' => '[a-zA-Z0-9_-]+\.(m3u8|ts|mp4|m4s)'])
        ->name('cctv.hls');
});

Route::get('/ip-audit/{run}/{format}', \App\Http\Controllers\IpAuditReportController::class)
    ->middleware(['auth'])->where('format', 'pdf|xlsx')->name('ip-audit.download');
