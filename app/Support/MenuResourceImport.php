<?php

namespace App\Support;

use App\Filament\Resources as R;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Explicit create schemas for menus which did not previously have an importer. */
final class MenuResourceImport
{
    private static function rules(string $resource): array
    {
        $name = 'required|string|max:255';
        $text = 'nullable|string|max:255';
        $note = 'nullable|string|max:4096';
        $date = 'nullable|date_format:Y-m-d H:i:s';
        return match ($resource) {
            R\NetworkResource::class => [
                'address'=>'required|ipv4', 'netmask_original'=>'required|integer|min:16|max:30',
            ],
            R\DeviceConnectionResource::class => [
                'source_device_id'=>'required|integer|exists:devices,id|different:target_device_id',
                'target_device_id'=>'required|integer|exists:devices,id|different:source_device_id',
                'source_interface_id'=>'nullable|integer|exists:device_interfaces,id',
                'target_interface_id'=>'nullable|integer|exists:device_interfaces,id',
                'connection_type'=>'required|in:ethernet,fiber,wireless,vpn,logical,other',
                'source_port'=>$text, 'target_port'=>$text, 'speed'=>$text, 'vlan'=>$text,
                'status'=>'required|in:active,degraded,disabled', 'is_primary'=>'required|boolean',
                'label'=>$text, 'description'=>$note,
            ],
            R\DeviceMaintenanceResource::class => [
                'device_id'=>'required|integer|exists:devices,id',
                'maintenance_type'=>'required|in:inspection,preventive,corrective,upgrade,replacement,other',
                'status'=>'required|in:planned,in_progress,completed,cancelled',
                'performed_at'=>'required|date_format:Y-m-d H:i:s',
                'next_due_at'=>$date.'|after_or_equal:performed_at',
                'performed_by'=>$text,'vendor'=>$text,'cost'=>'nullable|numeric|min:0|max:9999999999',
                'description'=>$note, 'result'=>'required_if:status,completed|nullable|string|max:4096',
            ],
            R\NacNetworkResource::class => ['name'=>$name,'ssid'=>$name.'|unique:nac_networks,ssid'],
            R\NacAccessPolicyResource::class => [
                'nac_network_id'=>'required|integer|exists:nac_networks,id','name'=>$name,
                'role_name'=>['nullable','string','max:255',Rule::exists('roles','name')],
                'vlan_id'=>'required|integer|min:1|max:4094','priority'=>'required|integer|min:0|max:2147483647',
            ],
            R\NacClientResource::class => [
                'user_id'=>'required|integer|exists:users,id','cmdb_device_id'=>'nullable|integer|exists:devices,id',
                'label'=>$name,'platform'=>$text,
            ],
            R\NacCertificateResource::class => [
                'nac_client_id'=>['required','integer',Rule::exists('nac_clients','id')->where('status','pending')],
                'issuer'=>'required|string|max:512','serial_number'=>'required|string|max:128',
                'valid_from'=>'required|date_format:Y-m-d H:i:s','valid_until'=>'required|date_format:Y-m-d H:i:s|after:valid_from',
            ],
            R\NetworkQualityTargetResource::class => [
                'name'=>$name,'probe_type'=>'required|in:icmp,dns,tcp,https','address'=>'required|string|max:512',
                'port'=>'required_if:probe_type,tcp|nullable|integer|min:1|max:65535',
                'expected_status'=>'nullable|integer|min:100|max:599',
                'interval_minutes'=>'required|integer|min:1|max:60','samples'=>'required|integer|min:2|max:10',
                'timeout_seconds'=>'required|integer|min:1|max:5',
            ],
            R\NetworkProbeLocationResource::class => [
                'name'=>$name,'unit_id'=>'nullable|integer|exists:units,id','isp_name'=>$name,
                'region'=>$text,'description'=>$note,'api_token'=>'required|string|min:32|max:256',
            ],
            R\Shield\RoleResource::class => ['name'=>'required|string|max:255'],
            R\PengaturanResource::class => [
                'nama'=>'required|string|max:255|unique:pengaturans,nama','keterangan'=>$text,
                'nilai'=>'required|string|max:255',
            ],
            default => throw new AaaInventoryException('Menu ini tidak mendukung impor.'),
        };
    }

    public static function fields(string $resource): array
    {
        return array_keys(self::rules($resource));
    }

    public static function allowed(string $resource): bool
    {
        if (! $resource::canViewAny() || ! $resource::canCreate()) {
            return false;
        }
        if (in_array($resource, [R\Shield\RoleResource::class, R\PengaturanResource::class], true)) {
            return auth()->user()?->hasRole('super_admin') === true;
        }

        return true;
    }

    public static function create(string $resource, #[\SensitiveParameter] array $rows): void
    {
        abort_unless(self::allowed($resource), 403);
        if ($rows === [] || count($rows) > AaaWorkbook::maxRows()) {
            throw new AaaInventoryException('Impor memerlukan 1–'.\App\Support\AaaWorkbook::maxRows().' baris.');
        }
        $rules = self::rules($resource);
        $model = $resource::getModel();
        DB::transaction(function () use ($resource,$rows,$rules,$model): void {
            $hosts = 0;
            foreach ($rows as $index => $row) {
                $data = MenuXlsx::validate($row, $rules, $index);
                switch ($resource) {
                    case R\NetworkResource::class:
                        $hosts += (2 ** (32 - (int)$data['netmask_original'])) - 2;
                        if ($hosts > 65534) {
                            throw new AaaInventoryException('Total pool IP per file melebihi 65.534 host.');
                        }
                        // NetworkObserver computes derived fields and synchronizes the pool.
                        break;
                    case R\DeviceConnectionResource::class:
                        $data['source'] = 'manual';
                        break;
                    case R\DeviceMaintenanceResource::class:
                        $data['created_by'] = auth()->id();
                        break;
                    case R\NacNetworkResource::class:
                    case R\NacAccessPolicyResource::class:
                    case R\NetworkQualityTargetResource::class:
                    case R\NetworkProbeLocationResource::class:
                        $data['enabled'] = false;
                        if ($resource === R\NetworkQualityTargetResource::class) {
                            if ($data['probe_type'] !== 'tcp') {
                                $data['port'] = null;
                            }
                            if ($data['probe_type'] !== 'https') {
                                $data['expected_status'] = null;
                            }
                        }
                        break;
                    case R\NacClientResource::class:
                        $data['status'] = 'pending';
                        break;
                    case R\NacCertificateResource::class:
                        $data['issuer'] = trim($data['issuer']);
                        $data['serial_number'] = strtoupper(trim($data['serial_number']));
                        if ($data['issuer'] === '' || $data['serial_number'] === ''
                            || $model::query()->where('issuer',$data['issuer'])->where('serial_number',$data['serial_number'])->exists()) {
                            throw new AaaInventoryException('Sertifikat kosong atau duplikat pada baris '.($index+2).'.');
                        }
                        break;
                    case R\Shield\RoleResource::class:
                        $data['name'] = trim($data['name']);
                        $data['guard_name'] = \BezhanSalleh\FilamentShield\Support\Utils::getFilamentAuthGuard();
                        $reserved = ['super_admin', 'panel_user', config('filament-shield.super_admin.name'), config('filament-shield.panel_user.name')];
                        if ($data['name'] === '' || in_array(strtolower($data['name']), array_map(fn($v)=>strtolower((string)$v),$reserved),true)
                            || $model::query()->where('guard_name',$data['guard_name'])->where('name',$data['name'])->exists()) {
                            throw new AaaInventoryException('Role dilindungi atau duplikat pada baris '.($index+2).'.');
                        }
                        // Create empty roles only. Never import or synchronize permissions.
                        break;
                }
                // Use Eloquent and its existing observers/validation, never raw insert.
                $model::query()->create($data);
            }
        });
    }
}
