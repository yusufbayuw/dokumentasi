<?php

namespace App\Support;

use App\Exports\MenuXlsxExport;
use Closure;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ActionGroup;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

final class MenuXlsx
{
    /** Every export explicitly lists safe metadata; never serialize a whole model. */
    public static function actions(string $filename, array $fields, Closure $canView, ?Closure $canImport = null,
        array $importFields = [], ?Closure $import = null): array
    {
        $actions = [
            Action::make('menuExportXlsx')->label('Ekspor XLSX')->icon('heroicon-o-arrow-down-tray')
                ->visible($canView)
                ->action(function (HasTable $livewire) use ($canView, $filename, $fields) {
                    abort_unless($canView(), 403);

                    return Excel::download(new MenuXlsxExport($livewire->getFilteredTableQuery(), $fields), $filename.'.xlsx');
                }),
        ];
        if ($canImport && $import) {
            $actions[] = Action::make('menuTemplateXlsx')->label('Template XLSX')->icon('heroicon-o-document-arrow-down')
                ->visible($canImport)->action(function () use ($canImport, $filename, $importFields) {
                    abort_unless($canImport(), 403);

                    return AaaWorkbook::templateFields($importFields, $filename);
                });
            $actions[] = Action::make('menuImportXlsx')->label('Impor XLSX')->icon('heroicon-o-arrow-up-tray')
                ->visible(fn () => $canImport() && self::localUploads())
                ->modalDescription('Gunakan template menu ini. Maksimal '.AaaWorkbook::limitsLabel().'. Menambah data baru saja; tidak mengubah data existing. Isikan ID referensi dari data master dan tanggal sebagai teks YYYY-MM-DD HH:MM:SS.')
                ->form([FileUpload::make('file')->label('File XLSX')->storeFiles(false)->disk('local')->visibility('private')
                    ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(\App\Support\AaaWorkbook::maxKib())->required()->previewable(false)])
                ->action(function (array $data) use ($canImport, $importFields, $import): void {
                    abort_unless($canImport() && self::localUploads(), 403);
                    $file = $data['file'] ?? null;
                    try {
                        if (! $file instanceof TemporaryUploadedFile || strtolower($file->getClientOriginalExtension()) !== 'xlsx') {
                            throw new AaaInventoryException('Gunakan file XLSX dari template.');
                        }
                        $rows = AaaWorkbook::readFields($file->getRealPath(), $importFields);
                        DB::transaction(fn () => $import($rows));
                        Notification::make()->title(count($rows).' data baru tersimpan')->success()->send();
                    } catch (AaaInventoryException $e) {
                        Notification::make()->title('Impor ditolak')->body(e($e->getMessage()))->warning()->send();
                    } catch (Throwable) {
                        // Validation/DB exceptions may contain secrets from the workbook.
                        Notification::make()->title('Impor tidak selesai')->body('Periksa format, referensi, dan duplikat. Tidak ada baris yang disimpan.')->warning()->send();
                    } finally {
                        if ($file instanceof TemporaryUploadedFile) {
                            try {
                                $file->delete();
                            } catch (Throwable) {
                                // Livewire expires abandoned temporary files.
                            }
                        }
                    }
                });
        }

        return [ActionGroup::make($actions)->label('Excel (XLSX)')->icon('heroicon-o-document-text')->button()];
    }

    public static function downloadRows(string $filename, array $headings, array $rows)
    {
        return response()->streamDownload(function () use ($headings, $rows): void {
            $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            try {
                $sheet = $book->getActiveSheet();
                foreach ([$headings, ...$rows] as $r => $values) {
                    foreach (array_values($values) as $c => $value) {
                        $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c+1).($r+1);
                        $numeric = is_int($value) || is_float($value);
                        $sheet->setCellValueExplicit($cell, $numeric ? $value : (string) ($value ?? ''),
                            $numeric ? \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC : \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    }
                }
                $sheet->freezePane('A2');
                foreach ($headings as $c => $heading) {
                    $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c+1))->setWidth(30);
                }
                $sheet->getStyle('A1:'.\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headings)).'1')->getFont()->setBold(true);
                (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, $filename.'.xlsx', ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public static function localUploads(): bool
    {
        return (config('livewire.temporary_file_upload.disk') ?: config('filesystems.default')) === 'local';
    }

    public static function validate(array $row, array $rules, int $index): array
    {
        $validator = Validator::make($row, $rules);
        if ($validator->fails()) {
            // Field name only, not cell contents (which may be credentials).
            throw new AaaInventoryException('Baris '.($index + 2).': kolom '.implode(', ', array_keys($validator->failed())).' tidak valid.');
        }

        return $validator->validated();
    }
}
