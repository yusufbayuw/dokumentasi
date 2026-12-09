<?php

namespace App\Exports;

use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

final class MenuXlsxExport extends DefaultValueBinder implements FromQuery, WithHeadings, WithMapping, WithCustomValueBinder, WithTitle
{
    public function __construct(private readonly Builder $builder, private readonly array $fields, private readonly string $sheetName = 'Data')
    {
    }

    public function query(): Builder
    {
        $query = clone $this->builder;
        foreach ($this->fields as $field) {
            if (str_contains($field, '.')) {
                $relation = substr($field, 0, strrpos($field, '.'));
                if (! array_key_exists($relation, $query->getEagerLoads())) {
                    $query->with($relation);
                }
            }
        }

        return $query;
    }

    public function title(): string
    {
        return $this->sheetName;
    }

    public function headings(): array
    {
        return $this->fields;
    }

    public function map($record): array
    {
        return array_map(function (string $field) use ($record) {
            $value = data_get($record, $field);
            if ($value instanceof \DateTimeInterface) {
                return $value->format('Y-m-d H:i:s');
            }
            if (is_bool($value)) {
                return $value ? 1 : 0;
            }

            return is_scalar($value) ? $value : '';
        }, $this->fields);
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
