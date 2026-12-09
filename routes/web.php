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
