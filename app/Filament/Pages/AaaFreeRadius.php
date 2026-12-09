<?php

namespace App\Filament\Pages;

use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
use App\Services\AaaFreeRadiusManager;
use App\Support\AaaFreeRadiusPolicy;
use App\Support\AaaInventoryException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Throwable;

class AaaFreeRadius extends AaaInventoryPage
{
    protected static ?string $title = 'FreeRADIUS';
    protected static ?string $slug = 'aaa/freeradius';
    protected static ?string $navigationIcon = 'heroicon-o-shield-check';
    protected static ?int $navigationSort = 4;
    protected static string $mode = 'freeradius';
    protected static string $view = 'filament.pages.aaa-freeradius-table';
    protected static array $categories = ['radius_user', 'radius_group', 'radius_membership'];

    private static function backends(): array
    {
        if (! static::canAccess() || ! config('aaa.freeradius_write_enabled', false)) {
            return [];
        }

        return AaaBackend::query()->select(['id','name','mode','endpoint_key','username','enabled','last_status','last_success_at'])
            ->where('mode', 'freeradius')->where('enabled', true)
            ->with('localWriter:aaa_backend_id,username,enabled')->orderBy('name')->get()
            ->filter(fn (AaaBackend $backend) => AaaFreeRadiusPolicy::ready($backend, auth()->user()))
            ->pluck('name', 'id')->all();
    }

    private static function groups(?int $backendId): array
    {
        if (! $backendId || ! array_key_exists($backendId, self::backends())) {
            return [];
        }

        return AaaInventoryEntry::query()->where('aaa_backend_id', $backendId)->where('category', 'radius_group')
            ->orderBy('name')->pluck('name', 'name')->all();
    }

    private static function groupField(?int $backendId = null): Select
    {
        return Select::make('group')->label('Grup / profil')
            ->options(fn (Get $get) => self::groups($backendId ?? (int) $get('backend_id')))
            ->searchable()->placeholder('Tanpa grup')->helperText('Pilih grup sederhana yang tersedia pada backend ini.');
    }

    private static function passwordField(): TextInput
    {
        return TextInput::make('new_password')->label('Password baru')->password()->autocomplete('new-password')
            ->minLength(12)->maxLength(128)->required()->helperText('Password tidak ditampilkan kembali.');
    }

    private static function groupFields(): array
    {
        return [
            TextInput::make('upload')->label('Upload (Mbps)')->integer()->minValue(1)->maxValue(100000)->required(),
            TextInput::make('download')->label('Download (Mbps)')->integer()->minValue(1)->maxValue(100000)->required(),
            TextInput::make('session_timeout')->label('Batas durasi sesi (detik)')->integer()->minValue(60)
                ->maxValue(31536000)->helperText('Kosongkan untuk tanpa batas durasi sesi dari grup ini.'),
        ];
    }

    private static function backendField(): Select
    {
        return Select::make('backend_id')->label('Server FreeRADIUS')->options(fn () => self::backends())
            ->searchable()->required()->live()->default(fn () => count($options = self::backends()) === 1 ? array_key_first($options) : null);
    }

    private static function change(int $backendId, string $category, string $operation, ?int $entryId,
        #[\SensitiveParameter] array $data, Action|Tables\Actions\Action $action): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $refresh = app(AaaFreeRadiusManager::class)->change(auth()->user(), $backendId, $category, $operation, $entryId, $data);
        } catch (AaaInventoryException $e) {
            Notification::make()->title('Perubahan tidak selesai')->body(e($e->getMessage()))->warning()->send();
            $action->halt();
            return;
        } catch (Throwable) {
            Notification::make()->title('Perubahan tidak terkonfirmasi')->body('Periksa backend sebelum mengulangi.')->danger()->send();
            $action->halt();
            return;
        }
        $notification = Notification::make()->title('Perubahan FreeRADIUS tersimpan');
        if ($refresh) {
            $notification->body('Inventaris diperbarui melalui antrean AAA.')->success()->send();
        } else {
            $notification->body('Jalankan Test & Refresh melalui Backend Connections.')->warning()->send();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            Action::make('createRadiusUser')->label('Tambah User')->icon('heroicon-o-plus')
                ->visible(fn () => self::backends() !== [])
                ->form([
                    self::backendField()->afterStateUpdated(fn (\Filament\Forms\Set $set) => $set('group', null)),
                    TextInput::make('name')->label('Username')->maxLength(64)->required(),
                    self::passwordField(), self::groupField(),
                    Toggle::make('enabled')->label('Aktif')->default(false),
                ])
                ->action(fn (array $data, Action $action) => self::change((int) $data['backend_id'], 'radius_user', 'create', null, $data, $action)),
            Action::make('createRadiusGroup')->label('Tambah Grup')->icon('heroicon-o-plus')
                ->visible(fn () => self::backends() !== [])
                ->form([self::backendField(), TextInput::make('name')->label('Nama grup')->maxLength(64)->required(), ...self::groupFields()])
                ->action(fn (array $data, Action $action) => self::change((int) $data['backend_id'], 'radius_group', 'create', null, $data, $action)),
        ];
    }

    private static function rowAllowed(AaaInventoryEntry $record, array $categories): bool
    {
        return in_array($record->category, $categories, true) && $record->backend
            && AaaFreeRadiusPolicy::ready($record->backend, auth()->user());
    }

    public function table(Table $table): Table
    {
        return parent::table($table)->actions([
            Tables\Actions\ActionGroup::make([
                Tables\Actions\Action::make('editRadius')->label('Edit')->icon('heroicon-o-pencil-square')
                    ->visible(fn (?AaaInventoryEntry $record) => $record !== null && self::rowAllowed($record, ['radius_user', 'radius_group']))
                    ->modalHeading(fn (AaaInventoryEntry $record) => 'Edit: '.$record->name)
                    ->modalDescription(fn (AaaInventoryEntry $record) => $record->category === 'radius_group'
                        ? 'Perubahan grup dapat memengaruhi seluruh anggota.' : 'Nonaktifkan akun untuk autentikasi berikutnya; sesi aktif tidak terputus otomatis.')
                    ->form(fn (AaaInventoryEntry $record) => $record->category === 'radius_user'
                        ? [self::groupField((int) $record->aaa_backend_id), Toggle::make('enabled')->label('Aktif')->required()]
                        : self::groupFields())
                    ->fillForm(function (AaaInventoryEntry $record, Tables\Actions\Action $action): array {
                        try {
                            return app(AaaFreeRadiusManager::class)->details(auth()->user(), (int) $record->aaa_backend_id, $record->category, (int) $record->id);
                        } catch (AaaInventoryException $e) {
                            Notification::make()->title('Tidak dapat dikelola')->body(e($e->getMessage()))->warning()->send();
                            $action->cancel();
                            return [];
                        } catch (Throwable) {
                            Notification::make()->title('Detail tidak dapat dibaca')->danger()->send();
                            $action->cancel();
                            return [];
                        }
                    })
                    ->action(fn (AaaInventoryEntry $record, array $data, Tables\Actions\Action $action) => self::change((int) $record->aaa_backend_id, $record->category, 'edit', (int) $record->id, $data, $action)),
                Tables\Actions\Action::make('resetRadiusPassword')->label('Reset Password')->icon('heroicon-o-key')->color('warning')
                    ->visible(fn (?AaaInventoryEntry $record) => $record !== null && self::rowAllowed($record, ['radius_user']))
                    ->form([self::passwordField()])
                    ->action(fn (AaaInventoryEntry $record, array $data, Tables\Actions\Action $action) => self::change((int) $record->aaa_backend_id, $record->category, 'reset_password', (int) $record->id, $data, $action)),
                Tables\Actions\Action::make('deleteRadius')->label('Hapus')->icon('heroicon-o-trash')->color('danger')
                    ->visible(fn (?AaaInventoryEntry $record) => $record !== null && self::rowAllowed($record, ['radius_user', 'radius_group']))
                    ->requiresConfirmation()->modalHeading(fn (AaaInventoryEntry $record) => 'Hapus: '.$record->name)
                    ->modalDescription('Hanya akun nonaktif atau grup tanpa anggota. Riwayat accounting tidak dihapus.')
                    ->action(fn (AaaInventoryEntry $record, Tables\Actions\Action $action) => self::change((int) $record->aaa_backend_id, $record->category, 'delete', (int) $record->id, [], $action)),
            ]),
        ])->poll('15s');
    }
}
