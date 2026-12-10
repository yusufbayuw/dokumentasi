<?php

namespace App\Filament\Pages;

use App\Filament\Actions\CctvActions;
use App\Filament\Widgets\CctvHealthOverview;
use App\Services\CctvFleetService;
use App\Support\CctvGroups;
use App\Support\CctvHealth;
use Filament\Actions;
use Filament\Forms\Components\TextInput;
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

    public function hydrate(): void
    {
        abort_unless(static::canAccess(),403);
    }

    protected function getHeaderWidgets(): array
    {
        return [CctvHealthOverview::class];
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ActionGroup::make([
                Actions\Action::make('checkAll')->label('Periksa semua ISAPI')->icon('heroicon-o-signal')
                    ->requiresConfirmation()->modalDescription('Baca identitas dan waktu kamera dengan kredensial tersimpan. Tidak mengubah kamera.')
                    ->action(fn ()=>$this->queueFleet('check')),
                Actions\Action::make('detailsAll')->label('Refresh detail semua')->icon('heroicon-o-arrow-path')
                    ->requiresConfirmation()->modalDescription('Baca konfigurasi dan kemampuan kamera secara bertahap. Maksimum 200 kamera aktif.')
                    ->action(fn ()=>$this->queueFleet('details')),
                Actions\Action::make('operations')->label('Riwayat operasi')->icon('heroicon-o-clock')->url(CctvOperations::getUrl()),
            ])->label('CCTV Action Group')->icon('heroicon-o-squares-2x2')->button(),
            Actions\Action::make('viewGroups')->label('Kelompok Live View')->icon('heroicon-o-video-camera')->url(CctvViewGroups::getUrl()),
            Actions\Action::make('nvrHealth')->label('NVR Health')->icon('heroicon-o-circle-stack')->url(NvrCenter::getUrl()),
        ];
    }

    private function queueFleet(string $operation, ?array $ids = null): void
    {
        abort_unless(static::canAccess(),403);
        try {
            $result = app(CctvFleetService::class)->start($operation,auth()->user(),$ids);
        } catch (\Illuminate\Validation\ValidationException $e) {
            Notification::make()->title('Operasi tidak dijadwalkan')->body($e->getMessage())->warning()->send();
            return;
        }
        Notification::make()->title('Operasi CCTV dicatat')
            ->body($result['queued'].' diantrikan; '.$result['skipped'].' dilewati (konfigurasi/izin, perangkat sibuk, atau cooldown). Lihat Riwayat Operasi.')
            ->color($result['queued'] ? 'success' : 'warning')->send();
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
                Tables\Columns\TextColumn::make('isapi_health')->label('Kesehatan ISAPI')->badge()
                    ->state(fn (Device $record)=>CctvHealth::isapi($record))
                    ->formatStateUsing(fn ($state)=>CctvHealth::ISAPI_LABELS[$state])
                    ->color(fn ($state)=>match($state){'connected'=>'success','failed'=>'danger','stale'=>'warning',default=>'gray'})
                    ->tooltip(fn (Device $record)=>$record->cctvProfile?->state),
                Tables\Columns\TextColumn::make('clock_drift')->label('Selisih waktu (s)')
                    ->state(fn (Device $record)=>CctvHealth::drift($record))->placeholder('Belum terukur')
                    ->color(fn ($state)=>$state !== null && abs((int)$state)>config('cmdb.cctv.clock_tolerance_seconds',30)?'warning':'gray')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('cctvProfile.checked_at')->label('Waktu cek')->dateTime('d/m H:i')->placeholder('—'),
                Tables\Columns\IconColumn::make('cctvProfile.live_enabled')->label('Live View')->boolean()->default(false),
            ])
            ->filters([
                Tables\Filters\Filter::make('ping_offline')->label('Ping offline')
                    ->query(fn (Builder $q)=>$q->where('monitoring_enabled',true)->where('monitoring_status','offline')
                        ->where('last_checked_at','>=',now()->subMinutes(max(1,(int)config('cmdb.monitoring.stale_minutes',15))))),
                Tables\Filters\Filter::make('isapi_failed')->label('ISAPI bermasalah')
                    ->query(fn (Builder $q)=>$q->whereHas('cctvProfile',fn ($p)=>$p->where('enabled',true)->whereNotNull('checked_at')->where('state','!=','connected'))),
                Tables\Filters\Filter::make('monitoring_stale')->label('Monitoring stale')
                    ->query(fn (Builder $query) => DeviceHealthService::staleQuery($query)),
                Tables\Filters\SelectFilter::make('owner_unit_id')->label('Unit')->relationship('ownerUnit','nama')->searchable()->preload(),
            ])
            ->actions([CctvActions::group()])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('checkSelected')->label('Periksa ISAPI')->icon('heroicon-o-signal')->requiresConfirmation()
                        ->action(fn (Collection $records)=>$this->queueFleet('check',$records->modelKeys())),
                    Tables\Actions\BulkAction::make('detailsSelected')->label('Refresh detail')->icon('heroicon-o-arrow-path')->requiresConfirmation()
                        ->action(fn (Collection $records)=>$this->queueFleet('details',$records->modelKeys())),
                    Tables\Actions\BulkAction::make('clockSelected')->label('Sinkronkan waktu')->icon('heroicon-o-clock')->color('warning')
                        ->requiresConfirmation()->modalDescription('Maksimum 50 kamera online dengan ISAPI sehat. Jam server wajib tersinkronisasi; hanya mode waktu manual yang dapat dikoreksi.')
                        ->action(fn (Collection $records)=>$this->queueFleet('clock',$records->modelKeys())),
                    Tables\Actions\BulkAction::make('rebootSelected')->label('Reboot terpilih')->icon('heroicon-o-power')->color('danger')
                        ->requiresConfirmation()->modalDescription('Maksimum 16 kamera online; reboot diantrikan bertahap; jika jeda 20 detik belum terpenuhi kamera dilewati, tanpa percobaan ulang otomatis. Video/rekaman dapat terputus.')
                        ->action(fn (Collection $records)=>$this->queueFleet('reboot',$records->modelKeys())),
                ])->label('CCTV Action Group'),
                Tables\Actions\BulkAction::make('saveViewGroup')->label('Simpan kelompok Live View')->icon('heroicon-o-bookmark')
                    ->form([TextInput::make('name')->label('Nama kelompok')->required()->maxLength(100)])
                    ->action(function (Collection $records,array $data): void {
                        CctvGroups::save(auth()->user(),['name'=>$data['name'],'device_ids'=>$records->modelKeys()]);
                        Notification::make()->title('Kelompok tersimpan')->success()->send();
                    }),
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
