<?php

namespace App\Jobs;

use App\Models\CctvOperation;
use App\Models\Device;
use App\Models\User;
use App\Services\CctvFleetService;
use App\Services\CctvIsapi;
use App\Services\ServerClockHealth;
use App\Support\CctvDevice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ProcessCctvOperation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 50;
    public bool $failOnTimeout = true;

    public function __construct(public int $itemId) {}

    public function handle(CctvFleetService $fleet, CctvIsapi $isapi): void
    {
        $item = CctvOperation::find($this->itemId);
        if (! $item || $item->status !== 'queued' || $item->available_at->isFuture()) {
            return;
        }
        if ($item->available_at->lt(now()->subHour())) {
            $item->update(['status'=>'skipped','message'=>'Antrean kedaluwarsa.','finished_at'=>now()]);
            return;
        }
        if (! CctvOperation::query()->whereKey($item->id)->where('status','queued')
            ->update(['status'=>'running','started_at'=>now()])) {
            return;
        }
        try {
            $device = Device::find($item->device_id);
            $actor = $item->requested_by ? User::find($item->requested_by) : null;
            $scheduled = $item->source === 'scheduled';
            if (! $device || ! isset(CctvFleetService::OPERATIONS[$item->operation])
                || ! in_array($item->source,['manual','scheduled'],true)
                || ($scheduled ? (! config('cmdb.cctv.health_enabled') || ! in_array($item->operation,['check','recorder'],true) || $item->requested_by !== null)
                    : ! ($item->operation==='recorder' ? CctvDevice::canManageRecorder($device,$actor) : CctvDevice::canManage($device,$actor)))
                || $device->cctvProfile?->revision !== $item->target_revision
                || CctvDevice::inventoryAddress($device) !== $item->target_ip
                || ! $fleet->eligible($device,$item->operation,$item->source)) {
                $this->finish('skipped','Izin, endpoint, atau kondisi perangkat berubah.');
                return;
            }
            if ($item->operation === 'reboot' && ! Cache::add('cctv:fleet:reboot-spacing',true,now()->addSeconds(20))) {
                $this->finish('skipped','Jeda reboot armada belum terpenuhi; jadwalkan ulang secara manual.');
                return;
            }
            if ($item->operation === 'recorder') {
                $isapi->inspectRecorder($device,$actor,$scheduled);
            } elseif ($scheduled) {
                $isapi->inspectForMonitoring($device);
            } elseif (in_array($item->operation,['check','details'],true)) {
                $isapi->inspect($device,$actor,$item->operation === 'details',true);
            } else {
                if ($item->operation === 'clock') {
                    app(ServerClockHealth::class)->assertSynchronized();
                }
                $isapi->operate($device,$actor,['operation'=>$item->operation,'confirm'=>true]);
            }
            $fresh = $device->fresh();
            if (! $fresh || $fresh->cctvProfile?->revision !== $item->target_revision
                || CctvDevice::inventoryAddress($fresh) !== $item->target_ip) {
                $this->finish('uncertain','Konfigurasi berubah selama operasi; periksa ulang.');
                return;
            }
            $write = in_array($item->operation,['clock','reboot'],true);
            $this->finish($write ? 'sent' : 'success', $write
                ? 'Perintah diterima; periksa ulang kondisi kamera.'
                : (in_array($item->operation,['details','recorder'],true) ? 'Pemeriksaan selesai; kemampuan yang tidak tersedia ada di ringkasan.' : 'Pemeriksaan ISAPI selesai.'));
        } catch (Throwable $e) {
            $write = in_array($item->operation,['clock','reboot'],true);
            // A timed-out write may already have reached the camera; never retry automatically.
            if ($e instanceof \App\Support\ServerClockUntrusted) {
                $this->finish('skipped','Jam server belum terverifikasi; sinkronisasi tidak dikirim.');
                return;
            }
            $this->finish($write ? 'uncertain' : 'failed','Operasi tidak terkonfirmasi; periksa koneksi, izin dan ringkasan ISAPI.');
        }
    }

    private function finish(string $status, string $message): void
    {
        CctvOperation::query()->whereKey($this->itemId)->where('status','running')
            ->update(['status'=>$status,'message'=>$message,'finished_at'=>now()]);
    }

    public function failed(?Throwable $exception): void
    {
        $this->finish('uncertain','Worker gagal; periksa kondisi perangkat sebelum mengulangi.');
    }
}
