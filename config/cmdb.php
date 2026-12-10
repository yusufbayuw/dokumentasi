<?php

$time = static function (string $key, string $default): string {
    $value = (string) env($key, $default);
    return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $value) ? $value : $default;
};

return [
    'maintenance' => [
        'prune_nac_at' => $time('NAC_PRUNE_AT', '02:40'),
        'prune_network_at' => $time('NETWORK_QUALITY_PRUNE_AT', '02:35'),
        'prune_monitoring_at' => $time('CMDB_MONITORING_PRUNE_AT', '02:30'),
    ],
    'xlsx' => [
        // Keep strict resource ceilings; operators can tune the working limit.
        'max_rows' => max(1, min(50, (int) env('DOCUMENTATION_XLSX_MAX_ROWS', 25))),
        'max_kib' => max(64, min(4096, (int) env('DOCUMENTATION_XLSX_MAX_KIB', 1024))),
    ],
    'fingerprint' => [
        'type_codes' => array_values(array_filter(array_map('trim', explode(',', (string) env('FINGERPRINT_TYPE_CODES', ''))), fn ($value) => $value !== '')),
        'legacy_type_tokens' => array_values(array_filter(array_map('trim', explode(',', (string) env('FINGERPRINT_LEGACY_TYPE_TOKENS', 'finger'))), fn ($value) => $value !== '')),
        'legacy_reboot_time' => $time('FINGERPRINT_LEGACY_REBOOT_TIME', '03:00'),
    ],
    'cctv' => [
        // Server-approved exceptions to the default RFC1918 policy.
        // The administrator must additionally enable them in Pengaturan.
        'approved_cidrs' => array_values(array_filter(array_map('trim',
            explode(',', (string) env('CCTV_APPROVED_CIDRS', ''))))),
        'additional_cidrs' => [],
        'health_enabled' => false,
        'health_interval_minutes' => 120,
        'health_max_per_cycle' => 5,
        'clock_tolerance_seconds' => 30,
        'alerts_enabled' => false,
    ],
    'monitoring' => [
        'ping_count' => max(1, min(3, (int) env('CMDB_PING_COUNT', 1))),
        'ping_timeout_seconds' => max(1, min(2, (int) env('CMDB_PING_TIMEOUT_SECONDS', 2))),
        'stale_minutes' => (int) env('CMDB_MONITORING_STALE_MINUTES', 15),
        'offline_after_failures' => (int) env('CMDB_OFFLINE_AFTER_FAILURES', 3),
        'schedule_minutes' => (int) env('CMDB_MONITORING_SCHEDULE_MINUTES', 5),
        'history_retention_days' => (int) env('CMDB_MONITORING_HISTORY_RETENTION_DAYS', 90),
    ],
];
