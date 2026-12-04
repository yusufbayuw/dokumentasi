<?php

namespace App\Filament\Pages;

use App\Services\FingerprintFleetService;
use Filament\Pages\Page;

abstract class FingerprintBasePage extends Page
{
    public static function canAccess(): bool
    {
        return FingerprintFleetService::isAdmin(auth()->user());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }
}
