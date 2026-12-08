<?php

namespace App\Filament\Resources\DeviceResource\Pages;

use Filament\Actions;
use App\Models\TypeDevice;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\DeviceResource;
use EightyNine\ExcelImport\ExcelImportAction;

class ListDevices extends ListRecords
{
    protected static string $resource = DeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ExcelImportAction::make('import')
                ->authorize(fn (): bool => static::getResource()::canCreate())
                ->color("info")
                ->icon('heroicon-o-arrow-up-tray'),
            Actions\CreateAction::make(),
            \App\Filament\Actions\FingerprintFleetActions::group(),
        ];
    }

    public function exportFingerprintUsers(int $deviceId): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $device = \App\Models\Device::with('type')->findOrFail($deviceId);

        return \App\Support\FingerprintManagement::exportUsers($device, auth()->user());
    }

    public function exportFingerprintAttendance(int $deviceId): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $device = \App\Models\Device::with('type')->findOrFail($deviceId);

        return \App\Support\FingerprintManagement::exportAttendance($device, auth()->user());
    }

    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make('All')->badge($this->getModel()::count())];

        $types = TypeDevice::withCount('device')
            ->get();

        foreach ($types as $type) {
            $name = $type->kode;
            $slug = str($name)->slug()->toString();

            $tabs[$slug] = Tab::make($name)
                ->badge($type->device_count)
                ->modifyQueryUsing(function ($query) use ($type) {
                    return $query->where('type_device_id', $type->id);
                });
        }

        return $tabs;
    }
}
