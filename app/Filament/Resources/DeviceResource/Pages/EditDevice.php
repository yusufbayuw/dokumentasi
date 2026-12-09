<?php

namespace App\Filament\Resources\DeviceResource\Pages;

use App\Filament\Resources\DeviceResource;
use App\Models\Device;
use App\Services\FingerprintConnectionSettings;
use App\Services\FingerprintFleetService;
use App\Support\FingerprintDevice;
use App\Support\FingerprintCommKey;
use Filament\Forms;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditDevice extends EditRecord
{
    protected static string $resource = DeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('fingerprintConnectionSettings')
                ->label('Fingerprint Connection Settings')->icon('heroicon-o-lock-closed')
                ->visible(fn (): bool => FingerprintConnectionSettings::canManage($this->record, auth()->user()))
                ->modalHeading('Fingerprint Connection Settings')
                ->modalDescription('Atur koneksi UDP untuk perangkat ini. COMM Key lama tidak pernah ditampilkan. Simpan konfigurasi dahulu sebelum Test Connection.')
                ->fillForm(fn (): array => app(FingerprintConnectionSettings::class)->formData($this->record, auth()->user()))
                ->form([
                    Forms\Components\Placeholder::make('management_address')->label('IP Management tersimpan')
                        ->content(fn (): string => $this->record->ip?->nama ?? $this->record->managementInterface?->ipAddress?->nama ?? 'Belum diatur'),
                    Forms\Components\Placeholder::make('auth_state')->label('Status autentikasi terakhir')
                        ->content(function (): string {
                            $snapshot = $this->record->fingerprintSnapshot()->first();
                            $label = match ($snapshot?->protocol_state) {
                                'authorized' => 'Sesi diotorisasi', 'unauthorized' => 'Autentikasi ditolak',
                                'no_response' => 'Tidak ada respons', 'rejected' => 'Respons tidak kompatibel',
                                'local_error' => 'Kesalahan lokal', default => 'Belum diperiksa',
                            };
                            return $label.($snapshot?->protocol_checked_at ? ' — '.$snapshot->protocol_checked_at->timezone(config('app.timezone'))->format('d/m/Y H:i T') : '');
                        }),
                    Forms\Components\TextInput::make('port')->label('UDP Port')->integer()->required()->minValue(1)->maxValue(65535)->default(4370),
                    Forms\Components\Placeholder::make('key_status')->label('COMM Key tersimpan')
                        ->content(fn (): string => $this->record->fingerprintConnectionProfile()->first()?->hasCommKey() ? 'Sudah dikonfigurasi' : 'Belum dikonfigurasi'),
                    Forms\Components\TextInput::make('new_comm_key')->label('COMM Key baru')->password()->autocomplete('new-password')
                        ->maxLength(10)->rule('regex:/\A[0-9]{1,10}\z/')
                        ->helperText('Isi hanya untuk mengganti. Kosongkan untuk mempertahankan. Nilai 0 eksplisit diperbolehkan. Jangan masukkan password administrator mesin.'),
                    Forms\Components\Toggle::make('clear_comm_key')->label('Hapus COMM Key tersimpan')->default(false)
                        ->helperText('Aktifkan hanya bila perangkat tidak memerlukan COMM Key.'),
                ])
                ->modalSubmitActionLabel('Simpan koneksi')
                ->action(function (array $data, Actions\Action $action): void {
                    abort_unless(FingerprintConnectionSettings::canManage($this->record, auth()->user()), 403);
                    try {
                        app(FingerprintConnectionSettings::class)->save($this->record, auth()->user(), $data);
                        Notification::make()->title('Konfigurasi koneksi tersimpan')->success()->send();
                    } catch (ValidationException $e) {
                        Notification::make()->title('Konfigurasi koneksi tidak valid')->body('Periksa port, format COMM Key, dan pilihan hapus.')->warning()->send();
                        $action->halt();
                    } catch (Throwable $e) {
                        // Never report a request or trace that may contain a key.
                        Notification::make()->title('Konfigurasi belum dapat disimpan')->body('Pastikan tidak ada operasi fingerprint aktif dan migrasi sudah dijalankan.')->danger()->send();
                        $action->halt();
                    }
                }),
            Actions\Action::make('testFingerprintConnection')
                ->label('Test Connection')->icon('heroicon-o-signal')
                ->visible(fn (): bool => FingerprintConnectionSettings::canManage($this->record, auth()->user()))
                ->requiresConfirmation()
                ->modalDescription('Uji koneksi dan autentikasi dengan IP, port, dan COMM Key tersimpan. Tidak mengubah jam atau reboot.')
                ->action(function (): void {
                    abort_unless(FingerprintConnectionSettings::canManage($this->record, auth()->user()), 403);
                    try {
                        $result = app(FingerprintFleetService::class)->start('connection', auth()->user(), 'individual', [$this->record->id]);
                        Notification::make()->title($result['queued'] ? 'Test Connection diantrikan' : 'Test Connection dilewati')
                            ->body('Run #'.$result['id'].' — lihat Infrastruktur → Fingerprint → Riwayat Operasi.')
                            ->color($result['queued'] ? 'success' : 'warning')->send();
                    } catch (Throwable $e) {
                        Notification::make()->title('Test Connection tidak dapat dijadwalkan')->danger()->send();
                    }
                }),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
