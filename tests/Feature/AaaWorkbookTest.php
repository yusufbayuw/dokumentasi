<?php

namespace Tests\Feature;

use App\Support\AaaInventoryException;
use App\Support\AaaWorkbook;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AaaWorkbookTest extends TestCase
{
    private function workbook(array $rows, ?callable $modify = null): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        foreach ($rows as $r => $values) {
            foreach ($values as $c => $value) {
                if ($value !== null) {
                    $sheet->setCellValueExplicit([$c+1, $r+1], $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                }
            }
        }
        if ($modify) {
            $modify($book);
        }
        $path = tempnam(sys_get_temp_dir(), 'aaa-test-');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    public function test_mode_specific_xlsx_templates_and_literal_fields(): void
    {
        $cases = [
            ['mikrotik_local','hotspot_user',['00123','staff','synthetic-only-secret']],
            ['user_manager','um_user',['ytb-um-a','staff-eap',2,'synthetic-only-secret']],
            ['freeradius','radius_user',['00001',null,'synthetic-only-secret']],
            ['user_manager','um_assignment',['ytb-um-a','ytb-um-plan']],
            ['freeradius','radius_group',['staff',10,20,3600]],
        ];
        foreach ($cases as [$mode,$category,$values]) {
            $fields = AaaWorkbook::fields($mode,$category);
            $path = $this->workbook([$fields,$values]);
            try {
                $this->assertSame([array_combine($fields,$values)], AaaWorkbook::read($path,$mode,$category));
            } finally {
                unlink($path);
            }
        }
        $this->assertArrayHasKey('um_profile_limitation', AaaWorkbook::categories('user_manager'));
        $this->assertArrayNotHasKey('radius_accounting_open', AaaWorkbook::categories('freeradius'));
    }

    public function test_configured_row_limit_applies_to_reader_and_template(): void
    {
        $header = AaaWorkbook::fields('freeradius','radius_user');
        $path = $this->workbook([$header, ['alice',null,'synthetic-only-secret'], ['bob',null,'synthetic-only-secret']]);
        try {
            config(['cmdb.xlsx.max_rows'=>2, 'cmdb.xlsx.max_kib'=>128]);
            $this->assertCount(2, AaaWorkbook::read($path,'freeradius','radius_user'));
            $this->assertSame('2 baris, 128 KiB', AaaWorkbook::limitsLabel());
            config(['cmdb.xlsx.max_rows'=>1]);
            $this->expectException(AaaInventoryException::class);
            $this->expectExceptionMessage('maksimal 1 baris');
            AaaWorkbook::read($path,'freeradius','radius_user');
        } finally {
            unlink($path);
        }
    }

    public function test_import_rejects_formula_duplicate_wrong_header_and_excess_rows(): void
    {
        $header = AaaWorkbook::fields('freeradius','radius_user');
        $row = ['alice',null,'synthetic-only-secret'];
        $cases = [
            [[$header,$row], fn (Spreadsheet $book) => $book->getActiveSheet()->setCellValueExplicit('A2','=1+1', DataType::TYPE_FORMULA)],
            [[$header,$row,['ALICE',null,'synthetic-only-secret']],null],
            [[['name','password','group'],$row],null],
            [[$header,...array_map(fn($i)=>['user-'.$i,null,'synthetic-only-secret'],range(1,26))],null],
            [[$header,$row], fn (Spreadsheet $book) => $book->createSheet()],
        ];
        foreach ($cases as $caseIndex=>[$rows,$modify]) {
            $path = $this->workbook($rows,$modify);
            try {
                AaaWorkbook::read($path,'freeradius','radius_user');
                $this->fail('Invalid workbook must not be accepted: '.$caseIndex.'');
            } catch (AaaInventoryException $e) {
                $this->assertStringNotContainsString('synthetic-only-secret',$e->getMessage());
            } finally {
                unlink($path);
            }
        }
    }
}
