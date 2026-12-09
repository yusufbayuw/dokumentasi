<?php

namespace App\Filament\Pages;

use App\Models\AaaBackend;
use App\Models\Device;
use App\Services\AaaInventoryService;
use App\Services\AaaLocalChangeService;
use App\Support\AaaAccess;
use App\Support\AaaEndpoint;
use App\Support\AaaInventoryException;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Throwable;

class AaaBackendConnections extends AaaBasePage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Backend Connections';
    protected static ?string $navigationIcon = 'heroicon-o-server';
    protected static ?string $slug = 'aaa/connections';
    protected static ?int $navigationSort = 1;

    private static function schema(?AaaBackend $record = null): array
    {
        return [
            TextInput::make('name')->label('Nama backend')->required()->maxLength(120),
            Select::make('device_id')->label('Perangkat CMDB (opsional)')
                ->options(fn () => Device::query()->orderBy('nama')->pluck('nama','id'))
                ->searchable()->preload(),
            Select::make('mode')->label('Mode')->options(AaaBackend::MODES)->required()->live()
                ->disabled($record !== null)->dehydrated(),
            Select::make('endpoint_key')->label('Endpoint yang diizinkan server')
                ->options(fn (Get $get): array => AaaEndpoint::options((string) $get('mode')))
                ->required()->searchable()->disabled($record !== null)->dehydrated()
                ->helperText('Ditentukan operator server melalui AAA_ENDPOINTS_JSON; tidak menerima URL/DSN bebas.'),
            TextInput::make('username')->label('Akun layanan read-only')->required()->maxLength(191),
            TextInput::make('new_password')->label('Password akun layanan')->password()->autocomplete('new-password')
                ->required($record === null)->maxLength(1024)
                ->helperText('Kosongkan saat edit untuk mempertahankan. Password lama tidak ditampilkan.'),
            Toggle::make('enabled')->label('Aktifkan koneksi')->default(false)->live()
                ->helperText('Tidak mengubah konfigurasi autentikasi pada backend.'),
            Toggle::make('auto_refresh')->label('Refresh otomatis')->default(false)
                ->visible(fn (Get $get): bool => (bool) $get('enabled'))
                ->helperText('Baca inventaris setiap '.AaaInventoryService::autoRefreshMinutes().' menit. Menyimpan pilihan aktif memberi persetujuan dari akun Anda; berhenti jika izin akun dicabut.'),
            Placeholder::make('read_only')->label('Hak akses')
                ->content('Gunakan akun RouterOS read/rest-api tanpa write/sensitive atau akun SQL SELECT-only.'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addBackend')->label('Tambah Backend')->icon('heroicon-o-plus')
                ->form(self::schema())->action(function (array $data, Action $action): void {
                    abort_unless(static::canAccess(), 403);
                    try {
                        app(AaaInventoryService::class)->save(auth()->user(), $data);
                        Notification::make()->title('Backend tersimpan')->success()->send();
                    } catch (AaaInventoryException $e) {
                        Notification::make()->title('Backend tidak tersimpan')->body(e($e->getMessage()))->warning()->send();
                        $action->halt();
                    } catch (Throwable $e) {
                        Notification::make()->title('Backend tidak dapat disimpan')->danger()->send();
                        $action->halt();
                    }
                }),
        ];
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);
        return $table->query(AaaBackend::query()->with(['device','localWriter:aaa_backend_id,username,enabled','autoRefreshActor:id,name,is_active','autoRefreshActor.roles'])->select([
                'id','device_id','name','mode','endpoint_key','username','enabled','auto_refresh_by','last_status','last_success_at','created_at','updated_at',
            ]))
            ->headerActions(\App\Support\MenuXlsx::actions(
                'aaa-backends', ['id','name','device_id','device.nama','mode','endpoint_key','enabled','last_status','last_success_at'],
                fn (): bool => static::canAccess(),
                fn (): bool => static::canAccess(),
                ['name','device_id','mode','endpoint_key','username','new_password'],
                function (array $rows): void {
                    foreach ($rows as $index => $row) {
                        $data = \App\Support\MenuXlsx::validate($row, [
                            'name'=>'required|string|max:120','device_id'=>'nullable|integer|exists:devices,id',
                            'mode'=>'required|in:'.implode(',', array_keys(AaaBackend::MODES)),
                            'endpoint_key'=>'required|string|max:80','username'=>'required|string|max:191',
                            'new_password'=>'required|string|max:1024',
                        ],$index);
                        app(AaaInventoryService::class)->save(auth()->user(), $data + ['enabled'=>false,'auto_refresh'=>false]);
                    }
                },
            ))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Backend')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('mode')->label('Mode')->badge()->formatStateUsing(fn ($state)=>AaaBackend::MODES[$state] ?? $state),
                Tables\Columns\TextColumn::make('device.nama')->label('CMDB')->placeholder('—'),
                Tables\Columns\TextColumn::make('endpoint_key')->label('Endpoint')->searchable(),
                Tables\Columns\IconColumn::make('enabled')->label('Aktif')->boolean(),
                Tables\Columns\TextColumn::make('writer_state')->label('Provisioning')->badge()
                    ->state(fn (AaaBackend $record)=>(AaaLocalChangeService::policy($record)::configured($record,auth()->user()) && $record->localWriter?->enabled && ($record->mode !== 'freeradius' || $record->enabled) ? 'Aktif' : 'Read-only'))
                    ->color(fn ($state)=>$state==='Aktif'?'warning':'gray'),
                Tables\Columns\TextColumn::make('refresh_schedule')->label('Refresh otomatis')->badge()
                    ->state(fn (AaaBackend $record) => ! $record->enabled || ! $record->auto_refresh_by ? 'Nonaktif'
                        : (AaaAccess::allowed($record->autoRefreshActor) ? AaaInventoryService::autoRefreshMinutes().' menit (opt-in)' : 'Perlu persetujuan ulang'))
                    ->color(fn ($state) => $state === 'Perlu persetujuan ulang' ? 'warning' : 'gray'),
                Tables\Columns\TextColumn::make('last_status')->label('Refresh terakhir')->badge()->placeholder('Belum diuji')
                    ->color(fn ($state)=>match($state){'success'=>'success','failed'=>'danger','queued','running'=>'info',default=>'gray'}),
                Tables\Columns\TextColumn::make('last_success_at')->label('Snapshot terverifikasi')->dateTime('d/m/Y H:i')->placeholder('Belum ada'),
            ])->filters([
                Tables\Filters\SelectFilter::make('mode')->options(AaaBackend::MODES),
                Tables\Filters\TernaryFilter::make('enabled'),
            ])->actions([
                Tables\Actions\Action::make('configure')->label('Pengaturan')->icon('heroicon-o-cog-6-tooth')
                    ->visible(fn (?AaaBackend $record): bool => $record !== null)
                    ->form(fn (AaaBackend $record): array => self::schema($record))
                    ->fillForm(fn (AaaBackend $record): array => [
                        'name'=>$record->name,'device_id'=>$record->device_id,'mode'=>$record->mode,
                        'endpoint_key'=>$record->endpoint_key,'username'=>$record->username,'enabled'=>$record->enabled,'auto_refresh'=>$record->auto_refresh_by !== null,'new_password'=>null,
                    ])
                    ->action(function (AaaBackend $record, array $data, Tables\Actions\Action $action): void {
                        abort_unless(static::canAccess(), 403);
                        // Immutable backend identity comes from persisted record.
                        $data['mode'] = $record->mode;
                        $data['endpoint_key'] = $record->endpoint_key;
                        try {
                            app(AaaInventoryService::class)->save(auth()->user(), $data, $record->id);
                            Notification::make()->title('Pengaturan tersimpan')->success()->send();
                        } catch (AaaInventoryException $e) {
                            Notification::make()->title('Pengaturan tidak tersimpan')->body(e($e->getMessage()))->warning()->send();
                            $action->halt();
                        } catch (Throwable $e) {
                            Notification::make()->title('Pengaturan tidak dapat disimpan')->danger()->send();
                            $action->halt();
                        }
                    }),
                Tables\Actions\Action::make('configureWriter')->label('Akun Layanan Write')->icon('heroicon-o-lock-closed')->color('warning')
                    ->visible(fn(?AaaBackend $record)=>$record!==null && AaaLocalChangeService::policy($record)::configured($record,auth()->user()))
                    ->modalDescription('Akun layanan terpisah untuk provisioning backend ini. Tidak boleh memakai admin atau akun inventory. Aktifkan hanya setelah uji staging.')
                    ->fillForm(fn(AaaBackend $record)=>['username'=>$record->localWriter?->username,'enabled'=>$record->localWriter?->enabled??false,'new_password'=>null])
                    ->form(fn(AaaBackend $record)=>[
                        TextInput::make('username')->label('Username akun write')->required()->maxLength(191),
                        TextInput::make('new_password')->label('Password akun write')->password()->autocomplete('new-password')->maxLength(1024)
                            ->required($record->localWriter===null)->helperText('Kosongkan untuk mempertahankan password lama.'),
                        Toggle::make('enabled')->label('Aktifkan provisioning')->default(false),
                    ])
                    ->action(function(AaaBackend $record,array $data,Tables\Actions\Action $action): void {
                        abort_unless(static::canAccess(),403);
                        try {
                            app(AaaLocalChangeService::class)->configureWriter(auth()->user(),$record->id,$data);
                            Notification::make()->title('Konfigurasi writer tersimpan')->success()->send();
                        } catch(AaaInventoryException $e) {
                            Notification::make()->title('Konfigurasi tidak tersimpan')->body(e($e->getMessage()))->warning()->send();
                            $action->halt();
                        } catch(Throwable $e) {
                            Notification::make()->title('Konfigurasi tidak dapat disimpan')->danger()->send();
                            $action->halt();
                        }
                    }),
                Tables\Actions\Action::make('refreshInventory')->label('Test & Refresh')->icon('heroicon-o-arrow-path')
                    ->visible(fn (?AaaBackend $record): bool => $record !== null && $record->enabled)
                    ->requiresConfirmation()->modalDescription('Baca daftar akun dan profil dari backend ini. Tidak ada perubahan pada router atau database RADIUS.')
                    ->action(function (AaaBackend $record): void {
                        abort_unless(static::canAccess(), 403);
                        try {
                            $id = app(AaaInventoryService::class)->request(auth()->user(), $record->id);
                            Notification::make()->title('Refresh diantrikan')->body('Run #'.$id.' — lihat Refresh History.')->success()->send();
                        } catch (AaaInventoryException $e) {
                            Notification::make()->title('Refresh tidak diantrikan')->body(e($e->getMessage()))->warning()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title('Refresh tidak dapat diantrikan')->danger()->send();
                        }
                    }),
            ])->poll('10s')->defaultSort('name')->paginated([10,25,50])
            ->emptyStateHeading('Belum ada backend AAA')->emptyStateDescription('Daftarkan endpoint pada konfigurasi server, kemudian tambahkan backend.');
    }
}
