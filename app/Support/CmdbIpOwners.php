<?php

namespace App\Support;

use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\IpAddress;

final class CmdbIpOwners
{
    /** Include both legacy IP assignments and all interfaces, deduplicated by device. */
    public static function owners(array $ips): array
    {
        if ($ips === []) {
            return [];
        }
        $owners = [];
        $addresses = IpAddress::query()->whereIn('nama', $ips)->pluck('nama', 'id');
        foreach (array_chunk($addresses->keys()->all(), 250) as $ids) {
            foreach (Device::query()->whereIn('ip_address_id', $ids)->with('type:id,nama,kode')
                ->get(['id','nama','type_device_id','ip_address_id']) as $device) {
                $owners[$addresses[$device->ip_address_id]][$device->id] = $device;
            }
            foreach (DeviceInterface::query()->whereIn('ip_address_id', $ids)
                ->with(['device:id,nama,type_device_id','device.type:id,nama,kode'])
                ->get(['id','device_id','ip_address_id']) as $interface) {
                if ($interface->device) {
                    $owners[$addresses[$interface->ip_address_id]][$interface->device_id] = $interface->device;
                }
            }
        }

        return $owners;
    }
}
