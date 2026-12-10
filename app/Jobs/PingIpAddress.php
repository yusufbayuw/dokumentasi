<?php

namespace App\Jobs;

use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\IpAddress;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class PingIpAddress implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public static function targets(?Builder $devices = null): Collection
    {
        $devices = ($devices ?? Device::query())->where('monitoring_enabled', true);
        $assignedIpIds = (clone $devices)->whereNotNull('ip_address_id')->pluck('ip_address_id')
            ->merge(DeviceInterface::query()->where('is_management', true)->whereNotNull('ip_address_id')
                ->whereIn('device_id', (clone $devices)->select('devices.id'))
                ->pluck('ip_address_id'))
            ->filter()->unique();

        return IpAddress::query()->whereIn('id', $assignedIpIds)->orderBy('id')->get(['id', 'nama']);
    }

    public function handle(): void
    {
        foreach (self::targets() as $ipAddress) {
            SinglePingIpAddress::dispatch($ipAddress->nama, $ipAddress->id)->onQueue('monitoring');
        }
    }
}
