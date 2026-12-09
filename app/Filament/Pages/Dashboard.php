<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\InfrastructureOverview;
use App\Filament\Widgets\OperationalReadiness;
use App\Services\OperationalPeriodSummary;
use Filament\Actions\Action;
use Filament\Widgets\AccountWidget;

class Dashboard extends \Filament\Pages\Dashboard
{
    public function getTitle(): string
    {
        return (string) config('app.name');
    }

    protected static ?string $navigationLabel = 'Dashboard';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportOperationalXlsx')->label('Ekspor XLSX')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => OperationalPeriodSummary::canView())
                ->action(function () {
                    abort_unless(OperationalPeriodSummary::canView(), 403);
                    $report = app(OperationalPeriodSummary::class)->report();
                    $rows = [];
                    foreach ($report['rows'] as $metric) {
                        foreach ($report['periods'] as $i => $period) {
                            $rows[] = [$metric['label'], $period['label'], $period['from'], $period['until'],
                                $metric['cells'][$i]['value'], $metric['cells'][$i]['detail'], $metric['note']];
                        }
                    }
                    return \App\Support\MenuXlsx::downloadRows('ringkasan-operasional',
                        ['Indikator','Periode','Mulai','Sampai','Nilai','Detail','Catatan'], $rows);
                }),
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
