<?php

namespace App\Support;

use App\Services\FingerprintFleetService;
use Illuminate\Support\Arr;

final class FingerprintScheduleXlsx
{
    public static function rows(array $settings): array
    {
        $rows = [];
        foreach ($settings as $key => $value) {
            if ($key === 'schedules') {
                foreach ($value as $operation => $schedule) {
                    foreach ($schedule as $field => $setting) {
                        $rows[] = ['schedules.'.$operation.'.'.$field, is_array($setting)
                            ? implode(',', $setting) : (is_bool($setting) ? (int) $setting : $setting)];
                    }
                }
            } else {
                $rows[] = [$key, is_bool($value) ? (int) $value : $value];
            }
        }

        return $rows;
    }

    /** Parse into the existing settings form only; never save or run a job here. */
    public static function parse(array $rows): array
    {
        $defaults = FingerprintFleetService::defaults();
        $expected = array_column(self::rows($defaults), 0);
        $seen = [];
        $data = [];
        foreach ($rows as $index => $row) {
            $key = $row['key'] ?? null;
            $value = $row['value'] ?? null;
            if (! is_string($key) || ! in_array($key, $expected, true) || isset($seen[$key])) {
                throw new AaaInventoryException('Kunci pengaturan tidak valid atau duplikat pada baris '.($index+2).'.');
            }
            $seen[$key] = true;
            $default = data_get($defaults, $key);
            if (is_array($default)) {
                $value = $value === null || $value === '' ? [] : explode(',', (string) $value);
                if (count($value) > 500 || collect($value)->contains(fn ($id) => ! preg_match('/\A[1-9][0-9]{0,9}\z/', trim((string) $id)))) {
                    throw new AaaInventoryException('Daftar hari atau ID perangkat tidak valid.');
                }
                $value = array_values(array_unique(array_map('intval', $value)));
                if (str_ends_with($key, '.days') && ($value === [] || array_diff($value, range(1,7)))) {
                    throw new AaaInventoryException('Hari harus berisi angka 1 sampai 7.');
                }
                if (str_ends_with($key,'.exclude') && $value
                    && FingerprintFleetService::devices()->whereIn('id',$value)->count() !== count($value)) {
                    throw new AaaInventoryException('Pengecualian perangkat fingerprint tidak valid.');
                }
            } elseif (is_bool($default)) {
                if (! in_array((string) $value, ['0','1'], true)) {
                    throw new AaaInventoryException('Isian aktif/nonaktif harus 0 atau 1.');
                }
                $value = (string) $value === '1';
            } elseif (is_int($default)) {
                if (! preg_match('/\A[0-9]{1,4}\z/', (string) $value)) {
                    throw new AaaInventoryException('Isian waktu atau interval tidak valid.');
                }
                $value = (int) $value;
            } elseif (! is_string($value) || $value === '') {
                throw new AaaInventoryException('Isian jadwal tidak boleh kosong.');
            }
            Arr::set($data, $key, $value);
        }
        $normalized = FingerprintFleetService::normalize($data);
        // Compare values by key; Excel rows may be in a different order.
        if (count($seen) !== count($expected) || $normalized != $data) {
            throw new AaaInventoryException('Konfigurasi tidak lengkap atau di luar batas jadwal yang diizinkan.');
        }

        return $normalized;
    }
}
