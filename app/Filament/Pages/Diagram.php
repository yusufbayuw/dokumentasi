<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;

class Diagram extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-share';
    protected static ?string $navigationLabel = 'Diagram Jaringan';
    protected static ?int $navigationSort = 5;
    protected static ?string $navigationGroup = 'Infrastruktur';
    protected static string $view = 'filament.pages.diagram';

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('exportDiagramXlsx')->label('Ekspor XLSX')->icon('heroicon-o-arrow-down-tray')
                ->action(function () {
                    abort_unless(static::canAccess(), 403);
                    $export = new class implements \Maatwebsite\Excel\Concerns\WithMultipleSheets {
                        public function sheets(): array
                        {
                            return [
                                new \App\Exports\MenuXlsxExport(\App\Models\Device::query(),
                                    ['id','nama','asset_code','hostname','type.nama','ip.nama','managementInterface.ipAddress.nama','ruangan.nama','ownerUnit.nama','monitoring_status'], 'Perangkat'),
                                new \App\Exports\MenuXlsxExport(\App\Models\DeviceConnection::query(),
                                    ['id','source_device_id','sourceDevice.nama','target_device_id','targetDevice.nama','connection_type','source_port','target_port','speed','vlan','status','source'], 'Koneksi'),
                            ];
                        }
                    };
                    return \Maatwebsite\Excel\Facades\Excel::download($export, 'diagram-jaringan.xlsx');
                }),
        ];
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        return $user->can('view_any_topology') || $user->can('view_any_device');
    }
}
