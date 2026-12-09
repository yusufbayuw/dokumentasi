<?php

namespace App\Support;

use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
use App\Models\User;
use App\Services\AaaFreeRadiusManager;
use App\Services\AaaLocalChangeService;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use ZipArchive;

final class AaaWorkbook
{
    public static function maxRows(): int
    {
        return (int) config('cmdb.xlsx.max_rows');
    }

    public static function maxKib(): int
    {
        return (int) config('cmdb.xlsx.max_kib');
    }

    public static function limitsLabel(): string
    {
        return self::maxRows().' baris, '.self::maxKib().' KiB';
    }

    private const FIELDS = [
        'mikrotik_local' => [
            'hotspot_user' => ['name', 'profile', 'new_password'],
            'ppp_secret' => ['name', 'profile', 'service', 'new_password'],
            'system_user' => ['name', 'profile', 'new_password'],
            'hotspot_profile' => ['name', 'upload_kbps', 'download_kbps'],
            'ppp_profile' => ['name', 'upload_kbps', 'download_kbps'],
        ],
        'user_manager' => [
            'um_user' => ['name', 'group', 'shared_users', 'new_password'],
            'um_group' => ['name', 'preset'],
            'um_profile' => ['name', 'validity_days', 'starts_when'],
            'um_limitation' => ['name', 'transfer_mb', 'uptime_minutes'],
            'um_assignment' => ['name', 'profile'],
            'um_profile_limitation' => ['name', 'limitation'],
        ],
        'freeradius' => [
            'radius_user' => ['name', 'group', 'new_password'],
            'radius_group' => ['name', 'upload', 'download', 'session_timeout'],
            'radius_membership' => ['name', 'group'],
        ],
    ];

    public static function categories(string $mode): array
    {
        return array_intersect_key(AaaInventoryEntry::CATEGORIES, self::FIELDS[$mode] ?? []);
    }

    public static function fields(string $mode, string $category): array
    {
        return self::FIELDS[$mode][$category] ?? throw new AaaInventoryException('Jenis data tidak dapat diimpor.');
    }

    public static function template(string $mode, string $category): StreamedResponse
    {
        return self::templateFields(self::fields($mode, $category), $category);
    }

    public static function templateFields(array $fields, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($fields): void {
            $book = new Spreadsheet();
            try {
                $sheet = $book->getActiveSheet();
                $sheet->setTitle('Impor');
                foreach ($fields as $index => $field) {
                    $column = Coordinate::stringFromColumnIndex($index + 1);
                    $sheet->setCellValueExplicit($column.'1', $field, DataType::TYPE_STRING);
                    $sheet->getColumnDimension($column)->setWidth(25);
                    $sheet->getStyle($column.'2:'.$column.(self::maxRows() + 1))->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
                }
                $sheet->getStyle('A1:'.Coordinate::stringFromColumnIndex(count($fields)).'1')->getFont()->setBold(true);
                $sheet->freezePane('A2');
                (new Writer($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, 'template-'.$filename.'.xlsx', ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public static function read(string $path, string $mode, string $category): array
    {
        return self::readFields($path, self::fields($mode, $category), $category);
    }

    /** Same bounded reader for administrative and AAA templates. */
    public static function readFields(string $path, array $fields, ?string $category = null, ?int $maxRows = null): array
    {
        $maxRows ??= self::maxRows();
        $book = null;
        try {
            // Bound the compressed and expanded document before the XML reader.
            $size = filesize($path);
            $zip = new ZipArchive();
            if ($size === false || $size > self::maxKib() * 1024 || $zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new AaaInventoryException('Gunakan file XLSX maksimal '.self::maxKib().' KiB.');
            }
            try {
                if ($zip->numFiles > 100 || $zip->locateName('xl/workbook.xml') === false) {
                    throw new AaaInventoryException('Workbook XLSX tidak valid.');
                }
                $expanded = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $part = $zip->statIndex($i);
                    if ($part === false || ($expanded += $part['size']) > 8 * 1024 * 1024
                        || preg_match('~(?:externalLinks/|vbaProject|embeddings/|drawings/|media/)~i', $part['name'])) {
                        throw new AaaInventoryException('Workbook terlalu besar atau mengandung objek yang tidak didukung.');
                    }
                    if (str_ends_with($part['name'], '.rels')) {
                        $relationships = $zip->getFromIndex($i);
                        if ($relationships === false || stripos($relationships, 'TargetMode') !== false) {
                            throw new AaaInventoryException('Workbook tidak boleh mengandung relasi eksternal.');
                        }
                    }
                }
            } finally {
                $zip->close();
            }
            $reader = new Xlsx();
            $reader->setReadDataOnly(true)->setReadEmptyCells(false);
            $info = $reader->listWorksheetInfo($path);
            if (count($info) !== 1 || $info[0]['totalRows'] > $maxRows + 1 || $info[0]['totalColumns'] > count($fields)) {
                throw new AaaInventoryException('Gunakan satu sheet dari template, maksimal '.$maxRows.' baris data.');
            }
            $book = $reader->load($path);
            $sheet = $book->getSheet(0);
            foreach ($fields as $index => $field) {
                $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($index + 1).'1');
                if ($cell->getDataType() === DataType::TYPE_FORMULA || $cell->getValue() !== $field) {
                    throw new AaaInventoryException('Header tidak sesuai template jenis data yang dipilih.');
                }
            }
            $rows = [];
            $names = [];
            for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
                $data = [];
                foreach ($fields as $index => $field) {
                    $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($index + 1).$row);
                    $value = $cell->getValue();
                    if ($cell->getDataType() === DataType::TYPE_FORMULA || (is_object($value) || is_array($value) || is_bool($value))) {
                        throw new AaaInventoryException('Baris '.$row.': gunakan nilai biasa, bukan formula atau objek.');
                    }
                    if ($value === null || $value === '') {
                        $data[$field] = null;
                    } elseif ($category === null) {
                        if ((! is_string($value) && ! is_int($value) && ! is_float($value)) || strlen((string) $value) > 4096) {
                            throw new AaaInventoryException('Baris '.$row.': isi kolom tidak valid.');
                        }
                        // Keep literal tokens/passwords; other input is validated by the resource importer.
                        $data[$field] = is_string($value) ? $value : (string) $value;
                    } elseif (in_array($field, ['name', 'profile', 'group', 'limitation', 'new_password', 'service', 'preset', 'starts_when'], true)) {
                        if (! is_string($value) || strlen($value) > 128) {
                            throw new AaaInventoryException('Baris '.$row.': kolom teks harus berformat teks.');
                        }
                        $data[$field] = $field === 'new_password' ? $value : trim($value);
                    } else {
                        if ((! is_int($value) && ! is_float($value) && ! is_string($value))
                            || ! preg_match('/\A[0-9]{1,12}\z/', (string) $value)) {
                            throw new AaaInventoryException('Baris '.$row.': kolom angka harus bilangan bulat.');
                        }
                        $data[$field] = (int) $value;
                    }
                }
                if (count(array_filter($data, fn ($value) => $value !== null && $value !== '')) === 0) {
                    continue;
                }
                if ($category === null) {
                    $rows[] = $data;
                    continue;
                }
                $name = $data['name'] ?? null;
                $link = match ($category) {
                    'um_assignment' => $data['profile'] ?? '',
                    'um_profile_limitation' => $data['limitation'] ?? '',
                    default => '',
                };
                $key = strtolower((string) $name).'|'.strtolower((string) $link);
                if (! is_string($name) || $name === '' || isset($names[$key])) {
                    throw new AaaInventoryException('Baris '.$row.': nama kosong atau duplikat dalam file.');
                }
                $names[$key] = true;
                $rows[] = $data;
            }
            if ($rows === []) {
                throw new AaaInventoryException('File tidak memiliki data untuk diimpor.');
            }

            return $rows;
        } catch (AaaInventoryException $e) {
            throw $e;
        } catch (Throwable) {
            throw new AaaInventoryException('File XLSX tidak dapat dibaca. Unduh template baru.');
        } finally {
            $book?->disconnectWorksheets();
        }
    }

    public static function ready(AaaBackend $backend, ?User $actor): bool
    {
        if ($backend->mode === 'freeradius') {
            return AaaFreeRadiusPolicy::ready($backend, $actor);
        }
        return AaaLocalChangeService::policy($backend)::configured($backend, $actor)
            && AaaLocalChangeService::fresh($backend)
            && $backend->localWriter?->enabled === true
            && strcasecmp($backend->username, $backend->localWriter->username) !== 0
            && strcasecmp($backend->localWriter->username, 'admin') !== 0;
    }

    public static function import(User $actor, string $mode, int $backendId, string $category,
        #[\SensitiveParameter] array $rows): array
    {
        abort_unless(AaaAccess::allowed($actor), 403);
        self::fields($mode, $category);
        $backend = AaaBackend::with('localWriter')->where('mode', $mode)->find($backendId);
        if (! $backend || ! self::ready($backend, $actor)) {
            throw new AaaInventoryException('Backend tidak sesuai atau write/snapshot belum siap.');
        }
        if ($mode === 'freeradius') {
            $refresh = app(AaaFreeRadiusManager::class)->importCreates($actor, $backendId, $category, $rows);

            return ['count'=>count($rows), 'queued'=>false, 'refresh'=>$refresh];
        }
        $ids = app(AaaLocalChangeService::class)->importCreates($actor, $backendId, $category, $rows);

        return ['count'=>count($ids), 'queued'=>true, 'refresh'=>false];
    }
}
