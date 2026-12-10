<?php

namespace App\Filament\Pages;

use App\Filament\Actions\CctvActions;
use App\Models\Device;
use App\Services\DeviceHealthService;
use Illuminate\Database\Eloquent\Builder;
use App\Support\CctvDevice;
use App\Support\MenuXlsx;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Filament\Notifications\Notification;

class CctvCenter extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationGroup = 'Infrastruktur';
    protected static ?string $navigationIcon = 'heroicon-o-video-camera';
    protected static ?string $navigationLabel = 'CCTV Center';
    protected static ?string $title = 'CCTV Center';
    protected static ?string $slug = 'cctv';
    protected static ?int $navigationSort = 3;
    protected static string $view = 'filament.pages.cctv-center';

    public static function canAccess(): bool
    {
        return CctvDevice::canAccess(auth()->user());
    }

    public function table(Table $table): Table
    {
        return $table->query(CctvDevice::query())
            ->headerActions(MenuXlsx::actions('cctv', ['id','nama','ip.nama','ownerUnit.nama','cctvProfile.enabled','cctvProfile.live_enabled','cctvProfile.state','cctvProfile.checked_at'], fn () => static::canAccess()))
            ->columns([
                Tables\Columns\TextColumn::make('nama')->label('Kamera')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('ownerUnit.nama')->label('Unit')->placeholder('—'),
                Tables\Columns\TextColumn::make('management_ip')->label('IP')->state(fn (Device $record) => $record->ip?->nama ?? $record->managementInterface?->ipAddress?->nama)->placeholder('—'),
                Tables\Columns\TextColumn::make('ping_health')->label('Ping')
                    ->state(fn (Device $record) => app(DeviceHealthService::class)->status($record))
                    ->formatStateUsing(fn (string $state) => app(DeviceHealthService::class)->label($state))
                    ->badge()->color(fn (string $state) => match ($state) {
                        'online' => 'success', 'offline' => 'danger', 'stale' => 'warning', default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('last_checked_at')->label('Ping terakhir')
                    ->dateTime('d/m H:i')->placeholder('Belum diperiksa')->sortable()->toggleable(),
                Tables\Columns\IconColumn::make('cctvProfile.enabled')->label('ISAPI')->boolean()->default(false),
                Tables\Columns\TextColumn::make('cctvProfile.state')->label('Cek ISAPI terakhir')->badge()->placeholder('Belum diperiksa')
                    ->color(fn ($state) => $state === 'connected' ? 'success' : 'gray'),
                Tables\Columns\TextColumn::make('cctvProfile.checked_at')->label('Waktu cek')->dateTime('d/m H:i')->placeholder('—'),
                Tables\Columns\IconColumn::make('cctvProfile.live_enabled')->label('Live View')->boolean()->default(false),
            ])
            ->filters([
                Tables\Filters\Filter::make('monitoring_stale')->label('Monitoring stale')
                    ->query(fn (Builder $query) => DeviceHealthService::staleQuery($query)),
                Tables\Filters\SelectFilter::make('owner_unit_id')->label('Unit')->relationship('ownerUnit','nama')->searchable()->preload(),
            ])
            ->actions([CctvActions::group()])
            ->bulkActions([
                Tables\Actions\BulkAction::make('cctvMultiView')->label('Live View kamera terpilih')->icon('heroicon-o-video-camera')
                    ->action(function (Collection $records): void {
                        abort_unless(static::canAccess(), 403);
                        $ids = $records->filter(fn (Device $device) => CctvDevice::canManage($device, auth()->user()) && $device->cctvProfile?->enabled && $device->cctvProfile?->live_enabled)->pluck('id');
                        if ($ids->isEmpty() || $ids->count() > 16) {
                            Notification::make()->title('Pilih 1–16 kamera dengan Live View aktif')->warning()->send();
                            return;
                        }
                        $this->redirect(CctvLiveView::getUrl(['cameras' => $ids->implode(',')]));
                    }),
            ])->defaultSort('nama')->paginated([10,25,50]);
    }
}
