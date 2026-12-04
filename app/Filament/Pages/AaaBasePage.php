<?php

namespace App\Filament\Pages;

use App\Support\AaaAccess;
use Filament\Pages\Page;

abstract class AaaBasePage extends Page
{
    protected static ?string $navigationGroup = 'AAA & RADIUS';
    protected static string $view = 'filament.pages.aaa-table';

    public static function canAccess(): bool
    {
        return AaaAccess::allowed(auth()->user());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }
}
