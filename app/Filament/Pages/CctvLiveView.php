<?php

namespace App\Filament\Pages;

use App\Models\Device;
use App\Support\CctvDevice;
use Filament\Pages\Page;

class CctvLiveView extends Page
{
    protected static bool $shouldRegisterNavigation = false;
    protected static ?string $title = 'CCTV Live View';
    protected static ?string $slug = 'cctv/live';
    protected static string $view = 'filament.pages.cctv-live-view';

    public static function canAccess(): bool
    {
        return CctvDevice::canAccess(auth()->user());
    }

    public function getCameras(): array
    {
        abort_unless(static::canAccess(), 403);
        $value = request()->query('cameras', '');
        if (! is_string($value) || ! preg_match('/\A\d+(,\d+){0,15}\z/D', $value)) {
            return [];
        }
        $ids = array_unique(array_map('intval', explode(',', $value)));
        return CctvDevice::query()->whereIn('id', $ids)->get()
            ->sortBy(fn (Device $d) => array_search((int)$d->id,$ids,true))
            ->filter(fn (Device $d) => CctvDevice::canManage($d, auth()->user()) && $d->cctvProfile?->enabled && $d->cctvProfile?->live_enabled)
            ->map(fn (Device $d) => ['id' => $d->id, 'name' => $d->nama, 'sd' => route('cctv.start', ['device' => $d,'quality' => 'sd'], false),
                'hd' => route('cctv.start', ['device' => $d,'quality' => 'hd'], false), 'snapshot' => route('cctv.snapshot', ['device' => $d], false)])
            ->values()->all();
    }
}
