<?php

namespace App\Services;

use App\Jobs\ProcessCctvOperation;
use App\Models\CctvOperation;
use App\Models\Device;
use App\Models\User;
use App\Support\CctvDevice;
use App\Support\CctvHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CctvFleetService
{
    public const OPERATIONS = ['check'=>'Periksa ISAPI', 'details'=>'Refresh detail', 'clock'=>'Sinkronkan waktu', 'reboot'=>'Reboot','recorder'=>'Periksa NVR'];
    public const STATUSES = ['queued'=>'Antrean', 'running'=>'Diproses', 'success'=>'Selesai', 'sent'=>'Diterima kamera',
        'failed'=>'Gagal', 'skipped'=>'Dilewati', 'uncertain'=>'Perlu verifikasi'];
    public const ACTIVE = ['queued','running'];

    public static function asyncAvailable(): bool
    {
        $driver = config('queue.connections.'.config('queue.default').'.driver');
        return is_string($driver) && ! in_array($driver, ['sync','null'], true);
    }

    public function start(string $operation, User $actor, ?array $ids = null): array
    {
        abort_unless(CctvDevice::canAccess($actor), 403);
        if (! isset(self::OPERATIONS[$operation]) || ! self::asyncAvailable()) {
            throw ValidationException::withMessages(['operation'=>'Operasi tidak tersedia; aktifkan antrean asynchronous.']);
        }
        $write = in_array($operation, ['clock','reboot'], true);
        if ($write && $ids === null) {
            throw ValidationException::withMessages(['operation'=>'Pilih kamera secara eksplisit untuk operasi tulis.']);
        }
        $query = ($operation === 'recorder' ? CctvDevice::recorderQuery() : CctvDevice::query())->whereHas('cctvProfile', fn ($q) => $q->where('enabled', true));
        if ($ids !== null) {
            $query->whereIn('id', array_unique(array_map('intval', $ids)));
        }
        $devices = $query->orderBy('id')->get();
        $limit = $operation === 'reboot' ? 16 : ($operation === 'clock' ? 50 : 200);
        if ($devices->count() > $limit) {
            throw ValidationException::withMessages(['operation'=>"Maksimum {$limit} kamera per operasi. Gunakan pilihan tabel."]);
        }
        return $this->enqueue($operation, $actor, $devices, 'manual');
    }

    public function eligible(Device $device, string $operation, string $source): bool
    {
        $p = $device->cctvProfile;
        $ip = CctvDevice::inventoryAddress($device);
        if (! ($operation === 'recorder' ? CctvDevice::isRecorder($device) : CctvDevice::supported($device)) || ! $p?->enabled || ! CctvDevice::allowsAddress($ip)
            || ! in_array($p->scheme, ['http','https'], true) || $p->port < 1 || $p->port > 65535) {
            return false;
        }
        try {
            $credential = CctvDevice::credential($device);
        } catch (Throwable) {
            return false;
        }
        if ($source === 'scheduled' || in_array($operation, ['clock','reboot'], true)) {
            if ($p->state !== 'connected' || ! $p->checked_at || $p->checked_at->isFuture()
                || ($credential->rotated_at && $credential->rotated_at->gt($p->checked_at))
                || app(DeviceHealthService::class)->status($device) !== 'online') {
                return false;
            }
            if ($source !== 'scheduled' && CctvHealth::isapi($device) !== 'connected') {
                return false;
            }
        }

        // A duplicate endpoint is not safe for fleet operations (especially reboot).
        return ! CctvDevice::managedQuery()->where('devices.id', '!=', $device->id)
            ->where(function ($q) use ($ip): void {
                $q->whereHas('ip', fn ($i) => $i->where('nama',$ip))
                    ->orWhere(fn ($d) => $d->whereDoesntHave('ip')
                        ->whereHas('managementInterface.ipAddress', fn ($i) => $i->where('nama',$ip)));
            })->exists();
    }

    private function enqueue(string $operation, ?User $actor, iterable $devices, string $source): array
    {
        $batch = (string) Str::uuid();
        $queued = $skipped = 0;
        foreach ($devices as $device) {
            try {
                $item = DB::transaction(function () use ($device, $operation, $actor, $source, $batch, $queued) {
                    $fresh = Device::query()->lockForUpdate()->find($device->id);
                    if (! $fresh || ! $this->eligible($fresh,$operation,$source)
                        || CctvOperation::query()->where('device_id',$fresh->id)->whereIn('status',self::ACTIVE)->exists()) {
                        return null;
                    }
                    if ($operation === 'reboot' && CctvOperation::query()->where('device_id',$fresh->id)->where('operation','reboot')
                        ->where('created_at','>=',now()->subMinutes(30))->exists()) {
                        return null;
                    }
                    return CctvOperation::create([
                        'batch_id'=>$batch, 'device_id'=>$fresh->id, 'requested_by'=>$actor?->id,
                        'device_name'=>$fresh->nama, 'operation'=>$operation, 'source'=>$source, 'status'=>'queued',
                        'target_ip'=>CctvDevice::address($fresh), 'target_revision'=>$fresh->cctvProfile->revision,
                        'available_at'=>now()->addSeconds($operation === 'reboot' ? $queued * 20 : 0),
                    ]);
                });
                if (! $item) {
                    $skipped++;
                    continue;
                }
                try {
                    ProcessCctvOperation::dispatch($item->id)->onQueue('default')->delay($item->available_at);
                    $queued++;
                } catch (Throwable) {
                    $item->update(['status'=>'failed','message'=>'Antrean tidak dapat dikirim. Periksa worker.','finished_at'=>now()]);
                    $skipped++;
                }
            } catch (Throwable) {
                $skipped++;
            }
        }
        return ['batch'=>$batch,'queued'=>$queued,'skipped'=>$skipped];
    }

    public function tick(): void
    {
        if (! Schema::hasTable('cctv_operations')) {
            return;
        }
        // Never resend an interrupted reboot or clock write.
        CctvOperation::query()->where('status','queued')->where('available_at','<',now()->subHour())
            ->update(['status'=>'skipped','message'=>'Antrean kedaluwarsa; periksa worker.','finished_at'=>now()]);
        CctvOperation::query()->where('status','running')->where('started_at','<',now()->subMinutes(2))
            ->update(['status'=>'uncertain','message'=>'Worker terputus; periksa hasil sebelum mengulangi.','finished_at'=>now()]);

        if (! config('cmdb.cctv.health_enabled') || ! self::asyncAvailable()) {
            return;
        }
        $interval = max(30, (int) config('cmdb.cctv.health_interval_minutes',120));
        $max = max(1, min(10,(int) config('cmdb.cctv.health_max_per_cycle',5)));
        $devices = CctvDevice::managedQuery()
            ->whereHas('cctvProfile', fn ($q) => $q->where('enabled',true)->where('state','connected')
                ->whereNotNull('checked_at')->where('checked_at','<=',now()->subMinutes($interval)))
            ->where('monitoring_enabled',true)->where('monitoring_status','online')
            ->where('last_checked_at','>=',now()->subMinutes(max(1,(int) config('cmdb.monitoring.stale_minutes',15))))
            ->whereNotIn('devices.id', CctvOperation::query()->whereIn('status',self::ACTIVE)->whereNotNull('device_id')->select('device_id'))
            // A local queue/worker failure must not cause repeated dispatch on every tick.
            ->whereNotIn('devices.id', CctvOperation::query()->where('source','scheduled')->where('created_at','>=',now()->subMinutes($interval))
                ->whereNotNull('device_id')->select('device_id'))
            ->orderBy('devices.id')->get()->lazy()
            ->filter(fn (Device $d) => $this->eligible($d,CctvDevice::isRecorder($d)?'recorder':'check','scheduled'))
            ->take($max)->collect();
        $this->enqueue('check',null,$devices->reject(CctvDevice::isRecorder(...)),'scheduled');
        $this->enqueue('recorder',null,$devices->filter(CctvDevice::isRecorder(...)),'scheduled');
    }

    public function prune(): void
    {
        if (! Schema::hasTable('cctv_operations')) {
            return;
        }
        CctvOperation::query()->whereNotIn('status',self::ACTIVE)->where('finished_at','<',now()->subDays(7))
            ->where('source','scheduled')->delete();
        CctvOperation::query()->whereNotIn('status',self::ACTIVE)->where('finished_at','<',now()->subDays(
            max(7,(int) config('cmdb.monitoring.history_retention_days',90))))->delete();
    }
}
