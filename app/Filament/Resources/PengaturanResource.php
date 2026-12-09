<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PengaturanResource\Pages;
use App\Models\Pengaturan;
use App\Support\OperationalSettings;
use Filament\Resources\Resource;

class PengaturanResource extends Resource
{
    protected static ?string $model = Pengaturan::class;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static ?string $navigationGroup = 'Administrator';
    protected static ?string $navigationLabel = 'Pengaturan';
    protected static ?string $slug = 'pengaturan';

    public static function canViewAny(): bool
    {
        return OperationalSettings::canView(auth()->user());
    }

    // No generic key/value editing or arbitrary configuration injection.
    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePengaturans::route('/')];
    }
}
