<?php

namespace App\Services;

use App\Filament\Pages\FingerprintCenter;
use App\Filament\Pages\NetworkSlaReport;
use App\Filament\Resources\DeviceResource;
use App\Filament\Resources\NetworkIncidentResource;
use App\NetworkMonitoring\ObservedAvailability;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class OperationalPeriodSummary
{
    public static function canView(): bool
    {
        return auth()->user() !== null && auth()->user()->is_active !== false
            && (DeviceResource::canViewAny() || FingerprintCenter::canAccess()
                || NetworkSlaReport::canAccess() || NetworkIncidentResource::canViewAny());
    }

    public function report(): array
    {
        abort_unless(self::canView(), 403);

        $end = now()->toImmutable()->startOfDay();
        $start = $end->subDays(30);
        $periods = [];
        foreach ([1 => 'Kemarin', 7 => '7 hari terakhir', 30 => '30 hari terakhir'] as $days => $label) {
            $periods[] = [
                'label' => $label,
                'from' => $end->subDays($days)->toDateString(),
                'until' => $end->subDay()->toDateString(),
                'days' => $days,
            ];
        }

        $rows = [];

        if (DeviceResource::canViewAny()) {
            $data = DB::table('device_monitoring_checks')
                ->where('checked_at', '>=', $start)->where('checked_at', '<', $end)
                ->where('check_type', 'icmp')
                ->selectRaw("DATE(checked_at) AS day, COUNT(*) AS total,
                    SUM(CASE WHEN status = 'online' THEN 1 ELSE 0 END) AS up,
                    SUM(CASE WHEN status = 'offline' THEN 1 ELSE 0 END) AS down")
                ->groupBy(DB::raw('DATE(checked_at)'))->get();
            $rows[] = $this->row('Respons perangkat', DeviceResource::getUrl('index'),
                'Sampel ICMP, bukan jumlah perangkat atau uptime.', $data, $periods,
                function (Collection $days, array $period): array {
                    $total = (int) $days->sum('total');
                    $up = (int) $days->sum('up');
                    $down = (int) $days->sum('down');
                    return $this->sampleCell($days, $period, $up, $down, $total - $up - $down);
                });
        }

        if (NetworkSlaReport::canAccess()) {
            $data = DB::table('network_sla_daily')
                ->where('report_date', '>=', $start->toDateString())->where('report_date', '<', $end->toDateString())
                ->selectRaw('report_date AS day, SUM(up_samples) AS up, SUM(down_samples) AS down,
                    SUM(error_samples) AS error, SUM(degraded_samples) AS degraded, SUM(bad_samples) AS bad')
                ->groupBy('report_date')->get();
            $rows[] = $this->row('Kualitas layanan jaringan', NetworkSlaReport::getUrl(),
                'Rasio sampel terjangkau; error kolektor bukan downtime. Kualitas menurun/buruk dihitung terpisah.',
                $data, $periods, function (Collection $days, array $period): array {
                    $cell = $this->sampleCell($days, $period, (int) $days->sum('up'),
                        (int) $days->sum('down'), (int) $days->sum('error'));
                    if ($days->isNotEmpty()) {
                        $cell['detail'] .= '; '.number_format($days->sum('degraded') + $days->sum('bad')).' sampel kualitas menurun/buruk';
                    }
                    return $cell;
                });
        }

        if (NetworkIncidentResource::canViewAny()) {
            // An incident row is reused on reopening; event history preserves
            // the count of each opening and resolution, including reopenings.
            $data = DB::table('network_incident_events')
                ->where('created_at', '>=', $start)->where('created_at', '<', $end)
                ->whereIn('event_type', ['opened', 'reopened', 'resolved', 'resolved_manually'])
                ->selectRaw("DATE(created_at) AS day,
                    SUM(CASE WHEN event_type IN ('opened', 'reopened') THEN 1 ELSE 0 END) AS opened,
                    SUM(CASE WHEN event_type IN ('resolved', 'resolved_manually') THEN 1 ELSE 0 END) AS resolved")
                ->groupBy(DB::raw('DATE(created_at)'))->get();
            $rows[] = $this->row('Insiden jaringan', NetworkIncidentResource::getUrl('index'),
                'Jumlah kejadian dibuka (termasuk dibuka kembali) dan diselesaikan; bukan jumlah insiden unik atau bukti monitor aktif.',
                $data, $periods, fn (Collection $days): array => [
                    'value' => number_format($days->sum('opened')).' dibuka',
                    'detail' => number_format($days->sum('resolved')).' diselesaikan; berdasarkan kejadian tercatat',
                ]);
        }

        if (FingerprintCenter::canAccess()) {
            $data = DB::table('fingerprint_fleet_items')
                ->where('created_at', '>=', $start)->where('created_at', '<', $end)
                ->selectRaw("DATE(created_at) AS day, COUNT(*) AS total,
                    SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success,
                    SUM(CASE WHEN status IN ('failed', 'timeout', 'uncertain') THEN 1 ELSE 0 END) AS problem")
                ->groupBy(DB::raw('DATE(created_at)'))->get();
            $rows[] = $this->row('Operasi fingerprint', FingerprintCenter::getUrl(),
                'Operasi fleet dibuat pada periode tersebut, berdasarkan status terakhir saat laporan dibuka. Bukan jumlah mesin atau absensi.',
                $data, $periods, function (Collection $days): array {
                    $total = (int) $days->sum('total');
                    if ($total === 0) {
                        return ['value' => 'Belum ada operasi', 'detail' => 'Tidak ada catatan operasi fleet'];
                    }
                    $success = (int) $days->sum('success');
                    $problem = (int) $days->sum('problem');
                    return [
                        'value' => number_format($success).' berhasil',
                        'detail' => number_format($problem).' gagal/tidak pasti; '.number_format($total - $success - $problem).' lainnya (termasuk antrean atau dilewati)',
                    ];
                });
        }

        return ['periods' => $periods, 'rows' => $rows];
    }

    private function row(string $label, string $url, string $note, Collection $data, array $periods, callable $summarize): array
    {
        $cells = [];
        foreach ($periods as $period) {
            $days = $data->filter(fn ($row) => $row->day >= $period['from'] && $row->day <= $period['until']);
            $cells[] = $summarize($days, $period);
        }

        return compact('label', 'url', 'note', 'cells');
    }

    private function sampleCell(Collection $days, array $period, int $up, int $down, int $error): array
    {
        $available = ObservedAvailability::percent($up, $down);

        return [
            'value' => $available === null ? 'Belum terukur' : number_format($available, 2, ',', '.').'% terjangkau',
            'detail' => number_format($up + $down).' sampel up/down; '.number_format($down).' tidak terjangkau; '
                .number_format($error).' hasil lain/error; '.$days->count().'/'.$period['days'].' hari memiliki data',
        ];
    }
}
