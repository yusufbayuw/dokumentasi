<?php

namespace App\Exports;

use App\Models\AaaInventoryEntry;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

final class AaaInventoryExport extends DefaultValueBinder implements FromQuery, WithHeadings, WithMapping, WithCustomValueBinder
{
    public function __construct(private readonly Builder $builder)
    {
    }

    public function query(): Builder
    {
        return clone $this->builder;
    }

    public function headings(): array
    {
        return ['Backend', 'Jenis', 'Kode jenis', 'Nama', 'Profil / Grup', 'Status tercatat', 'Rate limit', 'Detail User Manager', 'Pembaruan accounting', 'Waktu snapshot', 'Kualitas snapshot'];
    }

    public function map($row): array
    {
        $status = match (true) {
            $row->category === AaaInventoryEntry::RADIUS_ACCOUNTING_OPEN => 'Terbuka menurut accounting',
            $row->category === AaaInventoryEntry::UM_SESSION => 'Aktif menurut accounting saat snapshot',
            in_array($row->category, AaaInventoryEntry::LOCAL_SESSION_CATEGORIES, true) => 'Terhubung saat snapshot',
            $row->disabled === null => 'Tidak diketahui',
            $row->disabled => 'Disabled',
            default => 'Enabled',
        };

        return [
            (string) $row->backend?->name, AaaInventoryEntry::CATEGORIES[$row->category] ?? $row->category, $row->category,
            (string) $row->name, (string) $row->profile, $status, (string) $row->rate_limit,
            collect(array_intersect_key($row->um_details ?? [], array_flip(['shared-users','outer-auths','inner-auths','validity','starts-when','transfer-limit','uptime-limit','state','end-time','from-time','till-time','weekdays'])))
                ->map(fn ($value, $key) => $key.': '.$value)->implode(' · '),
            (string) $row->accounting_updated_at, (string) $row->updated_at,
            $row->backend?->enabled && $row->backend?->last_status === 'success'
                && $row->backend?->last_success_at?->gte(now()->subMinutes((int) config('aaa.snapshot_max_age_minutes'))) ? 'Terbaru' : 'Perlu refresh',
        ];
    }

    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
