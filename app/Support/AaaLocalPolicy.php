<?php

namespace App\Support;

use App\Models\AaaBackend;
use App\Models\AaaLocalWriter;
use App\Models\User;

final class AaaLocalPolicy
{
    public const SPECS = [
        'hotspot_user' => ['path'=>'/rest/ip/hotspot/user', 'profile'=>'profile', 'profile_category'=>'hotspot_profile'],
        'ppp_secret' => ['path'=>'/rest/ppp/secret', 'profile'=>'profile', 'profile_category'=>'ppp_profile'],
        'system_user' => ['path'=>'/rest/user', 'profile'=>'group', 'profile_category'=>'system_group'],
        'hotspot_profile' => ['path'=>'/rest/ip/hotspot/user/profile', 'profile'=>null, 'profile_category'=>null],
        'ppp_profile' => ['path'=>'/rest/ppp/profile', 'profile'=>null, 'profile_category'=>null],
        'system_group' => ['path'=>'/rest/user/group', 'profile'=>null, 'profile_category'=>null],
    ];

    public const WRITABLE = ['hotspot_user','ppp_secret','system_user','hotspot_profile','ppp_profile'];
    public const USER_CATEGORIES = ['hotspot_user','ppp_secret','system_user'];
    public const OPERATIONS = ['create','edit','suspend','resume','reset_password','delete'];

    public static function nameValid(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A[A-Za-z0-9](?:[A-Za-z0-9_.@-]{0,62}[A-Za-z0-9])?\z/', $name) === 1;
    }

    public static function rules(AaaBackend $backend): array
    {
        $registry = config('aaa.local_write_rules', []);
        $rule = is_array($registry) ? ($registry[$backend->endpoint_key] ?? null) : null;
        if (! config('aaa.local_write_enabled', false) || $backend->mode !== 'mikrotik_local'
            || ! is_array($rule) || ! is_string($rule['prefix'] ?? null)
            || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{4,30}-\z/', $rule['prefix'])
            || str_starts_with(strtolower($rule['prefix']), 'dokumentasi-')) {
            throw new AaaInventoryException('Provisioning lokal belum diizinkan pada konfigurasi server.');
        }
        $normalized = ['prefix'=>$rule['prefix'],'existing'=>[],'assignments'=>[],'protected'=>[]];
        foreach (['existing','assignments'] as $key) {
            $source = $rule[$key] ?? [];
            if (! is_array($source)) {
                throw new AaaInventoryException('Aturan provisioning tidak valid.');
            }
            foreach ($source as $category=>$names) {
                $valid = $key === 'existing' ? self::WRITABLE : self::USER_CATEGORIES;
                if (! in_array($category,$valid,true) || ! is_array($names) || ! array_is_list($names)) {
                    throw new AaaInventoryException('Aturan provisioning tidak valid.');
                }
                foreach ($names as $name) {
                    if (! self::nameValid($name)) {
                        throw new AaaInventoryException('Nama pada aturan provisioning tidak valid.');
                    }
                }
                $normalized[$key][$category] = array_values(array_unique($names));
                sort($normalized[$key][$category], SORT_STRING);
            }
            ksort($normalized[$key]);
        }
        $protected = $rule['protected'] ?? [];
        if (! is_array($protected) || ! array_is_list($protected)) {
            throw new AaaInventoryException('Aturan akun dilindungi tidak valid.');
        }
        foreach ($protected as $name) {
            if (! self::nameValid($name)) {
                throw new AaaInventoryException('Aturan akun dilindungi tidak valid.');
            }
            $normalized['protected'][] = strtolower($name);
        }
        sort($normalized['protected'], SORT_STRING);
        return $normalized;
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
        return hash('sha256', json_encode([AaaEndpoint::digest($backend->mode,$backend->endpoint_key),self::rules($backend)], JSON_THROW_ON_ERROR));
    }

    public static function assertTarget(AaaBackend $backend, AaaLocalWriter $writer, string $category, string $operation, string $name): void
    {
        $rule = self::rules($backend);
        if (! in_array($category,self::WRITABLE,true) || ! in_array($operation,self::OPERATIONS,true) || ! self::nameValid($name)) {
            throw new AaaInventoryException('Kategori, operasi atau nama target tidak diizinkan.');
        }
        $lower = strtolower($name);
        $protected = array_merge($rule['protected'], ['admin','default','default-encryption','default-trial',
            strtolower($backend->username),strtolower($writer->username)]);
        if (in_array($lower,$protected,true) || str_starts_with($lower,'dokumentasi-')) {
            throw new AaaInventoryException('Akun layanan, bawaan atau akun dilindungi tidak boleh diubah.');
        }
        $isUser = in_array($category,self::USER_CATEGORIES,true);
        if ((! $isUser && ! in_array($operation,['create','edit'],true)) || ($category === 'system_user' && $operation === 'delete')) {
            throw new AaaInventoryException('Operasi tidak diizinkan pada kategori ini.');
        }
        $prefix = str_starts_with($name,$rule['prefix']);
        if (($operation === 'create' && ! $prefix)
            || ($operation !== 'create' && ! $prefix && ! in_array($name,$rule['existing'][$category] ?? [],true))) {
            throw new AaaInventoryException('Target berada di luar namespace atau daftar nama yang diizinkan.');
        }
    }

    public static function assertAssignment(AaaBackend $backend, string $category, mixed $profile): void
    {
        $rule = self::rules($backend);
        if (! self::nameValid($profile) || ! in_array($profile,$rule['assignments'][$category] ?? [],true)) {
            throw new AaaInventoryException('Profile atau group tidak diizinkan oleh operator server.');
        }
        if ($category === 'system_user' && in_array(strtolower($profile),['full','write','read'],true)) {
            throw new AaaInventoryException('Group bawaan System Users tidak diizinkan.');
        }
    }

    /** Check actual live policies, not merely the group name. Unknown rights fail closed. */
    public static function assertSafeSystemGroup(mixed $policy): void
    {
        if (! is_string($policy)) {
            throw new AaaInventoryException('Policy System Group tidak dapat diverifikasi.');
        }
        $allowed = ['read','local','ssh','winbox','web','password'];
        $granted = [];
        foreach (explode(',',$policy) as $value) {
            $value = trim($value);
            if ($value === '' || str_starts_with($value,'!')) {
                continue;
            }
            if (! in_array($value,$allowed,true)) {
                throw new AaaInventoryException('System Group memiliki policy istimewa atau tidak dikenal.');
            }
            $granted[] = $value;
        }
        if (! in_array('read',$granted,true)) {
            throw new AaaInventoryException('System Group bukan grup baca-saja yang diizinkan.');
        }
    }

    public static function rate(string $upload, string $download): string
    {
        foreach ([$upload,$download] as $value) {
            if (! preg_match('/\A[1-9][0-9]{0,6}\z/',$value) || (int) $value > 1000000) {
                throw new AaaInventoryException('Rate limit harus 1–1.000.000 kbit/s per arah.');
            }
        }
        return $upload.'k/'.$download.'k';
    }

    /** Compare only a simple two-direction rate, without burst/priority syntax. */
    public static function rateBits(mixed $rate): ?array
    {
        if (! is_string($rate) || ! preg_match('/\A([0-9]{1,10})([kKmMgG]?)\/([0-9]{1,10})([kKmMgG]?)\z/',$rate,$m)) {
            return null;
        }
        $scale = [''=>1,'k'=>1000,'m'=>1000000,'g'=>1000000000];
        $up = $scale[strtolower($m[2])];
        $down = $scale[strtolower($m[4])];
        if ((int)$m[1]>intdiv(PHP_INT_MAX,$up) || (int)$m[3]>intdiv(PHP_INT_MAX,$down)) {
            return null;
        }
        return [(int)$m[1]*$up,(int)$m[3]*$down];
    }
}
