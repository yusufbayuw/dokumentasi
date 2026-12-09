<?php

namespace App\Filament\Pages;

use App\Models\AaaInventoryRun;
use App\Models\AaaBackend;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class AaaRefreshHistory extends AaaBasePage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Refresh History';
    protected static ?string $slug = 'aaa/history';
    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';
    protected static ?int $navigationSort = 5;

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);
        return $table->query(AaaInventoryRun::query()->with(['backend:id,name','actor:id,name']))
            ->headerActions(\App\Support\MenuXlsx::actions(
                'aaarefreshhistory', ['id', 'backend.name', 'source', 'actor.name', 'status', 'records', 'message', 'created_at', 'updated_at'],
                fn (): bool => static::canAccess(),
            ))
            ->columns([
                Tables\Columns\TextColumn::make('id')->label('Run')->sortable(),
                Tables\Columns\TextColumn::make('backend.name')->label('Backend')->searchable(),
                Tables\Columns\TextColumn::make('source')->label('Pemicu')->badge()
                    ->formatStateUsing(fn ($state) => $state === 'scheduled' ? 'Terjadwal' : 'Manual'),
                Tables\Columns\TextColumn::make('actor.name')->label('Operator / pemberi izin')->placeholder('—'),
                Tables\Columns\TextColumn::make('status')->badge()->color(fn ($state)=>match($state){'success'=>'success','failed'=>'danger','running','queued'=>'info',default=>'gray'}),
                Tables\Columns\TextColumn::make('records')->label('Record')->sortable(),
                Tables\Columns\TextColumn::make('message')->label('Keterangan')->wrap()->placeholder('—'),
                Tables\Columns\TextColumn::make('created_at')->label('Diminta')->dateTime('d/m/Y H:i:s')->sortable(),
                Tables\Columns\TextColumn::make('updated_at')->label('Diperbarui')->dateTime('d/m/Y H:i:s')->sortable(),
            ])->filters([
                Tables\Filters\SelectFilter::make('status')->options(['queued'=>'Queued','running'=>'Running','success'=>'Success','failed'=>'Failed','cancelled'=>'Cancelled']),
                Tables\Filters\SelectFilter::make('aaa_backend_id')->label('Backend')->options(fn()=>AaaBackend::query()->orderBy('name')->pluck('name','id')),
            ])->defaultSort('id','desc')->poll('10s')->paginated([10,25,50]);
    }
}
