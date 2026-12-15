<?php

namespace App\Exports;

use App\Models\IpAuditResult;
use App\Models\IpAuditRun;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\AutoFilter;

class IpAuditWorkbook
{
    public function __construct(private IpAuditRun $run) {}

    public function write(string $path): void
    {
        $writer = new Writer();
        $writer->openToFile($path);
        try {
            $writer->getCurrentSheet()->setName('Ringkasan');
            $this->header($writer, ['Indikator', 'Nilai']);
            foreach ([
                ['Audit', $this->run->id], ['Total IP', $this->run->total],
                ['Mulai', (string) $this->run->started_at], ['Selesai', (string) $this->run->finished_at],
                ['Probe', $this->run->probe_host], ['Catatan', 'Tidak merespons ICMP bukan bukti IP kosong atau perangkat mati.'],
            ] as $row) {
                $this->row($writer, $row);
            }
            foreach ($this->run->counts() as $key => $value) {
                $this->row($writer, [IpAuditResult::CLASSES[$key], $value]);
            }

            $this->detail($writer, false);
            $writer->addNewSheetAndMakeItCurrent()->setName('Rekap Segmen');
            $this->header($writer, ['Segmen', 'Klasifikasi', 'Jumlah']);
            foreach ($this->run->results()->selectRaw('segment, classification, count(*) as total')->groupBy('segment', 'classification')->orderBy('segment')->cursor() as $row) {
                $this->row($writer, [$row->segment, IpAuditResult::CLASSES[$row->classification], (int) $row->total]);
            }
            $this->detail($writer, true);
        } finally {
            $writer->close();
        }
    }

    private function detail(Writer $writer, bool $findings): void
    {
        $title = $findings ? 'Temuan' : 'Semua IP';
        $headings = ['Segmen', 'IP', 'Ping', 'Jumlah Device', 'Device', 'Tipe', 'Ruangan', 'Interface', 'Klasifikasi', 'Latency (ms)', 'Waktu', 'Catatan'];
        $page = 1;
        $count = 0;
        $writer->addNewSheetAndMakeItCurrent()->setName($title);
        $this->header($writer, $headings);
        $query = $this->run->results()->when($findings, fn ($q) => $q->whereIn('classification', ['known_no_reply', 'unknown_active', 'error', 'not_allowed']));
        // Snapshot rows are inserted in segment and numeric IP order; lazyById
        // also prevents buffered MySQL results from consuming excess memory.
        foreach ($query->lazyById(1000) as $row) {
            if ($count === 1048575) {
                $writer->getCurrentSheet()->setAutoFilter(new AutoFilter(0, 1, 11, $count + 1));
                $writer->addNewSheetAndMakeItCurrent()->setName($title.' '.++$page);
                $this->header($writer, $headings);
                $count = 0;
            }
            $this->row($writer, [$row->segment, $row->ip, IpAuditResult::PING[$row->ping_status], $row->device_count,
                $row->device_names, $row->device_types, $row->locations, $row->interfaces,
                IpAuditResult::CLASSES[$row->classification], $row->latency_ms, (string) $row->checked_at, $row->message]);
            $count++;
        }
        if ($count > 0) {
            $writer->getCurrentSheet()->setAutoFilter(new AutoFilter(0, 1, 11, $count + 1));
        }
    }

    private function row(Writer $writer, array $values, ?Style $style = null): void
    {
        // OpenSpout's fromValue interprets '=' as formulas. Explicit strings
        // preserve inventory names, leading zeros and untrusted text literally.
        $cells = array_map(fn ($value) => is_string($value) ? new StringCell($value, null) : Cell::fromValue($value), $values);
        $writer->addRow(new Row($cells, $style));
    }

    private function header(Writer $writer, array $values): void
    {
        $sheet = $writer->getCurrentSheet();
        $sheet->setSheetView((new SheetView())->setFreezeRow(2));
        $sheet->setColumnWidthForRange(23, 1, count($values));
        if (count($values) === 12) {
            $sheet->setColumnWidth(38, 5, 9, 12);
        } elseif (count($values) === 2) {
            $sheet->setColumnWidth(65, 1, 2);
        }
        $this->row($writer, $values, (new Style())->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('24476A'));
    }
}
