<?php

namespace App\Filament\Pages;

use App\Exports\FingerprintCentralExport;
use App\Models\Unit;
use App\Services\FingerprintFleetService;
use Filament\Actions\Action;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Facades\Excel;

abstract class FingerprintDataPage extends FingerprintBasePage implements HasTable
{
    use InteractsWithTable;

    protected static string $view = 'filament.pages.fingerprint-table';

    abstract protected function isAttendance(): bool;

    protected function deviceFilters(): array
    {
        return [
            Tables\Filters\SelectFilter::make('device_id')->label('Perangkat')
                ->options(fn () => FingerprintFleetService::devices()->orderBy('nama')->pluck('nama','id'))
                ->searchable()->preload(),
            Tables\Filters\SelectFilter::make('unit')->label('Unit')->options(fn () => Unit::orderBy('nama')->pluck('nama','id'))
                ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $id) => $q->whereHas('device', fn ($d) => $d->where('owner_unit_id', $id))))
                ->searchable()->preload(),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('xlsx')->label('Ekspor XLSX')->icon('heroicon-o-arrow-down-tray')
                ->tooltip('Ekspor seluruh data yang sesuai filter tabel, bukan hanya halaman ini.')
                ->action(fn () => $this->exportData(false)),
            Action::make('csv')->label('Ekspor CSV')->icon('heroicon-o-document-arrow-down')
                ->tooltip('Ekspor data sesuai filter; teks berisiko formula dinetralkan.')
                ->action(fn () => $this->exportData(true)),
        ];
    }

    protected function exportData(bool $csv)
    {
        abort_unless(static::canAccess(), 403);
        $export = new FingerprintCentralExport($this->getFilteredTableQuery(), $this->isAttendance(), $csv);
        return Excel::download($export, 'fingerprint-'.($this->isAttendance() ? 'absensi' : 'pengguna').($csv ? '.csv' : '.xlsx'),
            $csv ? \Maatwebsite\Excel\Excel::CSV : \Maatwebsite\Excel\Excel::XLSX);
    }
}
