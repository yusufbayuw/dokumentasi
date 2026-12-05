<?php

namespace App\Support;

use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
use App\Models\AaaLocalWriter;
use App\Models\User;

final class AaaUserManagerPolicy
{
    public const OBJECTS = ['um_user','um_group','um_profile','um_limitation'];
    public const PATHS = [
        'um_user'=>'/rest/user-manager/user',
        'um_group'=>'/rest/user-manager/user/group',
        'um_profile'=>'/rest/user-manager/profile',
        'um_limitation'=>'/rest/user-manager/limitation',
        'um_assignment'=>'/rest/user-manager/user-profile',
        'um_profile_limitation'=>'/rest/user-manager/profile-limitation',
    ];
    public const GROUP_PRESETS = [
        'ttls'=>['outer-auths'=>'eap-ttls','inner-auths'=>'ttls-pap'],
        'peap'=>['outer-auths'=>'eap-peap','inner-auths'=>'peap-mschap2'],
    ];

    public static function rules(AaaBackend $backend): array
    {
        $registry = config('aaa.user_manager_write_rules',[]);
        $rule = is_array($registry) ? ($registry[$backend->endpoint_key] ?? null) : null;
        if (! config('aaa.user_manager_write_enabled',false) || $backend->mode!=='user_manager'
            || ! is_array($rule) || ($rule['network_only']??false)!==true
            || ! is_string($rule['prefix']??null) || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{4,30}-\z/',$rule['prefix'])
            || str_starts_with(strtolower($rule['prefix']),'dokumentasi-')) {
            throw new AaaInventoryException('Provisioning User Manager belum diizinkan untuk jaringan non-administratif.');
        }
        $out = ['network_only'=>true,'prefix'=>$rule['prefix'],'existing'=>[]];
        foreach (['groups','profiles','limitations','protected','group_presets'] as $key) {
            $out[$key] = self::names($rule[$key]??[]);
        }
        foreach ($out['group_presets'] as $preset) {
            if (! isset(self::GROUP_PRESETS[$preset])) {
                throw new AaaInventoryException('Preset autentikasi User Manager tidak didukung.');
            }
        }
        $existing = $rule['existing']??[];
        if (! is_array($existing)) {
            throw new AaaInventoryException('Aturan User Manager tidak valid.');
        }
        foreach ($existing as $category=>$names) {
            if (! in_array($category,self::OBJECTS,true)) {
                throw new AaaInventoryException('Kategori User Manager tidak valid.');
            }
            $out['existing'][$category] = self::names($names);
        }
        ksort($out['existing']);
        return $out;
    }

    private static function names(mixed $values): array
    {
        if (! is_array($values) || ! array_is_list($values)) {
            throw new AaaInventoryException('Daftar izin User Manager tidak valid.');
        }
        foreach ($values as $name) {
            if (! AaaLocalPolicy::nameValid($name)) {
                throw new AaaInventoryException('Nama pada daftar izin User Manager tidak valid.');
            }
        }
        $values = array_values(array_unique($values));
        sort($values,SORT_STRING);
        return $values;
    }

    public static function configured(AaaBackend $backend, ?User $actor): bool
    {
        if (! AaaAccess::allowed($actor)) {
            return false;
        }
        try {
            self::rules($backend);
            AaaEndpoint::resolve($backend->mode,$backend->endpoint_key);
            return true;
        } catch (AaaInventoryException $e) {
            return false;
        }
    }

    public static function digest(AaaBackend $backend): string
    {
        return hash('sha256',json_encode([AaaEndpoint::digest($backend->mode,$backend->endpoint_key),self::rules($backend)],JSON_THROW_ON_ERROR));
    }

    public static function assertTarget(AaaBackend $backend,AaaLocalWriter $writer,string $category,string $operation,string $name): void
    {
        $rule = self::rules($backend);
        $ops = match($category) {
            'um_user'=>['create','edit','suspend','resume','reset_password','delete','assign_profile'],
            'um_group'=>['create'],
            'um_profile'=>['create','attach_limitation'],
            'um_limitation'=>['create'],
            default=>[],
        };
        if (! in_array($operation,$ops,true) || ! AaaLocalPolicy::nameValid($name)) {
            throw new AaaInventoryException('Operasi atau nama User Manager tidak diizinkan.');
        }
        $protected = array_map('strtolower',array_merge($rule['protected'],['admin','default','default-anonymous',$backend->username,$writer->username]));
        if (in_array(strtolower($name),$protected,true) || str_starts_with(strtolower($name),'dokumentasi-')) {
            throw new AaaInventoryException('Target User Manager dilindungi.');
        }
        $prefix = str_starts_with($name,$rule['prefix']);
        if (($operation==='create' && ! $prefix)
            || ($operation!=='create' && ! $prefix && ! in_array($name,$rule['existing'][$category]??[],true))) {
            throw new AaaInventoryException('Target User Manager di luar prefix atau daftar izin.');
        }
        // A policy link changes all consumers of the profile. Restrict it to
        // the reserved namespace, and require a live check for zero assignments.
        if ($operation==='attach_limitation' && ! $prefix) {
            throw new AaaInventoryException('Limitation hanya dapat dipasang ke profile dalam namespace khusus.');
        }
    }

    public static function assertAllowed(AaaBackend $backend,string $list,mixed $name): void
    {
        $rules = self::rules($backend);
        if (! in_array($list,['groups','profiles','limitations','group_presets'],true)
            || ! AaaLocalPolicy::nameValid($name) || ! in_array($name,$rules[$list],true)
            || ($list==='groups' && in_array(strtolower($name),['default','default-anonymous'],true))) {
            throw new AaaInventoryException('Group, profile, limitation atau preset belum diizinkan operator.');
        }
    }

    private static function integer(mixed $value,int $min,int $max): int
    {
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/\A[0-9]{1,12}\z/',(string)$value)
            || (int)$value<$min || (int)$value>$max) {
            throw new AaaInventoryException('Nilai batas User Manager tidak valid.');
        }
        return (int)$value;
    }

    /** RouterOS duration formats accepted for finite whole-second readback. */
    public static function seconds(mixed $value): ?int
    {
        if (! is_string($value) || strlen($value)>40) {
            return null;
        }
        if (preg_match('/\A(?:(\d{1,3})w)?(?:(\d{1,4})d)?(?:(\d{1,2}):(\d{2}):(\d{2}))?\z/',$value,$m,PREG_UNMATCHED_AS_NULL) && $value!=='') {
            if ((int)($m[4]??0)>59 || (int)($m[5]??0)>59) {
                return null;
            }
            return (int)($m[1]??0)*604800+(int)($m[2]??0)*86400+(int)($m[3]??0)*3600+(int)($m[4]??0)*60+(int)($m[5]??0);
        }
        if (preg_match('/\A(?:(\d{1,3})w)?(?:(\d{1,4})d)?(?:(\d{1,5})h)?(?:(\d{1,6})m)?(?:(\d{1,8})s)?\z/',$value,$m,PREG_UNMATCHED_AS_NULL) && $value!=='') {
            return (int)($m[1]??0)*604800+(int)($m[2]??0)*86400+(int)($m[3]??0)*3600+(int)($m[4]??0)*60+(int)($m[5]??0);
        }
        return null;
    }

    public static function bytes(mixed $value): ?int
    {
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/\A([0-9]{1,16})(B|KiB|MiB|GiB|TiB|kB|MB|GB|TB)?\z/',(string)$value,$m)) {
            return null;
        }
        $units = [''=>1,'B'=>1,'KiB'=>1024,'MiB'=>1048576,'GiB'=>1073741824,'TiB'=>1099511627776,
            'kB'=>1000,'MB'=>1000000,'GB'=>1000000000,'TB'=>1000000000000];
        $scale = $units[$m[2]??''];
        return (int)$m[1]<=intdiv(PHP_INT_MAX,$scale) ? (int)$m[1]*$scale : null;
    }

    /** Prepare only allowlisted metadata and a separate short-lived secret. */
    public static function prepare(AaaBackend $backend,AaaLocalWriter $writer,string $category,string $operation,?int $entryId,#[\SensitiveParameter] array $data): array
    {
        $entry = null;
        if ($operation==='create') {
            if ($entryId!==null || ! is_string($data['name']??null)) {
                throw new AaaInventoryException('Nama target baru tidak valid.');
            }
            $name = $data['name'];
        } else {
            $entry = $entryId===null ? null : AaaInventoryEntry::query()->where('aaa_backend_id',$backend->id)->where('category',$category)->find($entryId);
            if (! $entry) {
                throw new AaaInventoryException('Target snapshot User Manager tidak ditemukan.');
            }
            $name = $entry->name;
        }
        self::assertTarget($backend,$writer,$category,$operation,$name);
        $payload = ['name'=>$name];
        $secret = null;
        if ($entry) {
            $payload['expected_key'] = $entry->external_key;
        }
        if ($category==='um_user') {
            if ($entry) {
                self::assertAllowed($backend,'groups',$entry->profile);
                if ($entry->disabled===null || ($operation==='suspend' && $entry->disabled)
                    || (in_array($operation,['resume','delete','assign_profile'],true) && ! $entry->disabled)) {
                    throw new AaaInventoryException('Status akun tidak sesuai operasi; penugasan/penghapusan memerlukan akun disabled.');
                }
                $payload['expected_group'] = $entry->profile;
                $payload['expected_disabled'] = $entry->disabled;
            }
            if (in_array($operation,['create','edit'],true)) {
                self::assertAllowed($backend,'groups',$data['group']??null);
                $payload['group'] = $data['group'];
                $payload['shared_users'] = self::integer($data['shared_users']??null,1,10);
                if ($operation==='edit') {
                    $shared = $entry->um_details['shared-users']??null;
                    if (! is_string($shared) || ! preg_match('/\A(?:[0-9]{1,10}|unlimited)\z/',$shared)) {
                        throw new AaaInventoryException('Jumlah sesi sebelumnya belum diketahui; lakukan refresh.');
                    }
                    $payload['expected_shared_users'] = $shared;
                }
            }
            if (in_array($operation,['create','reset_password'],true)) {
                $secret = $data['new_password']??null;
                if (! is_string($secret) || strlen($secret)<12 || strlen($secret)>128 || preg_match('/[\x00-\x1f\x7f]/',$secret)) {
                    throw new AaaInventoryException('Password akun harus 12–128 byte tanpa karakter kontrol.');
                }
            }
            if ($operation==='assign_profile') {
                self::assertAllowed($backend,'profiles',$data['profile']??null);
                $payload['profile'] = $data['profile'];
            }
        } elseif ($category==='um_group') {
            self::assertAllowed($backend,'group_presets',$data['preset']??null);
            $payload['preset'] = $data['preset'];
        } elseif ($category==='um_profile' && $operation==='create') {
            $payload['validity_days'] = self::integer($data['validity_days']??null,1,365);
            if (! in_array($data['starts_when']??null,['first-auth','assigned'],true)) {
                throw new AaaInventoryException('Awal masa berlaku profile tidak valid.');
            }
            $payload['starts_when'] = $data['starts_when'];
        } elseif ($category==='um_profile' && $operation==='attach_limitation') {
            self::assertAllowed($backend,'profiles',$name);
            self::assertAllowed($backend,'limitations',$data['limitation']??null);
            $payload['limitation'] = $data['limitation'];
        } elseif ($category==='um_limitation') {
            // The API accepts bytes and time. Use bounded integers rather
            // than arbitrary strings interpreted by the router.
            $payload['transfer_bytes'] = self::integer($data['transfer_mb']??0,0,1000000)*1000000;
            $payload['uptime_minutes'] = self::integer($data['uptime_minutes']??0,0,525600);
            if ($payload['transfer_bytes']===0 && $payload['uptime_minutes']===0) {
                throw new AaaInventoryException('Limitation harus memiliki minimal satu batas nonnol.');
            }
        }
        return [$name,$payload,$secret];
    }
}
