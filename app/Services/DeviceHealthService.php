<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Database\Eloquent\Builder;

class DeviceHealthService
{
    public function status(Device $device): string
    {
        if (! $device->monitoring_enabled) {
            return 'disabled';
        }

        $interfaceIpId = null;

        if ($device->relationLoaded('managementInterface')) {
            $interfaceIpId = $device->managementInterface?->ip_address_id;
        } elseif ($device->exists) {
            $interfaceIpId = $device->managementInterface()->value('ip_address_id');
        }

        $hasManagementIp = (bool) $device->ip_address_id || (bool) $interfaceIpId;

        if (! $hasManagementIp || ! $device->last_checked_at) {
            return 'unknown';
        }

        $staleMinutes = max(1, (int) config('cmdb.monitoring.stale_minutes', 15));

        if ($device->last_checked_at->lt(now()->subMinutes($staleMinutes))) {
            return 'stale';
        }

        return in_array($device->monitoring_status, ['online', 'offline'], true)
            ? $device->monitoring_status
            : 'unknown';
    }

    public static function staleQuery(Builder $query): Builder
    {
        return $query->where('monitoring_enabled', true)
            ->where(fn (Builder $q) => $q->whereNotNull('ip_address_id')
                ->orWhereHas('managementInterface', fn (Builder $i) => $i->whereNotNull('ip_address_id')))
            ->where('last_checked_at', '<', now()->subMinutes(max(1, (int) config('cmdb.monitoring.stale_minutes', 15))));
    }

    public function label(string $status): string
    {
        return match ($status) {
            'online' => 'Online',
            'offline' => 'Offline',
            'stale' => 'Stale',
            'disabled' => 'Nonaktif',
            default => 'Tidak diketahui',
        };
    }
}
