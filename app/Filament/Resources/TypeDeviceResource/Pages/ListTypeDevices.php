<?php

namespace App\Filament\Resources\TypeDeviceResource\Pages;

use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use EightyNine\ExcelImport\ExcelImportAction;
use App\Filament\Resources\TypeDeviceResource;

class ListTypeDevices extends ListRecords
{
    protected static string $resource = TypeDeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ExcelImportAction::make('import')
                ->authorize(fn (): bool => static::getResource()::canCreate())
                ->color("info")
                ->icon('heroicon-o-arrow-up-tray'),
            Actions\CreateAction::make(),
        ];
    }
}
