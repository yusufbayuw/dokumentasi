<?php

namespace App\Filament\Pages;

use App\Exports\AaaInventoryExport;
use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
use App\Support\AaaEndpoint;
use App\Support\AaaInventoryException;
use App\Support\AaaWorkbook;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

abstract class AaaInventoryPage extends AaaBasePage implements HasTable
{
    use InteractsWithTable;

    protected static string $mode;
    protected static array $categories;

    private static function importBackends(): array
    {
        if (! static::canAccess() || (config('livewire.temporary_file_upload.disk') ?: config('filesystems.default')) !== 'local') {
            return [];
        }

        return AaaBackend::query()->select(['id','name','mode','endpoint_key','username','enabled','last_status','last_success_at'])
            ->where('mode', static::$mode)->where('enabled', true)
            ->with('localWriter:aaa_backend_id,username,enabled')->orderBy('name')->get()
            ->filter(fn (AaaBackend $backend) => AaaWorkbook::ready($backend, auth()->user()))
            ->pluck('name', 'id')->all();
    }

    protected function getHeaderActions(): array
    {
        $categories = AaaWorkbook::categories(static::$mode);
        return [ActionGroup::make([
            Action::make('exportXlsx')->label('Ekspor XLSX')->icon('heroicon-o-arrow-down-tray')
                ->tooltip('Seluruh data sesuai filter tabel; tanpa password.')
                ->action(function () {
                    abort_unless(static::canAccess(), 403);
                    return Excel::download(new AaaInventoryExport($this->getFilteredTableQuery()), 'aaa-'.static::$mode.'.xlsx');
                }),
            Action::make('templateXlsx')->label('Template XLSX')->icon('heroicon-o-document-arrow-down')
                ->form([Select::make('category')->label('Jenis data')->options($categories)->required()])
                ->action(function (array $data) {
                    abort_unless(static::canAccess(), 403);
                    return AaaWorkbook::template(static::$mode, (string) $data['category']);
                }),
            Action::make('importXlsx')->label('Impor XLSX')->icon('heroicon-o-arrow-up-tray')
                ->visible(fn () => self::importBackends() !== [])
                ->modalDescription('Pilih jenis data dan gunakan template XLSX. Maksimal '.\App\Support\AaaWorkbook::limitsLabel().' per file, hanya data atau penugasan baru. User baru nonaktif. Grup/profil rujukan harus sudah tersedia dan diizinkan. Simpan file berpassword secara aman.')
                ->form([
                    Select::make('backend_id')->label('Backend')->options(fn () => self::importBackends())
                        ->default(fn () => count($options = self::importBackends()) === 1 ? array_key_first($options) : null)
                        ->searchable()->required(),
                    Select::make('category')->label('Jenis data')->options($categories)->required(),
                    FileUpload::make('file')->label('File XLSX')->storeFiles(false)->disk('local')->visibility('private')
                        ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->maxSize(\App\Support\AaaWorkbook::maxKib())->required()->previewable(false),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $file = $data['file'] ?? null;
                    try {
                        if (! $file instanceof TemporaryUploadedFile) {
                            throw new AaaInventoryException('File XLSX tidak tersedia.');
                        }
                        // Reject public/remote temporary storage before reading credentials.
                        $disk = config('livewire.temporary_file_upload.disk') ?: config('filesystems.default');
                        if ($disk !== 'local' || strtolower($file->getClientOriginalExtension()) !== 'xlsx') {
                            throw new AaaInventoryException('Gunakan file .xlsx dengan penyimpanan sementara lokal yang privat.');
                        }
                        $rows = AaaWorkbook::read($file->getRealPath(), static::$mode, (string) $data['category']);
                        $result = AaaWorkbook::import(auth()->user(), static::$mode, (int) $data['backend_id'], (string) $data['category'], $rows);
                        $notification = Notification::make()->title($result['count'].' baris '.($result['queued'] ? 'diantrikan' : 'tersimpan'));
                        if ($result['queued']) {
                            $notification->body('Pantau Provisioning History. Impor berhenti jika ada baris gagal; refresh otomatis setelah selesai.')->success()->send();
                        } elseif ($result['refresh']) {
                            $notification->body('Inventaris diperbarui melalui antrean AAA.')->success()->send();
                        } else {
                            $notification->body('Jalankan Test & Refresh melalui Backend Connections.')->warning()->send();
                        }
                    } catch (AaaInventoryException $e) {
                        Notification::make()->title('Impor tidak selesai')->body(e($e->getMessage()))->warning()->send();
                    } catch (Throwable) {
                        Notification::make()->title('Impor tidak terkonfirmasi')->body('Periksa hasil sebelum mengunggah ulang.')->danger()->send();
                    } finally {
                        if ($file instanceof TemporaryUploadedFile) {
                            try {
                                $file->delete();
                            } catch (Throwable) {
                                // Livewire also expires abandoned temporary uploads.
                            }
                        }
                    }
                }),
        ])->label('Excel (XLSX)')->icon('heroicon-o-document-text')->button()];
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);
        [$optionalCategories, $optionalEndpoints] = match (static::$mode) {
            'mikrotik_local' => [AaaInventoryEntry::LOCAL_SESSION_CATEGORIES, AaaEndpoint::options('mikrotik_local', sessions: true)],
            'user_manager' => [[AaaInventoryEntry::UM_SESSION], AaaEndpoint::options('user_manager', sessions: true)],
            'freeradius' => [[AaaInventoryEntry::RADIUS_ACCOUNTING_OPEN], AaaEndpoint::options('freeradius', accounting: true)],
            default => [[], []],
        };
        $categories = $optionalEndpoints === [] ? static::$categories : [...static::$categories, ...$optionalCategories];
        return $table->query(AaaInventoryEntry::query()
                ->whereHas('backend', fn ($q)=>$q->where('mode',static::$mode))
                ->whereIn('category', $categories)
                ->when($optionalEndpoints, fn ($q) => $q->where(fn ($q) => $q->whereNotIn('category', $optionalCategories)
                    ->orWhereHas('backend', fn ($q) => $q->whereIn('endpoint_key', array_keys($optionalEndpoints)))))
                ->with(['backend:id,name,mode,enabled,last_status,last_success_at,endpoint_key,username','backend.localWriter:aaa_backend_id,username,enabled']))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Nama user / profil')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('category')->label('Jenis')->badge()->formatStateUsing(fn ($state)=>AaaInventoryEntry::CATEGORIES[$state] ?? $state),
                Tables\Columns\TextColumn::make('backend.name')->label('Backend')->searchable(),
                Tables\Columns\TextColumn::make('profile')->label('Profile / Group')->searchable()->placeholder('—'),
                Tables\Columns\TextColumn::make('rate_limit')->label('Rate Limit (upload/download)')->placeholder('—')->visible(static::$mode === 'mikrotik_local')->toggleable(),
                Tables\Columns\TextColumn::make('um_summary')->label('Detail User Manager')->wrap()
                    ->state(fn (AaaInventoryEntry $record)=>collect($record->um_details??[])
                        ->map(fn($value,$key)=>$key.': '.$value)->implode(' · '))
                    ->placeholder('—')->visible(static::$mode==='user_manager')->toggleable(),
                Tables\Columns\TextColumn::make('account_state')->label('Status tercatat')->badge()
                    ->state(fn (AaaInventoryEntry $record) => match (true) {
                        $record->category === AaaInventoryEntry::RADIUS_ACCOUNTING_OPEN => null,
                        $record->category === AaaInventoryEntry::UM_SESSION => 'Aktif menurut accounting saat snapshot',
                        in_array($record->category, AaaInventoryEntry::LOCAL_SESSION_CATEGORIES, true) => 'Terhubung saat snapshot',
                        $record->disabled === null => 'Tidak diketahui',
                        default => $record->disabled ? 'Disabled' : 'Enabled',
                    })
                    ->color(fn ($state)=>match($state){'Enabled'=>'success','Disabled'=>'danger',default=>'gray'}),
                Tables\Columns\TextColumn::make('accounting_updated_at')->label('Pembaruan accounting terakhir')
                    ->placeholder('—')->visible(static::$mode === 'freeradius' && $optionalEndpoints !== []),
                Tables\Columns\TextColumn::make('updated_at')->label('Waktu snapshot')->dateTime('d/m/Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('freshness')->label('Kualitas snapshot')->badge()
                    ->state(fn (AaaInventoryEntry $record)=>$record->backend?->enabled
                        && $record->backend?->last_status === 'success'
                        && $record->backend?->last_success_at?->gte(now()->subMinutes((int) config('aaa.snapshot_max_age_minutes'))) ? 'Terbaru' : 'Perlu refresh')
                    ->color(fn ($state)=>$state === 'Terbaru' ? 'success' : 'warning'),
            ])->filters([
                Tables\Filters\SelectFilter::make('category')->label('Jenis')->options(array_intersect_key(AaaInventoryEntry::CATEGORIES, array_flip($categories))),
                Tables\Filters\SelectFilter::make('aaa_backend_id')->label('Backend')
                    ->options(fn ()=>AaaBackend::query()->where('mode',static::$mode)->orderBy('name')->pluck('name','id'))->searchable()->preload(),
            ])->defaultSort('name')->paginated([10,25,50,100])
            ->emptyStateHeading('Belum ada inventaris')->emptyStateDescription('Jalankan Test & Refresh melalui Backend Connections.');
    }
}
