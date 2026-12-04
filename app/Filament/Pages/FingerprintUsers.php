<?php

namespace App\Filament\Pages;

use App\Models\FingerprintDeviceUser;
use Filament\Tables;
use Filament\Tables\Table;

class FingerprintUsers extends FingerprintDataPage
{
    protected static ?string $title = 'Pengguna Fingerprint';
    protected static ?string $slug = 'fingerprint/users';

    protected function isAttendance(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table->query(FingerprintDeviceUser::query()->with(['device.ownerUnit']))
            ->columns([
                Tables\Columns\TextColumn::make('device.nama')->label('Perangkat')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('device.ownerUnit.nama')->label('Unit')->placeholder('—'),
                Tables\Columns\TextColumn::make('user_id')->label('ID pengguna')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('uid')->label('UID')->sortable(),
                Tables\Columns\TextColumn::make('role')->label('Role')->badge(),
                Tables\Columns\TextColumn::make('last_seen_at')->label('Terakhir dibaca')->dateTime('d/m/Y H:i')->sortable(),
            ])->filters($this->deviceFilters())->defaultSort('id', 'desc')->paginated([10,25,50,100]);
    }
}
