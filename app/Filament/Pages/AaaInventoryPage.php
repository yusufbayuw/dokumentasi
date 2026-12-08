<?php

namespace App\Filament\Pages;

use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
use App\Support\AaaEndpoint;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

abstract class AaaInventoryPage extends AaaBasePage implements HasTable
{
    use InteractsWithTable;

    protected static string $mode;
    protected static array $categories;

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
                        && $record->backend?->last_success_at?->gte(now()->subHour()) ? 'Terbaru' : 'Perlu refresh')
                    ->color(fn ($state)=>$state === 'Terbaru' ? 'success' : 'warning'),
            ])->filters([
                Tables\Filters\SelectFilter::make('category')->label('Jenis')->options(array_intersect_key(AaaInventoryEntry::CATEGORIES, array_flip($categories))),
                Tables\Filters\SelectFilter::make('aaa_backend_id')->label('Backend')
                    ->options(fn ()=>AaaBackend::query()->where('mode',static::$mode)->orderBy('name')->pluck('name','id'))->searchable()->preload(),
            ])->defaultSort('name')->paginated([10,25,50,100])
            ->emptyStateHeading('Belum ada inventaris')->emptyStateDescription('Jalankan Test & Refresh melalui Backend Connections.');
    }
}
