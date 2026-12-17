<?php

namespace App\Filament\Pages;

use App\Models\Device;
use App\Services\CctvFleetService;
use App\Services\CctvSettings;
use App\Services\DeviceHealthService;
use App\Support\CctvDevice;
use App\Support\CctvHealth;
use App\Support\CctvRecorderHealth;
use App\Support\CctvRecorderInventory;
use App\Support\MenuXlsx;
use Filament\Actions\Action;
use Filament\Forms\Components as F;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

class NvrCenter extends Page implements HasTable
{
    use InteractsWithTable;

    protected static bool $shouldRegisterNavigation = false;
    protected static ?string $title = 'NVR Center';
    protected static ?string $slug = 'cctv/nvr';
    protected static string $view = 'filament.pages.cctv-nvr';

    public static function canAccess(): bool
    {
        return CctvDevice::canAccess(auth()->user());
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(),403);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('checkAllRecorders')->label('Periksa semua NVR')->icon('heroicon-o-signal')
                ->requiresConfirmation()->modalDescription('Membaca identitas, HDD, kanal dan status rekaman jika didukung firmware. Tidak mengubah NVR.')
                ->action(fn ()=>$this->queueChecks()),
            Action::make('history')->label('Riwayat operasi')->icon('heroicon-o-clock')->url(CctvOperations::getUrl()),
            Action::make('back')->label('Kembali ke CCTV Center')->icon('heroicon-o-arrow-left')->url(CctvCenter::getUrl()),
        ];
    }

    private function queueChecks(?array $ids = null): void
    {
        abort_unless(static::canAccess(),403);
        try {
            $result = app(CctvFleetService::class)->start('recorder',auth()->user(),$ids);
            Notification::make()->title('Pemeriksaan NVR dicatat')->body($result['queued'].' diantrikan, '.$result['skipped'].' dilewati.')->color($result['queued']?'success':'warning')->send();
        } catch (ValidationException $e) {
            Notification::make()->title('Pemeriksaan tidak dijadwalkan')->body($e->getMessage())->warning()->send();
        }
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(),403);
        return $table->query(CctvDevice::recorderQuery())
            ->headerActions(MenuXlsx::actions('nvr-health',['id','nama','ip.nama','ownerUnit.nama','cctvProfile.state','cctvProfile.checked_at'],fn ()=>static::canAccess()))
            ->columns([
                Tables\Columns\TextColumn::make('nama')->label('NVR/DVR')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('ownerUnit.nama')->label('Unit')->placeholder('—'),
                Tables\Columns\TextColumn::make('management_ip')->label('IP')->state(fn (Device $d)=>CctvDevice::inventoryAddress($d))->placeholder('—'),
                Tables\Columns\TextColumn::make('ping')->label('Ping')->state(fn (Device $d)=>app(DeviceHealthService::class)->status($d))
                    ->formatStateUsing(fn ($state)=>app(DeviceHealthService::class)->label($state))->badge()
                    ->color(fn ($state)=>match($state){'online'=>'success','offline'=>'danger','stale'=>'warning',default=>'gray'}),
                Tables\Columns\TextColumn::make('isapi')->label('ISAPI')->state(fn (Device $d)=>CctvHealth::isapi($d))
                    ->formatStateUsing(fn ($state)=>CctvHealth::ISAPI_LABELS[$state])->badge()
                    ->color(fn ($state)=>match($state){'connected'=>'success','failed'=>'danger','stale'=>'warning',default=>'gray'}),
                Tables\Columns\TextColumn::make('storage')->label('HDD')->state(fn (Device $d)=>CctvRecorderHealth::summary($d)['storage'])
                    ->formatStateUsing(fn ($state)=>match($state){'normal'=>'Normal','problem'=>'Bermasalah',default=>'Belum terukur'})
                    ->badge()->color(fn ($state)=>match($state){'normal'=>'success','problem'=>'danger',default=>'gray'}),
                Tables\Columns\TextColumn::make('capacity')->label('Kapasitas (GB)')->state(fn (Device $d)=>self::gb(CctvRecorderHealth::summary($d)['capacity_mb']))->placeholder('—'),
                Tables\Columns\TextColumn::make('free')->label('Sisa (GB)')->state(fn (Device $d)=>self::gb(CctvRecorderHealth::summary($d)['free_mb']))->placeholder('—'),
                Tables\Columns\TextColumn::make('storage_used')->label('HDD terpakai (%)')->state(function (Device $d) {
                    $s = CctvRecorderHealth::summary($d);
                    return $s['capacity_mb'] > 0 && $s['free_mb'] !== null
                        ? round(100 * ($s['capacity_mb'] - $s['free_mb']) / $s['capacity_mb'],1) : null;
                })->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('channel_status')->label('Kanal online/offline')->state(function (Device $d) {
                    $s = CctvRecorderHealth::summary($d);
                    return $s['online']===null?null:$s['online'].' / '.$s['offline'];
                })->placeholder('—'),
                Tables\Columns\TextColumn::make('recording_faults')->label('Error rekaman')->state(fn (Device $d)=>CctvRecorderHealth::summary($d)['recording_faults'])
                    ->placeholder('—')->color(fn ($state)=>$state>0?'danger':'gray'),
                Tables\Columns\TextColumn::make('cctvProfile.checked_at')->label('Cek terakhir')->dateTime('d/m H:i')->placeholder('—'),
            ])->actions([
                Tables\Actions\Action::make('settings')->label('Pengaturan ISAPI')->icon('heroicon-o-cog-6-tooth')
                    ->fillForm(fn (Device $record)=>app(CctvSettings::class)->form($record,auth()->user(),true))
                    ->form([
                        F\Toggle::make('enabled')->label('Aktifkan ISAPI baca-saja'),
                        F\Select::make('scheme')->label('Protokol')->options(['https'=>'HTTPS','http'=>'HTTP (jaringan tepercaya)'])
                            ->required()->live()->afterStateUpdated(fn (Set $set,$state)=>$set('port',$state==='https'?443:80)),
                        F\TextInput::make('port')->label('Port ISAPI')->integer()->minValue(1)->maxValue(65535)->required(),
                        F\Toggle::make('verify_tls')->label('Verifikasi sertifikat TLS'),
                        F\Placeholder::make('credential_state')->label('Kredensial')->content(fn (Device $record)=>
                            $record->credentials()->where('credential_type','cctv-isapi')->exists()?'Tersimpan (terenkripsi)':'Belum tersimpan'),
                        F\TextInput::make('new_username')->label('Username baru')->maxLength(128)->autocomplete('off'),
                        F\TextInput::make('new_password')->label('Password baru')->password()->maxLength(256)->autocomplete('new-password')
                            ->helperText('Kosongkan username dan password untuk mempertahankan akun. Gunakan akun NVR baca-saja jika tersedia.'),
                        F\Toggle::make('clear_credentials')->label('Hapus kredensial tersimpan'),
                    ])->action(function (Device $record,array $data): void {
                        $settings = app(CctvSettings::class);
                        $settings->save($record,auth()->user(),array_replace($settings->form($record,auth()->user(),true),$data,['live_enabled'=>false]),true);
                        Notification::make()->title('Pengaturan NVR tersimpan')->success()->send();
                    }),
                Tables\Actions\Action::make('check')->label('Periksa')->icon('heroicon-o-signal')
                    ->visible(fn (Device $d)=>(bool)$d->cctvProfile?->enabled)->requiresConfirmation()
                    ->action(fn (Device $record)=>$this->queueChecks([$record->id])),
                Tables\Actions\Action::make('channelSnapshot')->label('Snapshot kanal')->icon('heroicon-o-camera')
                    ->visible(fn (Device $record) => CctvRecorderHealth::snapshotOptions($record) !== [])
                    ->modalHeading(fn (Device $record) => 'Snapshot NVR — '.$record->nama)
                    ->form([
                        F\Select::make('stream')->label('Kanal kamera')->searchable()->live()
                            ->options(fn (Device $record) => CctvRecorderHealth::snapshotOptions($record)),
                        F\Placeholder::make('viewer')->hiddenLabel()
                            ->content(function (\Filament\Forms\Get $get, Device $record) {
                                CctvDevice::authorizeRecorder($record,auth()->user());
                                $stream = $get('stream');
                                if ((! is_string($stream) && ! is_int($stream)) || ! array_key_exists($stream,CctvRecorderHealth::snapshotOptions($record))) {
                                    return 'Pilih kanal untuk mengambil snapshot.';
                                }
                                return view('filament.pages.modals.nvr-snapshot',[
                                    'viewerKey'=>$record->id.'-'.$stream.'-'.$record->cctvProfile->revision,
                                    'snapshotUrl'=>route('cctv.nvr-snapshot',['device'=>$record,'stream'=>$stream,'revision'=>$record->cctvProfile->revision]),
                                    'cameraName'=>$record->nama.' / '.CctvRecorderHealth::snapshotOptions($record)[$stream],
                                ]);
                            }),
                    ])->modalSubmitAction(false)->modalCancelActionLabel('Tutup')->modalWidth('7xl'),
                Tables\Actions\Action::make('details')->label('Detail')->icon('heroicon-o-eye')
                    ->modalHeading(fn (Device $record)=>'NVR — '.$record->nama)
                    ->modalContent(function (Device $record) {
                        return view('filament.pages.modals.nvr-health',[
                            'device'=>$record, 'reconciliation'=>CctvRecorderInventory::compare($record,auth()->user()),
                        ]);
                    })->modalSubmitAction(false)->modalCancelActionLabel('Tutup')->modalWidth('7xl'),
                Tables\Actions\Action::make('exportChannels')->label('Ekspor kanal XLSX')->icon('heroicon-o-arrow-down-tray')
                    ->visible(fn (Device $record) => CctvHealth::isapi($record) === 'connected' && CctvRecorderHealth::channelDetails($record) !== [])
                    ->action(function (Device $record) {
                        $audit = CctvRecorderInventory::compare($record,auth()->user());
                        abort_unless($audit['fresh'] && $audit['rows'] !== [],409);
                        return MenuXlsx::downloadRows('nvr-kanal-'.$record->id,
                            ['NVR','Waktu cek NVR','Kanal','Nama dilaporkan','IPv4 dilaporkan','Rekonsiliasi IP (bukan identitas)','Kandidat/perangkat CMDB','Jumlah perangkat CMDB'],
                            array_map(fn ($row) => [
                                $record->nama,$record->cctvProfile->checked_at->toDateTimeString(),$row['id'],$row['name'],$row['ip'],
                                CctvRecorderInventory::LABELS[$row['inventory_status']],$row['inventory_name'],$row['inventory_count'],
                            ],$audit['rows']));
                    }),
            ])->defaultSort('nama')->paginated([10,25,50])
            ->emptyStateHeading('Belum ada NVR/DVR dalam inventaris')
            ->emptyStateDescription('Gunakan tipe perangkat dengan kode atau nama NVR, DVR, atau XVR. Konfigurasikan akun ISAPI secara manual.');
    }

    private static function gb(?float $mb): ?string
    {
        return $mb===null?null:number_format($mb/1024,2);
    }
}
