<?php

namespace App\Filament\Actions;

use App\Filament\Pages\CctvLiveView;
use App\Models\Device;
use App\Services\CctvIsapi;
use App\Services\CctvSettings;
use App\Support\CctvDevice;
use App\Support\CctvProtocolException;
use Filament\Forms\Components as F;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ActionGroup;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CctvActions
{
    public static function group(): ActionGroup
    {
        return ActionGroup::make([
            Action::make('cctvSettings')->label('Pengaturan koneksi')->icon('heroicon-o-cog-6-tooth')
                ->visible(self::canManage(...))
                ->fillForm(fn (Device $record) => app(CctvSettings::class)->form($record, auth()->user()))
                ->form([
                    F\Placeholder::make('camera_vendor')->label('Vendor')->content('Hikvision (ISAPI)'),
                    F\Placeholder::make('management_ip')->label('IP management')
                        ->content(fn (Device $record) => $record->ip?->nama ?? $record->managementInterface?->ipAddress?->nama ?? 'Belum ditentukan'),
                    F\Toggle::make('enabled')->label('Aktifkan ISAPI'),
                    F\Select::make('scheme')->label('Protokol')->options(['https' => 'HTTPS', 'http' => 'HTTP (jaringan tepercaya)'])
                        ->required()->live()->afterStateUpdated(fn (Set $set, $state) => $set('port', $state === 'https' ? 443 : 80)),
                    F\TextInput::make('port')->label('Port ISAPI')->integer()->minValue(1)->maxValue(65535)->required(),
                    F\Toggle::make('verify_tls')->label('Verifikasi sertifikat TLS')->helperText('Matikan hanya untuk sertifikat self-signed di jaringan CCTV tepercaya.'),
                    F\Placeholder::make('credential_state')->label('Kredensial')
                        ->content(fn (Device $record) => $record->credentials()->where('credential_type','cctv-isapi')->exists() ? 'Tersimpan (terenkripsi)' : 'Belum tersimpan'),
                    F\TextInput::make('new_username')->label('Username baru')->maxLength(128)->autocomplete('off'),
                    F\TextInput::make('new_password')->label('Password baru')->password()->maxLength(256)->autocomplete('new-password')
                        ->helperText('Isi username dan password bersama untuk mengganti. Kosongkan keduanya untuk mempertahankan.'),
                    F\Toggle::make('clear_credentials')->label('Hapus kredensial tersimpan'),
                    F\Toggle::make('live_enabled')->label('Aktifkan Live View'),
                    F\TextInput::make('rtsp_port')->label('Port RTSP')->integer()->minValue(1)->maxValue(65535)->required(),
                    F\TextInput::make('channel')->label('Nomor kanal')->integer()->minValue(1)->maxValue(64)->required()
                        ->helperText('Kamera IP langsung umumnya kanal 1 (stream 101 / 102).'),
                ])->modalHeading('Pengaturan ISAPI & Live View')->modalSubmitActionLabel('Simpan')
                ->action(function (Device $record, array $data, Action $action): void {
                    self::run($record, $action, fn () => app(CctvSettings::class)->save($record, auth()->user(), $data), 'Pengaturan CCTV tersimpan');
                }),
            Action::make('cctvTest')->label('Test Connection')->icon('heroicon-o-signal')
                ->visible(self::isEnabled(...))
                ->requiresConfirmation()->modalDescription('Memeriksa autentikasi dan membaca identitas kamera tanpa mengubah konfigurasi.')
                ->action(function (Device $record, Action $action): void {
                    self::run($record, $action, fn () => app(CctvIsapi::class)->inspect($record, auth()->user()), 'ISAPI terhubung');
                }),
            Action::make('cctvInspect')->label('Refresh detail & kemampuan')->icon('heroicon-o-arrow-path')
                ->visible(self::isEnabled(...))->requiresConfirmation()
                ->modalDescription('Membaca status, waktu, NTP, konfigurasi video, gambar, dan kemampuan yang tersedia. Tidak mengubah kamera.')
                ->action(function (Device $record, Action $action): void {
                    self::run($record, $action, fn () => app(CctvIsapi::class)->inspect($record, auth()->user(), true), 'Pemeriksaan selesai; lihat Ringkasan');
                }),
            Action::make('cctvSummary')->label('Ringkasan ISAPI')->icon('heroicon-o-information-circle')
                ->visible(self::canManage(...))->modalHeading('Ringkasan CCTV')
                ->modalContent(function (Device $record) {
                    CctvDevice::authorize($record, auth()->user());
                    return view('filament.resources.device-resource.modals.cctv-summary', ['profile' => $record->cctvProfile()->first(), 'device' => $record]);
                })->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
            Action::make('cctvOperate')->label('Kontrol & konfigurasi')->icon('heroicon-o-adjustments-horizontal')
                ->visible(self::isEnabled(...))->modalHeading('Operasi ISAPI')
                ->form([
                    F\Select::make('operation')->label('Operasi')->options([
                        'clock' => 'Sinkronkan waktu (mode manual)', 'ntp' => 'Ubah server NTP IPv4',
                        'video' => 'Ubah video', 'image' => 'Ubah gambar', 'reboot' => 'Reboot kamera',
                    ])->required()->live(),
                    F\TextInput::make('ntp_address')->label('IPv4 server NTP')->rule('ipv4')->required(fn (Get $get) => $get('operation') === 'ntp')->visible(fn (Get $get) => $get('operation') === 'ntp'),
                    F\TextInput::make('ntp_port')->label('Port NTP')->integer()->minValue(1)->maxValue(65535)->default(123)->visible(fn (Get $get) => $get('operation') === 'ntp'),
                    F\Select::make('quality')->label('Stream')->options(['sd' => 'SD', 'hd' => 'HD'])->default('sd')->visible(fn (Get $get) => $get('operation') === 'video'),
                    F\Select::make('codec')->label('Codec')->options(['H.264' => 'H.264 (browser)', 'H.265' => 'H.265'])->visible(fn (Get $get) => $get('operation') === 'video'),
                    F\TextInput::make('width')->label('Lebar (px)')->integer()->minValue(160)->maxValue(8192)->visible(fn (Get $get) => $get('operation') === 'video'),
                    F\TextInput::make('height')->label('Tinggi (px)')->integer()->minValue(120)->maxValue(8192)->visible(fn (Get $get) => $get('operation') === 'video'),
                    F\TextInput::make('fps')->label('FPS')->integer()->minValue(1)->maxValue(60)->visible(fn (Get $get) => $get('operation') === 'video'),
                    F\TextInput::make('bitrate')->label('Bitrate (Kbps)')->integer()->minValue(32)->maxValue(32768)->visible(fn (Get $get) => $get('operation') === 'video'),
                    F\TextInput::make('brightness')->label('Brightness (0–100)')->integer()->minValue(0)->maxValue(100)->visible(fn (Get $get) => $get('operation') === 'image'),
                    F\TextInput::make('contrast')->label('Contrast (0–100)')->integer()->minValue(0)->maxValue(100)->visible(fn (Get $get) => $get('operation') === 'image'),
                    F\TextInput::make('saturation')->label('Saturation (0–100)')->integer()->minValue(0)->maxValue(100)->visible(fn (Get $get) => $get('operation') === 'image'),
                    F\Checkbox::make('confirm')->label('Saya memahami perubahan dapat mengganggu video/rekaman.')->accepted()->required(),
                ])->modalDescription('Kosongkan parameter yang tidak ingin diubah. Hanya parameter yang didukung firmware yang dikirim.')
                ->modalSubmitActionLabel('Jalankan operasi')->color('warning')
                ->action(function (Device $record, array $data, Action $action): void {
                    self::run($record, $action, fn () => app(CctvIsapi::class)->operate($record, auth()->user(), $data), 'Perintah diterima kamera; periksa ulang');
                }),
            Action::make('cctvSnapshot')->label('Snapshot')->icon('heroicon-o-camera')
                ->visible(self::isEnabled(...))
                ->modalHeading(fn (Device $record) => 'Snapshot — '.$record->nama)
                ->modalContent(function (Device $record) {
                    CctvDevice::authorize($record, auth()->user());
                    CctvDevice::profile($record);

                    return view('filament.resources.device-resource.modals.cctv-snapshot', [
                        'snapshotUrl' => route('cctv.snapshot', ['device' => $record], false),
                        'cameraName' => $record->nama,
                    ]);
                })->modalSubmitAction(false)->modalCancelActionLabel('Tutup')->modalWidth('7xl'),
            Action::make('cctvLive')->label('Live View')->icon('heroicon-o-video-camera')
                ->visible(fn (Device $record) => self::isEnabled($record) && $record->cctvProfile?->live_enabled)
                ->url(fn (Device $record) => CctvLiveView::getUrl(['cameras' => $record->id])),
        ])->label('Kelola ISAPI')->icon('heroicon-o-video-camera')->button()->visible(self::canManage(...));
    }

    private static function canManage(Device $record): bool
    {
        return CctvDevice::canManage($record, auth()->user());
    }

    private static function isEnabled(Device $record): bool
    {
        return self::canManage($record) && (bool) $record->cctvProfile?->enabled;
    }

    private static function run(Device $record, Action $action, callable $callback, string $message): void
    {
        CctvDevice::authorize($record, auth()->user());
        try {
            $callback();
            Notification::make()->title($message)->success()->send();
        } catch (ValidationException $e) {
            throw $e;
        } catch (CctvProtocolException $e) {
            Notification::make()->title('Operasi CCTV tidak selesai')->body($e->getMessage())->warning()->send();
            $action->halt();
        } catch (Throwable) {
            Notification::make()->title('Operasi CCTV tidak selesai')->body('Periksa konfigurasi, jaringan, dan izin perangkat.')->danger()->send();
            $action->halt();
        }
    }
}
