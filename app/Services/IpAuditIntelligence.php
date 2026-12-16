<?php

namespace App\Services;

use App\Models\IpAuditResult;
use App\Models\IpAuditRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class IpAuditIntelligence
{
    public const CHANGES = [
        'new_reply' => 'Baru merespons',
        'lost_reply' => 'Tidak lagi merespons',
        'unchanged' => 'Respons tetap',
        'unknown' => 'Tidak dapat dibandingkan',
    ];

    public function comparable(IpAuditRun $run, IpAuditRun $baseline): bool
    {
        return $run->status === 'completed' && $baseline->status === 'completed'
            && $baseline->id < $run->id && $run->total === $baseline->total
            && filled($run->probe_host) && $run->probe_host !== 'unknown'
            && $run->probe_host === $baseline->probe_host
            && $this->scope($run) === $this->scope($baseline);
    }

    private function scope(IpAuditRun $run): array
    {
        $scope = collect($run->scope ?? [])->map(fn ($s) => [
            (int) $s['id'], $s['cidr'], $s['first'], $s['last'],
        ])->sortBy(fn ($s) => $s[0])->values()->all();
        return $scope;
    }

    public function baselines(IpAuditRun $run): array
    {
        if ($run->status !== 'completed') {
            return [];
        }
        return IpAuditRun::query()->where('status', 'completed')->where('id', '<', $run->id)
            ->where('total', $run->total)->where('probe_host', $run->probe_host)
            ->latest('id')->limit(100)->get()->filter(fn ($candidate) => $this->comparable($run, $candidate))
            ->mapWithKeys(fn ($candidate) => [$candidate->id => '#'.$candidate->id.' - '.$candidate->finished_at])->all();
    }

    public function baseline(IpAuditRun $run, ?int $id): ?IpAuditRun
    {
        $baseline = $id ? IpAuditRun::find($id) : null;
        return $baseline && $this->comparable($run, $baseline) ? $baseline : null;
    }

    public function results(IpAuditRun $run, ?IpAuditRun $baseline = null): Builder
    {
        $query = IpAuditResult::query()->where('ip_audit_run_id', $run->id);
        if (! $baseline || ! $this->comparable($run, $baseline)) {
            return $query;
        }
        // Join immutable audit rows, not live inventory. Missing or invalid ping
        // observations are explicitly unknown, not evidence of disappearance.
        $valid = "b.ping_status IN ('reply','no_reply') AND c.ping_status IN ('reply','no_reply')";
        $changed = "(c.device_count <> b.device_count OR COALESCE(c.device_names,'') <> COALESCE(b.device_names,'') OR COALESCE(c.interfaces,'') <> COALESCE(b.interfaces,''))";
        $rows = DB::table('ip_audit_results as c')
            ->leftJoin('ip_audit_results as b', function ($join) use ($baseline) {
                $join->on('b.network_id', '=', 'c.network_id')->on('b.ip_numeric', '=', 'c.ip_numeric')
                    ->on('b.segment', '=', 'c.segment')->where('b.ip_audit_run_id', '=', $baseline->id);
            })->where('c.ip_audit_run_id', $run->id)->select('c.*')
            ->selectRaw('b.ping_status as previous_ping, b.device_names as previous_device, b.interfaces as previous_interfaces')
            ->selectRaw("CASE WHEN NOT ($valid) OR b.id IS NULL THEN 'unknown'
                WHEN b.ping_status = 'no_reply' AND c.ping_status = 'reply' THEN 'new_reply'
                WHEN b.ping_status = 'reply' AND c.ping_status = 'no_reply' THEN 'lost_reply'
                ELSE 'unchanged' END as reachability_change")
            ->selectRaw("CASE WHEN b.id IS NULL OR NOT ($valid) THEN NULL WHEN $changed THEN 1 ELSE 0 END as assignment_change");
        return IpAuditResult::query()->fromSub($rows, 'ip_audit_results');
    }

    public function changes(IpAuditRun $run, IpAuditRun $baseline): array
    {
        if (! $this->comparable($run, $baseline)) {
            throw new \InvalidArgumentException('Audit pembanding tidak sesuai.');
        }
        $groups = $this->results($run, $baseline)->toBase()
            ->selectRaw('reachability_change, COUNT(*) as total, SUM(CASE WHEN assignment_change = 1 THEN 1 ELSE 0 END) as assignments')
            ->groupBy('reachability_change')->get();
        $counts = $groups->pluck('total', 'reachability_change')->map(fn ($n) => (int) $n)->all();
        return array_replace(array_fill_keys(array_keys(self::CHANGES), 0), $counts, [
            'assignment' => (int) $groups->sum('assignments'),
        ]);
    }

    public function capacity(IpAuditRun $run): array
    {
        if ($run->status !== 'completed') {
            return [];
        }
        $groups = $run->results()->toBase()->selectRaw("network_id, segment, COUNT(*) as total,
            SUM(CASE WHEN device_count > 0 THEN 1 ELSE 0 END) as assigned,
            SUM(CASE WHEN device_count = 0 AND ping_status = 'reply' THEN 1 ELSE 0 END) as active_unassigned,
            SUM(CASE WHEN device_count = 0 AND ping_status = 'no_reply' THEN 1 ELSE 0 END) as candidate,
            SUM(CASE WHEN device_count = 0 AND ping_status NOT IN ('reply','no_reply') THEN 1 ELSE 0 END) as unverified,
            SUM(CASE WHEN ping_status NOT IN ('reply','no_reply') THEN 1 ELSE 0 END) as unchecked")
            ->groupBy('network_id', 'segment')->get()->keyBy(fn ($row) => $row->network_id.'|'.$row->segment);
        $summary = [];
        foreach ($run->scope ?? [] as $scope) {
            // A single-host audit is not a measurement of subnet capacity.
            if ($run->scope_type === 'ip') {
                continue;
            }
            $row = $groups->get($scope['id'].'|'.$scope['cidr']);
            $total = (int) sprintf('%u', ip2long($scope['last'])) - (int) sprintf('%u', ip2long($scope['first'])) + 1;
            if (! $row || (int) $row->total !== $total || $total < 1) {
                continue;
            }
            $summary[] = [
                'segment' => $scope['cidr'], 'total' => $total, 'assigned' => (int) $row->assigned,
                'active_unassigned' => (int) $row->active_unassigned, 'candidate' => (int) $row->candidate,
                'unverified' => (int) $row->unverified, 'unchecked' => (int) $row->unchecked,
                'usage' => round(100 * ($row->assigned + $row->active_unassigned) / $total, 1),
            ];
        }
        return $summary;
    }
}
