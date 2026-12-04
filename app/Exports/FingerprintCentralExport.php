<?php

namespace App\Exports;

use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

final class FingerprintCentralExport extends DefaultValueBinder implements FromQuery, WithHeadings, WithMapping, WithCustomValueBinder
{
    public function __construct(private readonly Builder $builder, private readonly bool $attendance, private readonly bool $csv = false)
    {
    }

    public function query(): Builder
    {
        return (clone $this->builder)->with('device.ownerUnit');
    }

    public function headings(): array
    {
        return $this->attendance
            ? ['Perangkat', 'Unit', 'ID Pengguna', 'UID', 'Waktu Mesin', 'State', 'Type']
            : ['Perangkat', 'Unit', 'ID Pengguna', 'UID', 'Nama', 'Role', 'Terakhir Terbaca'];
    }

    public function map($row): array
    {
        return [
            (string) ($row->device?->nama ?? ''), (string) ($row->device?->ownerUnit?->nama ?? ''),
            (string) $row->user_id, (int) $row->uid,
            ...($this->attendance
                ? [(string) $row->event_at, (int) $row->state, (int) $row->type]
                : [(string) $row->name, (int) $row->role, (string) $row->last_seen_at]),
        ];
    }

    public static function csvText(string $value): string
    {
        return preg_match('/^[\s\p{C}]*[=+\-@]/u', $value) ? "'".$value : $value;
    }

    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($this->csv ? self::csvText($value) : $value, DataType::TYPE_STRING);
            return true;
        }
        return parent::bindValue($cell, $value);
    }
}
