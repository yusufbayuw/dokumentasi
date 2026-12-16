<?php

namespace App\Exports;

use App\Models\IpAuditResult;
use App\Models\IpAuditRun;
use App\Services\IpAuditIntelligence;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\AutoFilter;

class IpAuditWorkbook
{
    public function __construct(private IpAuditRun $run, private ?IpAuditRun $baseline = null) {}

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
            $this->intelligence($writer);
        } finally {
            $writer->close();
        }
    }

    private function intelligence(Writer $writer): void
    {
        $service = app(IpAuditIntelligence::class);
        if ($capacity = $service->capacity($this->run)) {
            $writer->addNewSheetAndMakeItCurrent()->setName('Kapasitas Subnet');
            $this->header($writer, ['Segmen', 'Total host', 'Terdokumentasi', 'Aktif tanpa device', 'Kandidat tersedia', 'Belum diketahui tanpa device', 'Pemeriksaan tidak valid', 'Terdokumentasi atau aktif (%)']);
            foreach ($capacity as $segment) {
                $this->row($writer, array_values($segment));
            }
            $this->row($writer, ['Kandidat tersedia bukan jaminan IP kosong.']);
        }
        if (! $this->baseline || ! $service->comparable($this->run, $this->baseline)) {
            return;
        }
        $writer->addNewSheetAndMakeItCurrent()->setName('Ringkasan Perubahan');
        $this->header($writer, ['Indikator', 'Nilai']);
        $this->row($writer, ['Audit sebelumnya', $this->baseline->id]);
        $this->row($writer, ['Audit saat ini', $this->run->id]);
        foreach ($service->changes($this->run, $this->baseline) as $key => $count) {
            $this->row($writer, [IpAuditIntelligence::CHANGES[$key] ?? 'Dokumentasi berubah', $count]);
        }
        $this->row($writer, ['Perubahan dokumentasi berdasarkan jumlah/nama device dan interface, bukan identitas fisik.']);
        $headings = ['Segmen', 'IP', 'Respons sebelumnya', 'Respons sekarang', 'Perubahan respons', 'Device sebelumnya', 'Device sekarang', 'Interface sebelumnya', 'Interface sekarang', 'Dokumentasi berubah'];
        $writer->addNewSheetAndMakeItCurrent()->setName('Perubahan IP');
        $this->header($writer, $headings);
        $count = 0;
        $page = 1;
        foreach ($service->results($this->run, $this->baseline)->where(fn ($q) => $q->where('reachability_change', '!=', 'unchanged')->orWhere('assignment_change', 1))->lazyById(1000) as $row) {
            if ($count === 1048575) {
                $writer->addNewSheetAndMakeItCurrent()->setName('Perubahan IP '.++$page);
                $this->header($writer, $headings);
                $count = 0;
            }
            $this->row($writer, [$row->segment, $row->ip, IpAuditResult::PING[$row->previous_ping] ?? '-', IpAuditResult::PING[$row->ping_status],
                IpAuditIntelligence::CHANGES[$row->reachability_change], $row->previous_device, $row->device_names,
                $row->previous_interfaces, $row->interfaces, $row->assignment_change === null ? 'Tidak dapat dibandingkan' : ($row->assignment_change ? 'Ya' : 'Tidak')]);
            $count++;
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
