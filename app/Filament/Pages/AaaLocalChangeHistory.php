<?php

namespace App\Filament\Pages;

use App\Models\AaaLocalChange;
use App\Models\AaaInventoryEntry;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class AaaLocalChangeHistory extends AaaBasePage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Provisioning History';
    protected static ?string $slug = 'aaa/local-changes';
    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';
    protected static ?int $navigationSort = 6;
    protected static string $view = 'filament.pages.aaa-provisioning-history';

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(),403);
        return $table->query(AaaLocalChange::query()->select([
            'id','aaa_backend_id','requested_by','category','operation','target_name','status','message','created_at','updated_at',
        ])->with(['backend:id,name,mode','actor:id,name']))->headerActions(\App\Support\MenuXlsx::actions(
                'aaalocalchangehistory', ['id', 'backend.name', 'backend.mode', 'target_name', 'category', 'operation', 'actor.name', 'status', 'message', 'created_at', 'updated_at'],
                fn (): bool => static::canAccess(),
            ))
            ->columns([
            Tables\Columns\TextColumn::make('id')->label('Change')->sortable(),
            Tables\Columns\TextColumn::make('backend.name')->label('Backend')->searchable(),
            Tables\Columns\TextColumn::make('backend.mode')->label('Mode')->badge()->formatStateUsing(fn($state)=>\App\Models\AaaBackend::MODES[$state]??$state),
            Tables\Columns\TextColumn::make('target_name')->label('Target')->searchable(),
            Tables\Columns\TextColumn::make('category')->label('Jenis')->badge()->formatStateUsing(fn($state)=>AaaInventoryEntry::CATEGORIES[$state]??$state),
            Tables\Columns\TextColumn::make('operation')->label('Operasi')->badge(),
            Tables\Columns\TextColumn::make('actor.name')->label('Operator')->placeholder('—'),
            Tables\Columns\TextColumn::make('status')->label('Status')->badge()->color(fn($state)=>match($state){
                'verified'=>'success','acknowledged','queued','preflight'=>'info','sending','uncertain'=>'warning','failed'=>'danger',default=>'gray',
            })->formatStateUsing(fn($state)=>match($state){
                'verified'=>'Terverifikasi','acknowledged'=>'ACK + metadata','uncertain'=>'Tidak pasti','preflight'=>'Pemeriksaan','sending'=>'Pengiriman',default=>$state,
            }),
            Tables\Columns\TextColumn::make('message')->label('Keterangan')->wrap()->placeholder('—'),
            Tables\Columns\TextColumn::make('created_at')->label('Waktu')->dateTime('d/m/Y H:i:s')->sortable(),
        ])->filters([
            Tables\Filters\SelectFilter::make('status')->options([
                'queued'=>'Queued','preflight'=>'Preflight','sending'=>'Sending','verified'=>'Verified',
                'acknowledged'=>'Acknowledged','uncertain'=>'Uncertain','failed'=>'Failed','cancelled'=>'Cancelled',
            ]),
        ])->defaultSort('id','desc')->poll('10s')->paginated([10,25,50]);
    }
}
