<?php

namespace App\Filament\Actions;

use App\Filament\Pages\FingerprintCenter;
use App\Filament\Pages\FingerprintHistory;
use App\Services\FingerprintBulkRebootService;
use App\Services\FingerprintFleetService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

final class FingerprintFleetActions
{
    public const DETAILS = [
        'reboot' => ['rebootAllFingerprint', 'heroicon-o-arrow-path', 'danger', 'Restart seluruh fingerprint secara bertahap; absensi dapat terganggu sementara.'],
        'clock' => ['syncTimeAllFingerprint', 'heroicon-o-clock', 'warning', 'Periksa jam terhadap server yang tersinkronisasi; koreksi hanya jika melebihi toleransi dan verifikasi hasil.'],
        'information' => ['refreshInfoAllFingerprint', 'heroicon-o-information-circle', 'info', 'Perbarui snapshot identitas, serial, firmware dan platform seluruh fingerprint.'],
        'users' => ['syncUsersAllFingerprint', 'heroicon-o-users', 'gray', 'Baca daftar pengguna mesin ke database tanpa menulis atau menghapus pengguna.'],
        'attendance' => ['pullAttendanceAllFingerprint', 'heroicon-o-arrow-down-tray', 'gray', 'Tarik log absensi ke database tanpa menghapus data pada mesin.'],
        'drift' => ['checkTimeDriftAllFingerprint', 'heroicon-o-clock', 'info', 'Periksa selisih waktu mesin dengan server tanpa mengubah jam mesin.'],
        'connection' => ['checkConnectionAllFingerprint', 'heroicon-o-signal', 'info', 'Periksa sesi UDP yang diotorisasi; tidak membaca atau mengubah jam. Gunakan Check Time Drift untuk menguji kesiapan jam.'],
    ];

    public static function group(): ActionGroup
    {
        $actions = [];
        foreach (FingerprintFleetService::OPERATIONS as $operation => $label) {
            [$name, $icon, $color, $tooltip] = self::DETAILS[$operation];
            $action = Action::make($name)->label($label)->icon($icon)->color($color)
                ->tooltip($tooltip)->visible(fn (): bool => FingerprintFleetService::isAdmin(auth()->user()))
                ->requiresConfirmation()->modalHeading($label.'?')
                ->modalDescription(function () use ($tooltip): string {
                    $plan = app(FingerprintBulkRebootService::class)->plan();
                    return $tooltip.' Target seluruh fingerprint ('.$plan['total'].' mesin; '.$plan['eligible'].' dengan IPv4 valid). Filter tabel tidak berlaku. Perangkat sibuk atau cooldown dilewati.';
                })
                ->modalSubmitActionLabel('Jadwalkan')
                ->action(function (array $data) use ($operation): void {
                    abort_unless(FingerprintFleetService::isAdmin(auth()->user()), 403);
                    try {
                        $result = app(FingerprintFleetService::class)->start($operation, auth()->user(), 'manual', null,
                            $operation === 'reboot' ? (bool) ($data['post_reboot'] ?? false) : null);
                        Notification::make()->title('Permintaan fingerprint dicatat')
                            ->body("Run #{$result['id']}: {$result['queued']} diantrikan, {$result['skipped']} dilewati. Pantau Riwayat Operasi.")
                            ->color($result['queued'] ? 'success' : 'warning')->send();
                    } catch (Throwable $e) {
                        Log::error('Gagal menjadwalkan operasi fingerprint.', ['operation' => $operation, 'actor' => auth()->id(), 'error' => $e->getMessage()]);
                        Notification::make()->title('Operasi tidak dapat dijadwalkan')->danger()->send();
                    }
                });
            if ($operation === 'reboot') {
                $action->form([
                    Checkbox::make('post_reboot')->label('Sync Time setelah perangkat siap')->default(true)
                        ->helperText('Cek respons protokol lalu koreksi jam jika diperlukan, dengan validasi waktu server. Tidak mengulang reboot otomatis.'),
                ]);
            }
            $actions[] = $action;
        }
        $actions[] = Action::make('fingerprintCenter')->label('Fingerprint Management')
            ->icon('heroicon-o-finger-print')->tooltip('Buka pusat pengelolaan, kesehatan dan penjadwalan fingerprint.')
            ->url(fn (): string => FingerprintCenter::getUrl());
        $actions[] = Action::make('fingerprintHistory')->label('Operation History')
            ->icon('heroicon-o-clock')->tooltip('Lihat progres, hasil per perangkat dan ulangi operasi non-reboot yang gagal.')
            ->url(fn (): string => FingerprintHistory::getUrl());
        return ActionGroup::make($actions)->label('Fingerprint')->icon('heroicon-o-finger-print')
            ->tooltip('Kelola seluruh mesin fingerprint secara terpusat.')->button()
            ->color('gray')->visible(fn (): bool => FingerprintFleetService::isAdmin(auth()->user()));
    }
}
