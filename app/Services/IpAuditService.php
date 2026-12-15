<?php

namespace App\Services;

use App\Jobs\RunIpAudit;
use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\IpAddress;
use App\Models\IpAuditRun;
use App\Models\Network;
use App\Models\User;
use App\Support\Ipv4Cidr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IpAuditService
{
    public static function canView(?User $user): bool
    {
        return $user && $user->is_active !== false && $user->can('view_any_network')
            && $user->can('view_any_ip::address') && $user->can('view_any_device');
    }

    public static function canScan(?User $user): bool
    {
        return self::canView($user) && $user->can('update_network') && $user->can('update_ip::address');
    }

    public function start(?int $networkId = null, ?string $ip = null, ?string $requestedBy = null): IpAuditRun
    {
        if ($ip !== null && $networkId === null) {
            throw ValidationException::withMessages(['ip' => 'Pilih segmen untuk audit satu IP.']);
        }
        return Cache::lock('dokumentasi:ip-audit:start', 30)->block(5, function () use ($networkId, $ip, $requestedBy) {
            if (IpAuditRun::query()->whereIn('status', IpAuditRun::ACTIVE)->exists()) {
                throw ValidationException::withMessages(['audit' => 'Masih ada audit aktif. Tunggu hasil atau periksa worker audit.']);
            }
            $networks = Network::query()->when($networkId !== null, fn ($q) => $q->whereKey($networkId))->orderBy('id')->get();
            if ($networks->isEmpty()) {
                throw ValidationException::withMessages(['network_id' => 'Tidak ada segmen terdaftar.']);
            }
            $scope = [];
            $total = 0;
            foreach ($networks as $network) {
                $prefix = (int) $network->netmask_original;
                if ($prefix < 16 || $prefix > 30) {
                    throw ValidationException::withMessages(['network_id' => 'CIDR jaringan #'.$network->id.' tidak valid untuk audit.']);
                }
                $cidr = Ipv4Cidr::from($network->address, $prefix);
                if ($ip !== null && (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ! $cidr->contains($ip))) {
                    throw ValidationException::withMessages(['ip' => 'IP harus berupa host IPv4 dalam segmen terpilih.']);
                }
                $scope[] = ['id' => $network->id, 'cidr' => $cidr->network.'/'.$prefix,
                    'first' => $ip ?? $cidr->hostMin, 'last' => $ip ?? $cidr->hostMax];
                $total += $ip === null ? $cidr->hostCount : 1;
            }
            $run = IpAuditRun::create(['scope_type' => $ip !== null ? 'ip' : ($networkId === null ? 'all' : 'segment'),
                'scope' => $scope, 'total' => $total, 'status' => 'queued', 'requested_by' => $requestedBy ?? 'Artisan / Scheduler']);
            try {
                RunIpAudit::dispatch($run->id)->onConnection('ip-audit')->onQueue('ip-audit');
            } catch (\Throwable $e) {
                $run->update(['status' => 'failed', 'finished_at' => now(), 'message' => 'Tidak dapat mengantrekan audit.']);
                throw $e;
            }
            return $run;
        });
    }

    // Enumerate CIDR hosts, including any missing legacy IP pool entries. Never
    // create or modify inventory, booked state or routine monitoring checks.
    public function prepare(IpAuditRun $run): bool
    {
        // The cursor is the number of committed snapshot rows. Each chunk is
        // inserted atomically; a retry resumes without skipping any addresses.
        $remaining = $run->results()->count();
        $budget = 4000;
        foreach ($run->scope as $segment) {
            $first = (int) sprintf('%u', ip2long($segment['first']));
            $last = (int) sprintf('%u', ip2long($segment['last']));
            $length = $last - $first + 1;
            if ($remaining >= $length) {
                $remaining -= $length;
                continue;
            }
            $first += $remaining;
            $remaining = 0;
            for ($start = $first; $start <= $last; $start += 500) {
                if ($budget <= 0 || ! $run->fresh() || $run->fresh()->status !== 'queued') {
                    return false;
                }
                $ips = array_map('long2ip', range($start, min($last, $start + 499)));
                $budget -= count($ips);

                $pool = IpAddress::query()->where('network_id', $segment['id'])->whereIn('nama', $ips)->get(['id', 'nama'])->keyBy('nama');
                $ids = $pool->pluck('id')->all();
                $owners = [];
                foreach (Device::query()->whereIn('ip_address_id', $ids)->with(['type:id,nama', 'ruangan:id,nama'])->get() as $device) {
                    $owners[$device->ip_address_id][$device->id]['device'] = $device;
                }
                foreach (DeviceInterface::query()->whereIn('ip_address_id', $ids)->with(['device.type:id,nama', 'device.ruangan:id,nama'])->get() as $interface) {
                    if ($interface->device) {
                        $owners[$interface->ip_address_id][$interface->device_id]['device'] = $interface->device;
                        $owners[$interface->ip_address_id][$interface->device_id]['interfaces'][] = $interface->name;
                    }
                }
                $rows = [];
                foreach ($ips as $ip) {
                    $ipId = $pool->get($ip)?->id;
                    $matched = collect($owners[$ipId] ?? []);
                    $devices = $matched->pluck('device')->filter();
                    $rows[] = ['ip_audit_run_id' => $run->id, 'network_id' => $segment['id'], 'segment' => $segment['cidr'],
                        'ip_address_id' => $ipId, 'ip' => $ip, 'ip_numeric' => (int) sprintf('%u', ip2long($ip)),
                        'device_count' => $devices->count(),
                        'device_names' => $devices->pluck('nama')->implode(' | '),
                        'device_types' => $devices->pluck('type.nama')->filter()->unique()->implode(' | '),
                        'locations' => $devices->pluck('ruangan.nama')->filter()->unique()->implode(' | '),
                        'interfaces' => $matched->pluck('interfaces')->filter()->flatten()->unique()->implode(' | '),
                        'ping_status' => 'pending', 'classification' => 'pending'];
                }
                // Avoid SQLite parameter limit; commit the whole chunk or none.
                DB::transaction(function () use ($rows): void {
                    foreach (array_chunk($rows, 50) as $chunk) {
                        DB::table('ip_audit_results')->insert($chunk);
                    }
                });
            }
        }
        if ($run->results()->count() !== (int) $run->total) {
            throw new \RuntimeException('Snapshot audit belum lengkap.');
        }
        return true;
    }

    public function prune(): void
    {
        IpAuditRun::query()->whereNotIn('status', IpAuditRun::ACTIVE)
            ->where('finished_at', '<', now()->subDays(max(7, (int) config('ip_audit.retention_days', 90))))
            ->orderBy('id')->limit(10)->get()->each(fn ($run) => $run->delete());
    }

    public function cancel(IpAuditRun $run): void
    {
        IpAuditRun::query()->whereKey($run->id)->whereIn('status', IpAuditRun::ACTIVE)
            ->update(['status' => 'cancelled', 'finished_at' => now(), 'message' => 'Dibatalkan oleh operator; proses batch aktif akan berhenti setelah selesai.']);
    }

    public function schedule(): void
    {
        if (! config('ip_audit.scheduled')) {
            return;
        }
        if (! IpAuditRun::query()->whereIn('status', IpAuditRun::ACTIVE)->exists() && Network::query()->exists()) {
            $this->start(requestedBy: 'Scheduler');
        }
    }
}
