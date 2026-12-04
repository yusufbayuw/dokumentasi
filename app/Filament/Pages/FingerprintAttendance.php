<?php

namespace App\Filament\Pages;

use App\Models\FingerprintAttendanceLog;
use Filament\Forms\Components\DatePicker;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class FingerprintAttendance extends FingerprintDataPage
{
    protected static ?string $title = 'Absensi Fingerprint';
    protected static ?string $slug = 'fingerprint/attendance';

    protected function isAttendance(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table->query(FingerprintAttendanceLog::query()->with(['device.ownerUnit']))
            ->columns([
                Tables\Columns\TextColumn::make('device.nama')->label('Perangkat')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('device.ownerUnit.nama')->label('Unit')->placeholder('—'),
                Tables\Columns\TextColumn::make('user_id')->label('ID pengguna')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('event_at')->label('Waktu mesin')->dateTime('d/m/Y H:i:s')->sortable(),
                Tables\Columns\TextColumn::make('uid')->label('UID')->sortable(),
                Tables\Columns\TextColumn::make('state')->label('State')->badge(),
                Tables\Columns\TextColumn::make('type')->label('Type')->badge(),
            ])->filters([
                ...$this->deviceFilters(),
                Tables\Filters\Filter::make('period')->label('Tanggal absensi')->form([
                    DatePicker::make('from')->label('Dari'),
                    DatePicker::make('until')->label('Sampai'),
                ])->query(fn (Builder $query, array $data) => $query
                    ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('event_at', '>=', $date))
                    ->when($data['until'] ?? null, fn ($q, $date) => $q->whereDate('event_at', '<=', $date))),
            ])->defaultSort('event_at','desc')->paginated([10,25,50,100]);
    }
}
