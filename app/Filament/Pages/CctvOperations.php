<?php

namespace App\Filament\Pages;

use App\Models\CctvOperation;
use App\Services\CctvFleetService;
use App\Support\CctvDevice;
use App\Support\MenuXlsx;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class CctvOperations extends Page implements HasTable
{
    use InteractsWithTable;

    protected static bool $shouldRegisterNavigation = false;
    protected static ?string $title = 'Riwayat Operasi CCTV';
    protected static ?string $slug = 'cctv/operations';
    protected static string $view = 'filament.pages.cctv-table';

    public static function canAccess(): bool
    {
        return CctvDevice::canAccess(auth()->user());
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(),403);
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('back')->label('Kembali ke CCTV Center')->icon('heroicon-o-arrow-left')->url(CctvCenter::getUrl())];
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(),403);
        return $table->query(CctvOperation::query()->with('actor'))
            ->headerActions(MenuXlsx::actions('cctv-operations',['id','batch_id','device_name','operation','source','actor.name','status','message','created_at','finished_at'],fn () => static::canAccess()))
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Waktu')->dateTime('d/m/Y H:i:s')->sortable(),
                Tables\Columns\TextColumn::make('batch_id')->label('Batch')->limit(8)->copyable()->searchable(),
                Tables\Columns\TextColumn::make('device_name')->label('Kamera')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('operation')->label('Operasi')->formatStateUsing(fn ($state)=>CctvFleetService::OPERATIONS[$state] ?? $state),
                Tables\Columns\TextColumn::make('source')->label('Sumber')->formatStateUsing(fn ($state)=>$state==='scheduled'?'Otomatis':'Manual'),
                Tables\Columns\TextColumn::make('actor.name')->label('Operator')->placeholder('Sistem'),
                Tables\Columns\TextColumn::make('status')->label('Status')->badge()->formatStateUsing(fn ($state)=>CctvFleetService::STATUSES[$state] ?? $state)
                    ->color(fn ($state)=>match($state){'success'=>'success','failed'=>'danger','sent'=>'info','uncertain'=>'warning',default=>'gray'}),
                Tables\Columns\TextColumn::make('message')->label('Keterangan')->wrap()->placeholder('—'),
                Tables\Columns\TextColumn::make('finished_at')->label('Selesai')->dateTime('d/m H:i:s')->placeholder('—'),
            ])->filters([
                Tables\Filters\SelectFilter::make('operation')->label('Operasi')->options(CctvFleetService::OPERATIONS),
                Tables\Filters\SelectFilter::make('status')->options(CctvFleetService::STATUSES),
                Tables\Filters\SelectFilter::make('source')->label('Sumber')->options(['manual'=>'Manual','scheduled'=>'Otomatis']),
            ])->defaultSort('id','desc')->poll('10s')->paginated([10,25,50]);
    }
}
