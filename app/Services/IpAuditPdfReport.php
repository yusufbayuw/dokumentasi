<?php

namespace App\Services;

use App\Models\IpAuditResult;
use App\Models\IpAuditRun;
use Dompdf\Canvas;
use Dompdf\Dompdf;

/**
 * Paginated canvas report: avoid a single, unbounded HTML table for large IP pools.
 */
class IpAuditPdfReport
{
    private const NAVY = [0.063, 0.145, 0.235];
    private const TEAL = [0.047, 0.565, 0.588];
    private const INK = [0.114, 0.184, 0.259];
    private const MUTED = [0.32, 0.39, 0.47];
    private const LIGHT = [0.94, 0.96, 0.98];
    private const WHITE = [1, 1, 1];
    private const BORDER = [0.86, 0.89, 0.92];

    // Short labels retain the distinction between reachability and inventory.
    private const CATEGORIES = [
        'known_active' => ['Merespons, ada device', [0.047, 0.49, 0.36]],
        'known_no_reply' => ['Tidak merespons, ada device', [0.72, 0.18, 0.22]],
        'unknown_active' => ['Merespons, tanpa device', [0.72, 0.38, 0.05]],
        'unassigned_no_reply' => ['Tidak merespons, tanpa device', [0.28, 0.39, 0.53]],
        'error' => ['Error pemeriksaan', [0.48, 0.22, 0.65]],
        'not_allowed' => ['Di luar CIDR yang diizinkan', [0.36, 0.42, 0.48]],
        'pending' => ['Belum dipindai', [0.48, 0.53, 0.59]],
    ];

    private Canvas $canvas;
    private string $font;
    private string $bold;
    private float $width;
    private float $height;
    private float $usable;
    private float $y;
    private const MARGIN = 32;

    public function render(IpAuditRun $run, ?IpAuditRun $baseline = null): string
    {
        $pdf = new Dompdf(['defaultPaperSize' => 'a4', 'defaultPaperOrientation' => 'landscape']);
        $this->canvas = $pdf->getCanvas();
        $this->font = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $this->bold = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'bold');
        $this->width = $this->canvas->get_width();
        $this->height = $this->canvas->get_height();
        $this->usable = $this->width - 2 * self::MARGIN;

        $counts = $run->counts();
        $this->overview($run, $counts);
        $this->segmentSummary($run, $counts);
        $this->intelligence($run, $baseline);
        $this->details($run);

        $this->canvas->page_text(self::MARGIN, $this->height - 24, 'DOKUMENTASI  /  Audit IP #'.$run->id.'  /  Data internal', $this->font, 8, self::MUTED);
        $this->canvas->page_text($this->width - 112, $this->height - 24, '{PAGE_NUM} / {PAGE_COUNT}', $this->font, 8, self::MUTED);

        return $this->canvas->output();
    }

    private function overview(IpAuditRun $run, array $counts): void
    {
        $m = self::MARGIN;
        $this->fill(0, 0, $this->width, 137, self::NAVY);
        $this->fill(0, 0, 9, 137, self::TEAL);
        $this->text($m, 20, 'DOKUMENTASI  /  INFRASTRUKTUR JARINGAN', 10, self::WHITE, true);
        $this->text($m, 43, 'Laporan Audit IP & Segmen', 26, self::WHITE, true);
        $this->text($m, 81, 'Ringkasan eksekutif  |  Audit #'.$run->id.'  |  '.($run->finished_at?->format('d/m/Y H:i') ?? '-'), 11, self::WHITE);
        $this->text($m, 108, $this->fit('Cakupan: '.count($run->scope ?? []).' segmen  |  Probe: '.($run->probe_host ?: '-').'  |  Pemohon: '.($run->requested_by ?: '-'), $this->usable, 9), 9, [0.77, 0.85, 0.91]);

        $reachable = $counts['known_active'] + $counts['unknown_active'];
        $checked = $reachable + $counts['known_no_reply'] + $counts['unassigned_no_reply'];
        $needsReview = $counts['known_no_reply'] + $counts['unknown_active'] + $counts['error'] + $counts['not_allowed'];
        $gap = 12;
        $w = ($this->usable - 3 * $gap) / 4;
        $cards = [
            ['TOTAL IP HOST', $run->total, 'Seluruh cakupan audit', self::NAVY],
            ['MERESPONS ICMP', $reachable, 'Device terdaftar dan lainnya', self::CATEGORIES['known_active'][1]],
            ['DEVICE TANPA RESPONS', $counts['known_no_reply'], 'Perlu pemeriksaan konektivitas', self::CATEGORIES['known_no_reply'][1]],
            ['PERLU TINDAK LANJUT', $needsReview, 'Termasuk error dan CIDR di luar izin', self::CATEGORIES['unknown_active'][1]],
        ];
        foreach ($cards as $i => [$label, $value, $note, $color]) {
            $x = $m + $i * ($w + $gap);
            $this->fill($x, 151, $w, 79, self::LIGHT);
            $this->fill($x, 151, $w, 3, $color);
            $this->text($x + 12, 163, $label, 8, self::MUTED, true);
            $this->text($x + 12, 181, $this->number($value), 23, $color, true);
            $this->text($x + 12, 210, $this->fit($note, $w - 24, 7.3), 7.3, self::MUTED);
        }

        $this->text($m, 248, 'Komposisi hasil pemeriksaan', 13, self::INK, true);
        $this->text($m, 267, 'Hasil merespons / tanpa respons: '.$this->number($checked).' IP  |  Penyebut persentase: seluruh IP dalam audit', 9, self::MUTED);
        $barY = 287;
        $this->fill($m, $barY, $this->usable, 16, self::LIGHT);
        $x = $m;
        foreach (self::CATEGORIES as $key => [$label, $color]) {
            $value = $counts[$key];
            if ($value > 0 && $run->total > 0) {
                $length = $this->usable * $value / $run->total;
                $this->fill($x, $barY, $length, 16, $color);
                $x += $length;
            }
        }
        $legendW = ($this->usable - 20) / 2;
        foreach (array_keys(self::CATEGORIES) as $i => $key) {
            [$label, $color] = self::CATEGORIES[$key];
            $x = $m + ($i % 2) * ($legendW + 20);
            $y = 315 + intdiv($i, 2) * 24;
            $this->fill($x, $y + 3, 9, 9, $color);
            $this->text($x + 16, $y, $label, 9, self::INK);
            $value = $this->number($counts[$key]).'  ('.$this->percent($counts[$key], $run->total).'%)';
            $this->right($x + $legendW, $y, $value, 9, self::INK, true);
        }

        $this->fill($m, 423, $this->usable, 105, self::LIGHT);
        $this->fill($m, 423, 4, 105, self::TEAL);
        $this->text($m + 14, 434, 'Interpretasi & tindak lanjut', 11, self::NAVY, true);
        $notes = [
            'Device tanpa respons: periksa daya, jalur jaringan dan kebijakan ICMP. Jangan menyimpulkan device mati hanya dari ping.',
            'IP merespons tanpa device: cocokkan dengan inventaris atau interface yang belum dicatat; jangan langsung menandai sebagai ancaman.',
            'IP tanpa respons dan tanpa device hanya kandidat tersedia. Konfirmasi alokasi, reservasi atau DHCP sebelum digunakan.',
            'Error dan CIDR di luar izin bukan hasil ping negatif. Periksa worker, routing dan cakupan CIDR yang disetujui.',
        ];
        $yy = 451;
        foreach ($notes as $note) {
            $this->text($m + 14, $yy, '-', 8.5, self::TEAL, true);
            foreach ($this->wrap($note, $this->usable - 45, 8.5) as $line) {
                $this->text($m + 26, $yy, $line, 8.5, self::INK);
                $yy += 12;
            }
            $yy += 3;
        }
        $this->rule(541);
    }

    private function segmentSummary(IpAuditRun $run, array $counts): void
    {
        $this->canvas->new_page();
        $this->sectionHeader($run, '02  /  REKAP SEGMEN', 'Rekap per segmen jaringan');
        $this->text(self::MARGIN, 94, 'Jumlah IP host menurut klasifikasi. Network dan broadcast tidak termasuk.', 9, self::MUTED);
        $columns = [135, 65, 96, 96, 96, 96, 66, 72, $this->usable - 722];
        $headers = ['Segmen / CIDR', 'Total host', 'Aktif + device', 'Tanpa respons + device', 'Aktif tanpa device', 'Tanpa respons tanpa device', 'Error', 'Di luar izin', 'Pending'];
        $this->y = 116;
        $this->tableHeader($headers, $columns);
        $index = 0;
        $keys = array_keys(self::CATEGORIES);
        $groups = $run->results()->selectRaw('network_id, segment, classification, COUNT(*) AS total')
            ->groupBy('network_id', 'segment', 'classification')->orderBy('network_id')->cursor();
        $current = null;
        $segmentCounts = [];
        foreach ($groups as $row) {
            $id = (string)$row->network_id.'|'.$row->segment;
            if ($current !== null && $current !== $id) {
                $this->segmentRow($run, $segment, $segmentCounts, $columns, $headers, $keys, $index++);
                $segmentCounts = [];
            }
            $current = $id;
            $segment = $row->segment;
            $segmentCounts[$row->classification] = (int) $row->total;
        }
        if ($current !== null) {
            $this->segmentRow($run, $segment, $segmentCounts, $columns, $headers, $keys, $index++);
        }
        $this->segmentRow($run, 'TOTAL', $counts, $columns, $headers, $keys, $index, true);
        $this->y += 12;
        foreach ($this->wrap('Keterangan: aktif = merespons ICMP; tanpa respons = tidak menerima balasan ICMP. Di luar izin dan error tidak dihitung sebagai tanpa respons.', $this->usable, 9) as $line) {
            if ($this->y + 12 > $this->height - 42) {
                $this->canvas->new_page();
                $this->sectionHeader($run, '02  /  REKAP SEGMEN', 'Rekap per segmen jaringan (lanjutan)');
                $this->y = 100;
            }
            $this->text(self::MARGIN, $this->y, $line, 9, self::MUTED);
            $this->y += 12;
        }
        $this->auditTrace($run);
        $this->rule($this->height - 35);
    }

    private function auditTrace(IpAuditRun $run): void
    {
        $m = self::MARGIN;
        $gap = 18;
        $w = ($this->usable - $gap) / 2;
        $pairs = [
            ['Referensi', 'Audit #'.$run->id],
            ['Cakupan', match ($run->scope_type) {
                'all' => 'Semua segmen',
                'segment' => 'Satu segmen',
                'ip' => 'Satu IP',
                default => $run->scope_type,
            }],
            ['Waktu mulai', $run->started_at?->format('d/m/Y H:i:s') ?? '-'],
            ['Waktu selesai', $run->finished_at?->format('d/m/Y H:i:s') ?? '-'],
            ['Host probe', $run->probe_host ?: '-'],
            ['Pemohon audit', $run->requested_by ?: '-'],
        ];
        $rows = [];
        for ($i = 0; $i < count($pairs); $i += 2) {
            $a = $pairs[$i];
            $b = $pairs[$i + 1];
            $aLines = $this->wrap($a[1], $w - 28, 10);
            $bLines = $this->wrap($b[1], $w - 28, 10);
            $rows[] = [$a[0], $aLines, $b[0], $bLines, 30 + max(count($aLines), count($bLines)) * 13];
        }
        $blockHeight = 32 + array_sum(array_column($rows, 4));
        if ($this->y + 22 + $blockHeight > $this->height - 45) {
            $this->rule($this->height - 35);
            $this->canvas->new_page();
            $this->sectionHeader($run, '02  /  REKAP SEGMEN', 'Jejak audit');
            $this->y = 94;
        } else {
            $this->y += 22;
        }
        $this->text($m, $this->y, 'Jejak audit', 13, self::NAVY, true);
        $this->y += 22;
        foreach ($rows as [$aLabel, $aLines, $bLabel, $bLines, $h]) {
            if ($this->y + $h > $this->height - 45) {
                $this->rule($this->height - 35);
                $this->canvas->new_page();
                $this->sectionHeader($run, '02  /  REKAP SEGMEN', 'Jejak audit (lanjutan)');
                $this->y = 94;
            }
            foreach ([[$m, $aLabel, $aLines], [$m + $w + $gap, $bLabel, $bLines]] as [$x, $label, $lines]) {
                $this->fill($x, $this->y, $w, $h - 4, self::LIGHT);
                $this->text($x + 12, $this->y + 7, $label, 8, self::MUTED, true);
                foreach ($lines as $j => $line) {
                    $this->text($x + 12, $this->y + 20 + 13 * $j, $line, 10, self::INK);
                }
            }
            $this->y += $h;
        }
    }

    private function segmentRow(IpAuditRun $run, string $segment, array $counts, array $columns, array $headers, array $keys, int $index, bool $total = false): void
    {
        if ($this->y + 25 > $this->height - 46) {
            $this->rule($this->height - 35);
            $this->canvas->new_page();
            $this->sectionHeader($run, '02  /  REKAP SEGMEN', 'Rekap per segmen jaringan (lanjutan)');
            $this->y = 100;
            $this->tableHeader($headers, $columns);
        }
        $bg = $total ? self::NAVY : ($index % 2 === 0 ? self::LIGHT : self::WHITE);
        if ($total || $index % 2 === 0) {
            $this->fill(self::MARGIN, $this->y, $this->usable, 25, $bg);
        }
        $x = self::MARGIN;
        $this->text($x + 8, $this->y + 7, $segment, 9, $total ? self::WHITE : self::INK, true);
        $x += $columns[0];
        $numbers = array_merge([array_sum($counts)], array_map(fn ($k) => $counts[$k] ?? 0, $keys));
        foreach ($numbers as $i => $value) {
            $color = $total ? self::WHITE : ($i === 0 || $value === 0 ? self::INK : self::CATEGORIES[$keys[$i-1]][1]);
            $this->right($x + $columns[$i+1] - 8, $this->y + 7, $this->number($value), 9, $color, $total || $i === 0);
            $x += $columns[$i+1];
        }
        $this->y += 25;
    }

    private function intelligence(IpAuditRun $run, ?IpAuditRun $baseline): void
    {
        $service = app(IpAuditIntelligence::class);
        $capacity = $service->capacity($run);
        $compare = $baseline && $service->comparable($run, $baseline);
        if (! $capacity && ! $compare) {
            return;
        }
        $this->canvas->new_page();
        $this->sectionHeader($run, 'NETWORK INTELLIGENCE', 'Perubahan dan kapasitas jaringan');
        $this->y = 100;
        if ($compare) {
            $this->text(self::MARGIN, $this->y, 'Perbandingan audit #'.$baseline->id.' dengan #'.$run->id.' (cakupan dan host probe sama)', 11, self::INK, true);
            $this->y += 24;
            foreach ($service->changes($run, $baseline) as $key => $count) {
                $this->text(self::MARGIN, $this->y, (IpAuditIntelligence::CHANGES[$key] ?? 'Dokumentasi berubah').': '.$this->number($count), 10, self::INK);
                $this->y += 16;
            }
            $this->y += 8;
            $this->text(self::MARGIN, $this->y, 'Dokumentasi berubah: jumlah/nama device atau interface berbeda; bukan identitas fisik.', 9, self::MUTED);
            $this->y += 25;
        }
        if (! $capacity) {
            return;
        }
        $this->text(self::MARGIN, $this->y, 'Kapasitas subnet berdasarkan snapshot', 11, self::INK, true);
        $this->y += 18;
        $columns = [135, 75, 100, 95, 95, 100, 95, $this->usable - 695];
        $headers = ['Segmen', 'Host', 'Terdokumentasi', 'Aktif tanpa device', 'Kandidat tersedia', 'Belum diketahui', 'Cek tidak valid', 'Terdok./aktif (%)'];
        $this->tableHeader($headers, $columns);
        foreach ($capacity as $row) {
            if ($this->y + 26 > $this->height - 80) {
                $this->rule($this->height - 35);
                $this->canvas->new_page();
                $this->sectionHeader($run, 'NETWORK INTELLIGENCE', 'Kapasitas subnet (lanjutan)');
                $this->y = 100;
                $this->tableHeader($headers, $columns);
            }
            $x = self::MARGIN;
            foreach (array_values($row) as $i => $value) {
                if ($i === 0) {
                    $this->text($x + 8, $this->y + 6, $value, 9, self::INK);
                } else {
                    $this->right($x + $columns[$i] - 8, $this->y + 6, (string) $value, 9, self::INK);
                }
                $x += $columns[$i];
            }
            $this->y += 23;
        }
        $this->y += 7;
        $this->text(self::MARGIN, $this->y, 'Terpakai = terdokumentasi atau aktif; kandidat tersedia bukan jaminan IP kosong.', 9, self::MUTED);
        $this->y += 13;
        $this->text(self::MARGIN, $this->y, 'Belum diketahui = tanpa device dan tanpa hasil ping valid. Cek tidak valid dapat mencakup device terdokumentasi.', 9, self::MUTED);
    }

    private function details(IpAuditRun $run): void
    {
        $columns = [110, 100, 220, 92, 190, $this->usable - 712];
        $headers = ['Segmen / CIDR', 'IP Address', 'Device / tipe / ruangan / interface', 'Ping', 'Klasifikasi / catatan error', 'RTT (ms)'];
        $this->detailPage($run, $headers, $columns);
        $index = 0;
        foreach ($run->results()->lazyById(1000) as $row) {
            $category = self::CATEGORIES[$row->classification];
            $device = $row->device_names ?: '-';
            $metadata = array_filter([$row->device_types, $row->locations, $row->interfaces]);
            if ($metadata) {
                $device .= "\n".implode(' / ', $metadata);
            }
            $classification = $category[0];
            if ($row->classification === 'error' && filled($row->message)) {
                $classification .= "\n".$row->message;
            }
            $cells = [$row->segment, $row->ip, $device, IpAuditResult::PING[$row->ping_status], $classification, (string) ($row->latency_ms ?? '-')];
            $lines = [];
            foreach ($cells as $i => $cell) {
                $lines[] = $this->wrap($cell, $columns[$i] - 16, 8);
            }
            $max = max(array_map('count', $lines));
            $rowHeight = max(21, $max * 11 + 8);
            // Keep normal rows together; exceptionally long inventory fields can span pages.
            if ($this->y + $rowHeight > $this->height - 45 && $rowHeight <= $this->height - 150) {
                $this->rule($this->height - 35);
                $this->detailPage($run, $headers, $columns, true);
            }
            $offset = 0;
            while ($offset < $max) {
                $room = (int) floor(($this->height - 45 - $this->y - 8) / 11);
                if ($room < 1 || $this->y + 21 > $this->height - 45) {
                    $this->rule($this->height - 35);
                    $this->detailPage($run, $headers, $columns, true);
                    continue;
                }
                $take = min($room, $max - $offset);
                $h = max(21, $take * 11 + 8);
                if ($index % 2 === 0) {
                    $this->fill(self::MARGIN, $this->y, $this->usable, $h, self::LIGHT);
                }
                $this->fill(self::MARGIN, $this->y, 3, $h, $category[1]);
                $x = self::MARGIN;
                foreach ($lines as $i => $cellLines) {
                    for ($j = 0; $j < $take; $j++) {
                        $value = $cellLines[$offset + $j] ?? '';
                        if ($value !== '') {
                            $this->text($x + 8, $this->y + 4 + $j * 11, $value, 8, $i === 4 ? $category[1] : self::INK, false);
                        }
                    }
                    $x += $columns[$i];
                }
                $this->y += $h;
                $offset += $take;
            }
            $index++;
        }
        $this->rule($this->height - 35);
    }

    private function detailPage(IpAuditRun $run, array $headers, array $columns, bool $continued = false): void
    {
        $this->canvas->new_page();
        $this->sectionHeader($run, '03  /  LAMPIRAN LENGKAP', 'Daftar seluruh IP'.($continued ? ' (lanjutan)' : ''));
        $this->text(self::MARGIN, 94, 'Snapshot audit; mencakup seluruh host, bukan hanya perangkat terdaftar atau hasil filter.', 9, self::MUTED);
        $this->y = 115;
        $this->tableHeader($headers, $columns);
    }

    private function sectionHeader(IpAuditRun $run, string $section, string $title): void
    {
        $this->fill(0, 0, $this->width, 78, self::NAVY);
        $this->fill(0, 0, 7, 78, self::TEAL);
        $this->text(self::MARGIN, 13, $section.'  |  AUDIT #'.$run->id, 9, [0.68, 0.84, 0.88], true);
        $this->text(self::MARGIN, 31, $title, 22, self::WHITE, true);
        $this->right($this->width - self::MARGIN, 15, $run->finished_at?->format('d/m/Y H:i') ?? '-', 9, self::WHITE);
    }

    private function tableHeader(array $headers, array $columns): void
    {
        $lines = [];
        foreach ($headers as $i => $header) {
            $lines[] = $this->wrap($header, $columns[$i] - 16, 8, true);
        }
        $h = max(29, max(array_map('count', $lines)) * 10 + 12);
        $this->fill(self::MARGIN, $this->y, $this->usable, $h, self::TEAL);
        $x = self::MARGIN;
        foreach ($lines as $i => $parts) {
            foreach ($parts as $j => $part) {
                $this->text($x + 8, $this->y + 6 + $j * 10, $part, 8, self::WHITE, true);
            }
            $x += $columns[$i];
        }
        $this->y += $h;
    }

    private function text(float $x, float $y, string $value, float $size, array $color, bool $bold = false): void
    {
        $this->canvas->text($x, $y, $value, $bold ? $this->bold : $this->font, $size, $color);
    }

    private function right(float $x, float $y, string $value, float $size, array $color, bool $bold = false): void
    {
        $this->text($x - $this->measure($value, $size, $bold), $y, $value, $size, $color, $bold);
    }

    private function fill(float $x, float $y, float $w, float $h, array $color): void
    {
        $this->canvas->filled_rectangle($x, $y, $w, $h, $color);
    }

    private function rule(float $y): void
    {
        $this->canvas->line(self::MARGIN, $y, $this->width - self::MARGIN, $y, self::BORDER, 0.6);
    }

    private function measure(string $text, float $size, bool $bold = false): float
    {
        return $this->canvas->get_text_width($text, $bold ? $this->bold : $this->font, $size);
    }

    private function fit(string $text, float $width, float $size): string
    {
        $text = preg_replace('/\\s+/u', ' ', $text) ?? '-';
        if ($this->measure($text, $size) <= $width) {
            return $text;
        }
        while (mb_strlen($text) > 0 && $this->measure($text.'...', $size) > $width) {
            $text = mb_substr($text, 0, -1);
        }
        return $text.'...';
    }

    private function wrap(string $text, float $width, float $size, bool $bold = false): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [''] as $paragraph) {
            $words = preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $line = '';
            foreach ($words as $word) {
                $next = $line === '' ? $word : $line.' '.$word;
                if ($this->measure($next, $size, $bold) <= $width) {
                    $line = $next;
                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                // Break an unusually long token at glyph boundaries, never truncate a cell.
                while ($this->measure($word, $size, $bold) > $width && mb_strlen($word) > 1) {
                    $low = 1;
                    $high = mb_strlen($word);
                    while ($low < $high) {
                        $mid = intdiv($low + $high + 1, 2);
                        if ($this->measure(mb_substr($word, 0, $mid), $size, $bold) <= $width) {
                            $low = $mid;
                        } else {
                            $high = $mid - 1;
                        }
                    }
                    $lines[] = mb_substr($word, 0, $low);
                    $word = mb_substr($word, $low);
                }
                $line = $word;
            }
            $lines[] = $line;
        }
        return $lines ?: [''];
    }

    private function number(int $value): string
    {
        return number_format($value, 0, ',', '.');
    }

    private function percent(int $value, int $total): string
    {
        return number_format($total > 0 ? $value / $total * 100 : 0, 1, ',', '.');
    }
}
