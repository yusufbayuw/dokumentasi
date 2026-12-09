<?php

namespace App\Filament\Pages;

use App\Filament\Actions\FingerprintFleetActions;
use App\Filament\Resources\DeviceResource;
use App\Filament\Widgets\FingerprintHealthOverview;
use App\Filament\Widgets\FingerprintTimeDriftChart;
use App\Models\Device;
use App\Services\FingerprintFleetService;
use App\Support\FingerprintHealth;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class FingerprintCenter extends FingerprintBasePage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationGroup = 'Infrastruktur';
    protected static ?string $navigationIcon = 'heroicon-o-finger-print';
    protected static ?string $navigationLabel = 'Fingerprint';
    protected static ?string $title = 'Fingerprint Management';
    protected static ?string $slug = 'fingerprint';
    protected static ?int $navigationSort = 2;
    protected static string $view = 'filament.pages.fingerprint-table';

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    protected function getHeaderActions(): array
    {
        return [FingerprintFleetActions::group()];
    }

    protected function getHeaderWidgets(): array
    {
        return [FingerprintHealthOverview::class, FingerprintTimeDriftChart::class];
    }

    public function table(Table $table): Table
    {
        $settings = FingerprintFleetService::settings();
        $freshness = FingerprintHealth::freshnessMinutes($settings);
        return $table
            ->query(FingerprintFleetService::devices()->with(['fingerprintSnapshot', 'ip', 'managementInterface.ipAddress', 'ownerUnit']))
            ->headerActions(\App\Support\MenuXlsx::actions(
                'fingerprintcenter', ['id', 'nama', 'ownerUnit.nama', 'ip.nama', 'managementInterface.ipAddress.nama', 'fingerprintSnapshot.protocol_checked_at', 'fingerprintSnapshot.time_drift_seconds', 'fingerprintSnapshot.clock_checked_at', 'fingerprintSnapshot.users_synced_at', 'fingerprintSnapshot.attendance_synced_at', 'auto_reboot_enabled'],
                fn (): bool => static::canAccess(),
            ))
            ->columns([
                Tables\Columns\TextColumn::make('nama')->label('Perangkat')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('ownerUnit.nama')->label('Unit')->placeholder('—')->sortable(),
                Tables\Columns\TextColumn::make('management_ip')->label('IP Management')
                    ->state(fn (Device $record) => $record->ip?->nama ?? $record->managementInterface?->ipAddress?->nama)->placeholder('—'),
                Tables\Columns\TextColumn::make('protocol_status')->label('Respons UDP')->badge()
                    ->state(fn (Device $record) => FingerprintHealth::status($record->fingerprintSnapshot, $freshness))
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'online' => 'Terhubung', 'offline' => 'Tidak merespons', 'stale' => 'Data lama',
                        'unauthorized' => 'Autentikasi ditolak', 'incompatible' => 'Respons tidak kompatibel',
                        'error' => 'Kesalahan lokal', default => 'Perlu diperiksa ulang',
                    })->color(fn (string $state) => match ($state) {
                        'online' => 'success', 'offline', 'error' => 'danger', 'stale', 'unauthorized', 'incompatible' => 'warning', default => 'gray',
                    })->tooltip(fn (Device $record) => $record->fingerprintSnapshot?->protocol_message),
                Tables\Columns\TextColumn::make('clock_status')->label('Kesiapan jam')->badge()
                    ->state(fn (Device $record) => FingerprintHealth::clockStatus($record->fingerprintSnapshot, $freshness))
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'ready' => 'Siap', 'failed' => 'Gagal dibaca/ditulis', 'untrusted' => 'Referensi server tidak valid', 'stale' => 'Data lama', default => 'Belum diperiksa',
                    })->color(fn (string $state) => match ($state) {'ready' => 'success', 'failed' => 'danger', 'stale', 'untrusted' => 'warning', default => 'gray'})
                    ->tooltip(fn (Device $record) => $record->fingerprintSnapshot?->clock_error),
                Tables\Columns\TextColumn::make('fingerprintSnapshot.protocol_checked_at')->label('Cek terakhir')->dateTime('d/m H:i:s')->placeholder('—'),
                Tables\Columns\TextColumn::make('fingerprintSnapshot.time_drift_seconds')->label('Time Drift (s)')->placeholder('—')
                    ->color(fn ($state) => abs((int) $state) > $settings['tolerance'] ? 'warning' : 'gray')->sortable()
                    ->tooltip('Pengukuran berhasil terakhir; lihat Kesiapan jam dan Waktu diukur untuk status terkini.'),
                Tables\Columns\TextColumn::make('fingerprintSnapshot.clock_checked_at')->label('Waktu diukur')->dateTime('d/m H:i')->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('fingerprintSnapshot.users_synced_at')->label('Sync Users')->dateTime('d/m H:i')->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('fingerprintSnapshot.attendance_synced_at')->label('Pull Attendance')->dateTime('d/m H:i')->placeholder('—')->toggleable(),
                Tables\Columns\IconColumn::make('auto_reboot_enabled')->label('Auto Reboot')->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('owner_unit_id')->label('Unit')->relationship('ownerUnit', 'nama')->searchable()->preload(),
            ])
            ->actions([
                Tables\Actions\Action::make('editDevice')->label('Pengaturan perangkat')->icon('heroicon-o-cog-6-tooth')
                    ->tooltip('Ubah opt-in reboot dan konfigurasi perangkat existing.')
                    ->url(fn (Device $record) => DeviceResource::getUrl('edit', ['record' => $record])),
            ])->defaultSort('nama')->poll('10s')->paginated([10, 25, 50]);
    }
}
