<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\InfrastructureOverview;
use App\Filament\Widgets\OperationalReadiness;
use Filament\Widgets\AccountWidget;

class Dashboard extends \Filament\Pages\Dashboard
{
    protected static ?string $title = 'Dokumentasi ICT YTB';

    protected static ?string $navigationLabel = 'Dashboard';

    public function getWidgets(): array
    {
        return [InfrastructureOverview::class, OperationalReadiness::class, AccountWidget::class];
    }
}
