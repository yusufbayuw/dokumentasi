<?php

namespace App\Filament\Resources\UserResource\Pages;

use Filament\Actions;
use App\Filament\Resources\UserResource;
use App\Imports\MyUserImport;
use Filament\Resources\Pages\ListRecords;
use EightyNine\ExcelImport\ExcelImportAction;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        $userAuth = auth()->user();
        return [
            ExcelImportAction::make('update')
                ->authorize(fn (): bool => static::getResource()::canCreate() && (auth()->user()?->can('update_user') ?? false))
                ->label('Update')
                ->icon('heroicon-o-arrow-path')
                ->color("success")
                ->use(MyUserImport::class)
                ->hidden(!$userAuth->hasRole(['super_admin', 'guru_bk'])),
            ExcelImportAction::make('import')
                ->authorize(fn (): bool => static::getResource()::canCreate())
                ->color("info")
                ->icon('heroicon-o-arrow-up-tray')
                ->hidden(!$userAuth->hasRole(['super_admin', 'guru_bk'])),
            Actions\CreateAction::make(),
        ];
    }
}
