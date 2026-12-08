<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\InfrastructureOverview;
use App\Filament\Widgets\OperationalReadiness;
use App\Services\OperationalPeriodSummary;
use Filament\Actions\Action;
use Filament\Widgets\AccountWidget;

class Dashboard extends \Filament\Pages\Dashboard
{
    protected static ?string $title = 'Dokumentasi ICT YTB';

    protected static ?string $navigationLabel = 'Dashboard';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('operationalReport')
                ->label('Ringkasan laporan')
                ->icon('heroicon-o-document-chart-bar')
                ->visible(fn (): bool => OperationalPeriodSummary::canView())
                ->modalHeading('Ringkasan operasional')
                ->modalWidth('7xl')
                ->modalContent(fn () => view('filament.pages.modals.operational-report',
                    app(OperationalPeriodSummary::class)->report()))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Tutup'),
        ];
    }

    public function getWidgets(): array
    {
        return [InfrastructureOverview::class, OperationalReadiness::class, AccountWidget::class];
    }
}
