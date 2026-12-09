<?php

namespace App\Support;

use App\Models\AaaBackend;
use App\Models\User;

final class AaaFreeRadiusPolicy
{
    public static function rules(AaaBackend $backend): array
    {
        $registry = config('aaa.endpoints', []);
        $rule = is_array($registry) ? ($registry[$backend->endpoint_key] ?? null) : null;
        if (! config('aaa.freeradius_write_enabled', false) || $backend->mode !== 'freeradius'
            || ! is_array($rule) || ($rule['write'] ?? false) !== true || ($rule['network_only'] ?? false) !== true) {
            throw new AaaInventoryException('Write FreeRADIUS belum diizinkan operator server.');
        }

        return ['manager_audit' => ($rule['manager_audit'] ?? false) === true];
    }

    public static function configured(AaaBackend $backend, ?User $actor): bool
    {
        if (! AaaAccess::allowed($actor)) {
            return false;
        }
        try {
            self::rules($backend);
            AaaEndpoint::resolve($backend->mode, $backend->endpoint_key);
            return true;
        } catch (AaaInventoryException) {
            return false;
        }
    }

    public static function ready(AaaBackend $backend, ?User $actor): bool
    {
        $writer = $backend->localWriter;

        return self::configured($backend, $actor)
            && \App\Services\AaaLocalChangeService::fresh($backend)
            && $writer?->enabled === true
            && strcasecmp($writer->username, $backend->username) !== 0
            && ! in_array(strtolower($writer->username), ['admin', 'root'], true);
    }
}
