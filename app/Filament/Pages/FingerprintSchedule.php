<?php

namespace App\Filament\Pages;

use App\Services\FingerprintFleetService;
use App\Services\ServerClockHealth;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Throwable;

class FingerprintSchedule extends FingerprintBasePage
{
    protected static ?string $title = 'Penjadwalan Fingerprint';
    protected static ?string $slug = 'fingerprint/schedule';
    protected static string $view = 'filament.pages.fingerprint-schedule';

    public ?array $data = [];

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->form->fill(FingerprintFleetService::settings());
    }

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\ActionGroup::make([
                \Filament\Actions\Action::make('exportScheduleXlsx')->label('Ekspor / Template XLSX')
                    ->icon('heroicon-o-arrow-down-tray')->action(function () {
                        abort_unless(static::canAccess(), 403);
                        return \App\Support\MenuXlsx::downloadRows('jadwal-fingerprint', ['key','value'],
                            \App\Support\FingerprintScheduleXlsx::rows(FingerprintFleetService::settings()));
                    }),
                \Filament\Actions\Action::make('importScheduleXlsx')->label('Impor XLSX')->icon('heroicon-o-arrow-up-tray')
                    ->visible(fn () => \App\Support\MenuXlsx::localUploads())
                    ->modalDescription('Gunakan hasil Ekspor XLSX sebagai template. Impor hanya mengisi formulir ini; periksa seluruh jadwal dan tekan Simpan secara manual. Tidak menjalankan operasi mesin.')
                    ->form([Forms\Components\FileUpload::make('file')->label('File XLSX')
                        ->storeFiles(false)->disk('local')->visibility('private')
                        ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->maxSize(\App\Support\AaaWorkbook::maxKib())->required()->previewable(false)])
                    ->action(function (array $data): void {
                        abort_unless(static::canAccess() && \App\Support\MenuXlsx::localUploads(), 403);
                        $file = $data['file'] ?? null;
                        try {
                            if (! $file instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile
                                || strtolower($file->getClientOriginalExtension()) !== 'xlsx') {
                                throw new \App\Support\AaaInventoryException('Gunakan file XLSX dari ekspor jadwal.');
                            }
                            $rows = \App\Support\AaaWorkbook::readFields($file->getRealPath(), ['key','value'], maxRows:count(\App\Support\FingerprintScheduleXlsx::rows(FingerprintFleetService::defaults())));
                            $this->form->fill(\App\Support\FingerprintScheduleXlsx::parse($rows));
                            Notification::make()->title('Jadwal dimuat ke formulir')->body('Belum disimpan. Periksa lalu tekan Simpan.')->success()->send();
                        } catch (\App\Support\AaaInventoryException $e) {
                            Notification::make()->title('Impor ditolak')->body(e($e->getMessage()))->warning()->send();
                        } catch (Throwable) {
                            Notification::make()->title('Impor gagal')->danger()->send();
                        } finally {
                            if ($file instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile) {
                                try {$file->delete();} catch (Throwable) {}
                            }
                        }
                    }),
            ])->label('Excel (XLSX)')->icon('heroicon-o-document-text')->button(),
        ];
    }

    public function form(Form $form): Form
    {
        $tabs = [];
        foreach (FingerprintFleetService::OPERATIONS as $operation => $label) {
            $prefix = 'schedules.'.$operation.'.';
            $options = ['daily' => 'Harian pada jam yang dipilih'];
            if ($operation !== 'reboot') {
                $options['interval'] = 'Interval (kelipatan waktu '.config('app.timezone').')';
            }
            $tabs[] = Forms\Components\Tabs\Tab::make($label)->schema([
                Forms\Components\Toggle::make($prefix.'enabled')->label($operation === 'clock' ? 'Aktifkan Sync Time otomatis' : 'Aktifkan jadwal')->live()
                    ->helperText($operation === 'clock' ? 'Cek dan koreksi jam hanya jika selisih melebihi toleransi. Disarankan interval 15 menit, setiap hari.' : null),
                Forms\Components\Select::make($prefix.'frequency')->label('Frekuensi')->options($options)->required()->live(),
                Forms\Components\TextInput::make($prefix.'time')->label('Jam pelaksanaan (HH:MM, '.config('app.timezone').')')
                    ->regex('/^(?:[01]\d|2[0-3]):[0-5]\d$/D')->required()
                    ->visible(fn (Forms\Get $get) => $get($prefix.'frequency') !== 'interval'),
                Forms\Components\Select::make($prefix.'interval')->label('Interval (menit)')
                    ->options(array_combine([15,30,60,120,240,360,720,1440], [15,30,60,120,240,360,720,1440]))
                    ->required()->visible(fn (Forms\Get $get) => $get($prefix.'frequency') === 'interval'),
                Forms\Components\CheckboxList::make($prefix.'days')->label('Hari pelaksanaan')
                    ->options([1=>'Senin',2=>'Selasa',3=>'Rabu',4=>'Kamis',5=>'Jumat',6=>'Sabtu',7=>'Minggu'])
                    ->columns(4)->columnSpanFull()->required(),
                Forms\Components\Select::make($prefix.'exclude')->label('Pengecualian perangkat')
                    ->multiple()->searchable()->preload()->options(fn () => FingerprintFleetService::devices()->orderBy('nama')->pluck('nama', 'id'))
                    ->helperText($operation === 'reboot' ? 'Reboot hanya untuk perangkat dengan Auto Reboot (opt-in). Jika jadwal kustom tidak aktif, jadwal legacy '.config('cmdb.fingerprint.legacy_reboot_time').' tetap berlaku.' : 'Semua fingerprint selain perangkat yang dipilih.')->columnSpanFull(),
            ])->columns(2);
        }

        return $form->statePath('data')->schema([
            Forms\Components\Section::make('Otomasi global')->description('Waktu menggunakan '.config('app.timezone').'. Master OFF menonaktifkan jadwal baru, bukan reboot opt-in legacy pukul '.config('cmdb.fingerprint.legacy_reboot_time').'.')->schema([
                Forms\Components\Toggle::make('enabled')->label('Aktifkan otomasi baru'),
                Forms\Components\Toggle::make('notify')->label('Database notification jika gagal'),
            ])->columns(2),
            Forms\Components\Section::make('Sync Time — referensi dan toleransi')->description('Server aplikasi menjadi referensi waktu '.config('app.timezone').'; penulisan waktu ditolak jika worker tidak dapat memastikan jam OS tersinkronisasi. Check Time Drift tetap merupakan perbandingan baca-saja.')->schema([
                Forms\Components\Placeholder::make('server_clock_status')->label('Status jam OS (server web)')
                    ->content(fn (): string => app(ServerClockHealth::class)->status()['message'])
                    ->helperText('Worker memeriksa status OS-nya sendiri sebelum koreksi. Ini indikator sinkronisasi OS, bukan jaminan akurasi absolut.'),
                Forms\Components\TextInput::make('tolerance')->label('Toleransi selisih semua Sync Time (detik)')->integer()->minValue(1)->maxValue(30)->required()
                    ->helperText('Default 3 detik. Jam di dalam toleransi tidak ditulis ulang.'),
                Forms\Components\Toggle::make('clock_on_reconnect')->label('Cek dan koreksi setelah koneksi pulih')
                    ->helperText('Memerlukan otomasi global dan jadwal Sync Time aktif. Dijalankan saat Check Connection mendeteksi perangkat pulih, mengikuti hari dan pengecualian jadwal Sync Time.')->columnSpanFull(),
            ])->columns(2),
            Forms\Components\Section::make('Post-Reboot')->description('Sync Time setelah reboot menggunakan referensi dan toleransi yang sama. Sinkronisasi otomatis hanya jika master aktif, opsi ini aktif, dan perangkat merespons protokol fingerprint.')->schema([
                Forms\Components\Toggle::make('post_reboot')->label('Sync Time setelah reboot terjadwal')->columnSpanFull(),
                Forms\Components\TextInput::make('initial_delay')->label('Tunggu awal (detik)')->integer()->minValue(10)->maxValue(120)->required(),
                Forms\Components\TextInput::make('probe_interval')->label('Interval cek (detik)')->integer()->minValue(10)->maxValue(120)->required(),
                Forms\Components\TextInput::make('max_wait')->label('Batas tunggu (detik)')->integer()->minValue(60)->maxValue(900)->required(),
            ])->columns(2),
            Forms\Components\Tabs::make('Jadwal')->tabs($tabs)->columnSpanFull(),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        try {
            FingerprintFleetService::saveSettings(auth()->user(), $data);
            $this->form->fill(FingerprintFleetService::settings());
            Notification::make()->title('Konfigurasi fingerprint tersimpan')->success()->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title('Konfigurasi tidak dapat disimpan')->danger()->send();
        }
    }
}
