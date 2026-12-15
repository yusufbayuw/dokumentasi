<?php
namespace App\Http\Controllers;

use App\Models\{IpAuditRun, IpAuditResult};
use App\Services\IpAuditService;
use App\Exports\IpAuditWorkbook;
use Dompdf\Dompdf;

class IpAuditReportController extends Controller
{
    public function __invoke(IpAuditRun $run, string $format)
    {
        abort_unless(IpAuditService::canView(auth()->user()), 403);
        abort_unless($run->status === 'completed', 409);
        $name = 'audit-ip-'.$run->id;
        if ($format === 'xlsx') {
            $path = tempnam(storage_path('app'), 'ip-audit-');
            abort_if($path === false, 500);
            try {
                (new IpAuditWorkbook($run))->write($path);
                return response()->download($path, $name.'.xlsx', ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control'=>'private, no-store'])->deleteFileAfterSend(true);
            } catch (\Throwable $e) {
                @unlink($path);
                throw $e;
            }
        }
        abort_unless($format === 'pdf', 404);
        // Draw one page at a time, avoiding a giant HTML table.
        $pdf = new Dompdf(['defaultPaperSize' => 'a4', 'defaultPaperOrientation' => 'landscape']);
        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $bold = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'bold');
        $y = 24;
        $line = function ($text, $size = 10) use ($canvas, $font, &$y) {
            $canvas->text(25, $y, $text, $font, $size);
            $y += 16;
        };
        $line('AUDIT IP & SEGMEN #'.$run->id, 16);
        $line('Waktu: '.$run->created_at.' sampai '.$run->finished_at.' | Probe: '.$run->probe_host);
        $line('Total host: '.$run->total);
        $counts = $run->counts();
        foreach (IpAuditResult::CLASSES as $key => $label) {
            $line($label.': '.$counts[$key]);
        }
        $line('Tidak merespons ICMP bukan bukti IP kosong atau perangkat mati.');
        $line('Rekap segmen (jumlah IP):');
        foreach ($run->results()->selectRaw('segment, classification, count(*) as total')->groupBy('segment','classification')->orderBy('segment')->cursor() as $row) {
            if ($y > 550) { $canvas->new_page(); $y = 24; }
            $line($row->segment.' | '.IpAuditResult::CLASSES[$row->classification].': '.$row->total, 9);
        }
        $columns = [25, 130, 235, 335, 510, 690];
        $header = function () use ($canvas, $bold, $columns, &$y, $run) {
            $canvas->new_page();
            $canvas->text(25, 18, 'Lampiran semua IP - Audit #'.$run->id, $bold, 12);
            foreach (['Segmen','IP','Ping','Device','Klasifikasi','RTT (ms)'] as $i => $label) {
                $canvas->text($columns[$i], 40, $label, $bold, 8);
            }
            $y = 58;
        };
        $header();
        foreach ($run->results()->lazyById(1000) as $row) {
            $cells = [$row->segment, $row->ip, IpAuditResult::PING[$row->ping_status], $row->device_names ?: '-', IpAuditResult::CLASSES[$row->classification], (string) ($row->latency_ms ?? '-')];
            $wrapped = array_map(static function ($value, $length) {
                $lines = [];
                $value = preg_replace('/\s+/u', ' ', $value) ?? '';
                do {
                    $part = mb_strimwidth($value, 0, $length, '', 'UTF-8');
                    $lines[] = $part;
                    $value = mb_substr($value, mb_strlen($part, 'UTF-8'), null, 'UTF-8');
                } while ($value !== '');
                return $lines;
            }, $cells, [22,22,21,32,34,18]);
            $height = max(array_map('count', $wrapped));
            for ($i=0; $i<$height; $i++) {
                if ($y > 550) { $header(); }
                foreach ($wrapped as $col => $lines) {
                    $canvas->text($columns[$col], $y, $lines[$i] ?? '', $font, 7);
                }
                $y += 11;
            }
            $y += 3;
        }
        $canvas->page_text(740, 570, '{PAGE_NUM}/{PAGE_COUNT}', $font, 8);
        return response($canvas->output(), 200, ['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="'.$name.'.pdf"','Cache-Control'=>'private, no-store']);
    }
}
