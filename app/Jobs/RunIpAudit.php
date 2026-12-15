<?php

namespace App\Jobs;

use App\Models\IpAuditResult;
use App\Models\IpAuditRun;
use App\Models\Network;
use App\NetworkMonitoring\TargetGuard;
use App\Services\IpAuditProbe;
use App\Services\IpAuditService;
use App\Support\Ipv4Cidr;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class RunIpAudit implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 180;
    public bool $failOnTimeout = true;

    public function __construct(public int $runId) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('ip-audit-worker'))->releaseAfter(10)->expireAfter(210)];
    }

    public function handle(IpAuditService $service, IpAuditProbe $probe, TargetGuard $guard): void
    {
        $run = IpAuditRun::find($this->runId);
        if (! $run || ! in_array($run->status, IpAuditRun::ACTIVE, true)) {
            return;
        }
        if ($run->status === 'queued') {
            if (! $service->prepare($run)) {
                if ($run->fresh()?->status === 'queued') {
                    $run->touch();
                    self::dispatch($run->id)->onConnection('ip-audit')->onQueue('ip-audit');
                }
                return;
            }
            IpAuditRun::query()->whereKey($run->id)->where('status', 'queued')
                ->update(['status' => 'running', 'started_at' => now(), 'probe_host' => gethostname() ?: 'unknown']);
            $run->refresh();
            if ($run->status !== 'running') {
                return;
            }
        }
        if ($run->probe_host !== (gethostname() ?: 'unknown')) {
            throw new \RuntimeException('Worker audit berpindah host; hasil tidak dapat dibandingkan.');
        }

        $rows = $run->results()->where('ping_status', 'pending')->orderBy('id')->limit(96)->get();
        $networks = Network::query()->whereIn('id', $rows->pluck('network_id')->unique())->get()->keyBy('id');
        $allowed = [];
        $outcomes = [];
        foreach ($rows as $row) {
            $network = $networks->get($row->network_id);
            try {
                $cidr = $network ? Ipv4Cidr::from($network->address, (int) $network->netmask_original) : null;
                $valid = $cidr && $cidr->network.'/'.$cidr->prefix === $row->segment && $cidr->contains($row->ip);
            } catch (\InvalidArgumentException) {
                $valid = false;
            }
            if (! $valid) {
                $outcomes[$row->id] = ['status' => 'error', 'latency' => null, 'message' => 'Segmen berubah atau dihapus setelah snapshot.'];
            } elseif (! $guard->allowedIp($row->ip)) {
                $outcomes[$row->id] = ['status' => 'not_allowed', 'latency' => null, 'message' => 'CIDR belum diizinkan pada konfigurasi monitoring.'];
            } else {
                $allowed[$row->id] = $row->ip;
            }
        }
        $replies = $probe->probe(array_values(array_unique($allowed)));
        foreach ($allowed as $id => $ip) {
            if (isset($replies[$ip])) {
                $outcomes[$id] = $replies[$ip];
            }
        }
        if ($run->fresh()?->status !== 'running') {
            return;
        }
        DB::transaction(function () use ($rows, $outcomes): void {
            foreach ($rows as $row) {
                $outcome = $outcomes[$row->id] ?? ['status' => 'error', 'latency' => null, 'message' => 'Hasil probe tidak tersedia.'];
                $row->update(['ping_status' => $outcome['status'], 'classification' => IpAuditResult::classify($outcome['status'], $row->device_count),
                    'latency_ms' => $outcome['latency'], 'message' => $outcome['message'], 'checked_at' => now()]);
            }
        });

        if ($run->fresh()?->status !== 'running') {
            return;
        }
        if ($run->results()->where('ping_status', 'pending')->exists()) {
            $run->touch();
            self::dispatch($run->id)->onConnection('ip-audit')->onQueue('ip-audit');
        } else {
            IpAuditRun::query()->whereKey($run->id)->where('status', 'running')->update(['status' => 'completed', 'finished_at' => now()]);
        }
    }

    public function failed(?\Throwable $e): void
    {
        IpAuditRun::query()->whereKey($this->runId)->whereIn('status', IpAuditRun::ACTIVE)
            ->update(['status' => 'failed', 'finished_at' => now(), 'message' => 'Audit terhenti. Periksa log worker; hasil parsial tetap tersimpan.']);
    }
}
