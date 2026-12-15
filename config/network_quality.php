<?php

$number = static function (string $key, float $default, float $min, float $max): float {
    $value = filter_var(env($key, $default), FILTER_VALIDATE_FLOAT);
    return $value === false ? $default : max($min, min($max, $value));
};
$ports = static function (string $key, string $default): array {
    $values = array_map(fn ($value) => filter_var(trim($value), FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>1, 'max_range'=>65535]]),
        explode(',', (string) env($key, $default)));
    return array_values(array_unique(array_filter($values, fn ($value) => $value !== false)));
};
$loss = $number('NETWORK_QUALITY_LOSS_DEGRADED_PCT', 1, 0.1, 100);
$latency = $number('NETWORK_QUALITY_LATENCY_DEGRADED_MS', 150, 1, 10000);
$variation = $number('NETWORK_QUALITY_VARIATION_DEGRADED_MS', 50, 1, 10000);

return [
    // Opt-in: no probes or UI are activated by a code deployment alone.
    'enabled' => (bool) env('NETWORK_QUALITY_ENABLED', false),
    'interval_minutes' => max(1, (int) env('NETWORK_QUALITY_INTERVAL_MINUTES', 5)),
    'samples' => max(2, min(10, (int) env('NETWORK_QUALITY_SAMPLES', 3))),
    'timeout_seconds' => max(1, min(5, (int) env('NETWORK_QUALITY_TIMEOUT', 2))),
    'retention_days' => max(7, (int) env('NETWORK_QUALITY_RETENTION_DAYS', 14)),
    'max_jobs_per_cycle' => max(1, min(2000, (int) env('NETWORK_QUALITY_MAX_JOBS', 500))),
    // Phase 4: SNMPv3 interface statistics. Explicit opt-in, separate from ICMP.
    'snmp' => [
        'enabled' => (bool) env('NETWORK_QUALITY_SNMP_ENABLED', false),
        // SNMPv2c transmits community strings without encryption.
        // It requires explicit administrator opt-in in addition to SNMP.
        'v2c_enabled' => (bool) env('NETWORK_QUALITY_SNMP_V2C_ENABLED', false),
        'v2c_bulk_enabled' => (bool) env('NETWORK_QUALITY_SNMP_V2C_BULK_ENABLED', true),
        // Primary collection model: full device OID snapshots, independent
        // from CMDB interfaces and traffic metrics.
        'snapshot_interval_minutes' => max(5, min(1440, (int) env('NETWORK_QUALITY_SNMP_SNAPSHOT_INTERVAL_MINUTES', 60))),
        'snapshot_roots' => array_values(array_filter(array_map(
            'trim', explode(',', (string) env('NETWORK_QUALITY_SNMP_SNAPSHOT_ROOTS', '1.3.6.1'))
        ))),
        'snapshot_max_oids' => max(100, min(100000, (int) env('NETWORK_QUALITY_SNMP_SNAPSHOT_MAX_OIDS', 20000))),
        'snapshot_chunk_oids' => max(5, min(100, (int) env('NETWORK_QUALITY_SNMP_SNAPSHOT_CHUNK_OIDS', 30))),
        'snapshot_chunk_seconds' => max(5, min(30, (int) env('NETWORK_QUALITY_SNMP_SNAPSHOT_CHUNK_SECONDS', 15))),
        'snapshot_max_minutes' => max(5, min(240, (int) env('NETWORK_QUALITY_SNMP_SNAPSHOT_MAX_MINUTES', 90))),
        'snapshot_max_value_bytes' => max(512, min(65536, (int) env('NETWORK_QUALITY_SNMP_SNAPSHOT_MAX_VALUE_BYTES', 8192))),
        'snapshot_retention_days' => max(1, min(30, (int) env('NETWORK_QUALITY_SNMP_SNAPSHOT_RETENTION_DAYS', 3))),
        // Legacy interface-derived polling is no longer scheduled.
        'legacy_interface_metrics_enabled' => (bool) env('NETWORK_QUALITY_SNMP_LEGACY_INTERFACE_METRICS', false),
        'interval_minutes' => max(1, min(60, (int) env('NETWORK_QUALITY_SNMP_INTERVAL_MINUTES', 5))),
        'max_devices_per_cycle' => max(1, min(100, (int) env('NETWORK_QUALITY_SNMP_MAX_DEVICES', 10))),
        'max_interfaces_per_device' => max(1, min(48, (int) env('NETWORK_QUALITY_SNMP_MAX_INTERFACES', 16))),
        'timeout_us' => max(200000, min(2000000, (int) env('NETWORK_QUALITY_SNMP_TIMEOUT_US', 1000000))),
    ],
    // Phase 5: registered remote probes, disabled until explicitly provisioned.
    'remote' => [
        'enabled' => (bool) env('NETWORK_QUALITY_REMOTE_ENABLED', false),
        'max_skew_seconds' => max(30, min(600, (int) env('NETWORK_QUALITY_REMOTE_MAX_SKEW', 300))),
    ],
    // Phase 6: incident and sample-based availability analysis (not contractual SLA).
    'incidents' => [
        'enabled' => (bool) env('NETWORK_QUALITY_INCIDENTS_ENABLED', false),
        'bad_samples_to_open' => max(2, min(10, (int) env('NETWORK_QUALITY_BAD_SAMPLES', 3))),
        'good_samples_to_resolve' => max(2, min(10, (int) env('NETWORK_QUALITY_GOOD_SAMPLES', 2))),
        'analysis_window_minutes' => max(15, min(240, (int) env('NETWORK_QUALITY_ANALYSIS_WINDOW', 60))),
        'max_monitors_per_cycle' => max(1, min(2000, (int) env('NETWORK_QUALITY_ANALYSIS_MAX_MONITORS', 500))),
        'alerts_enabled' => (bool) env('NETWORK_QUALITY_ALERTS_ENABLED', false),
        'alert_emails' => array_values(array_filter(array_map(
            'trim', explode(',', (string) env('NETWORK_QUALITY_ALERT_EMAILS', ''))
        ))),
    ],
    'quality' => [
        'loss_degraded_pct' => $loss,
        'loss_bad_pct' => max($loss, $number('NETWORK_QUALITY_LOSS_BAD_PCT', 5, 0.1, 100)),
        'latency_degraded_ms' => $latency,
        'latency_bad_ms' => max($latency, $number('NETWORK_QUALITY_LATENCY_BAD_MS', 350, 1, 10000)),
        'variation_degraded_ms' => $variation,
        'variation_bad_ms' => max($variation, $number('NETWORK_QUALITY_VARIATION_BAD_MS', 100, 1, 10000)),
    ],
    // Restrict active probes to trusted destinations, configurable by ICT.
    // Optional server kill switch for explicit super-admin subnet approval.
    'allow_subnet_sync' => (bool) env('NETWORK_QUALITY_ALLOW_SUBNET_SYNC', true),
    'allowed_cidrs' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('NETWORK_QUALITY_ALLOWED_CIDRS', '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16'))
    ))),
    'allowed_domains' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('NETWORK_QUALITY_ALLOWED_DOMAINS', ''))
    ))),
    'allowed_tcp_ports' => $ports('NETWORK_QUALITY_ALLOWED_TCP_PORTS', '53,80,443,8080,8443'),
    'allowed_https_ports' => $ports('NETWORK_QUALITY_ALLOWED_HTTPS_PORTS', '443,8443'),
];
