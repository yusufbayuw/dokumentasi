<?php

return [
    'inventory_max_rows' => max(100, min(10000, (int) env('AAA_INVENTORY_MAX_ROWS', 5000))),
    'inventory_max_bytes' => 1024 * 1024 * max(1, min(8, (int) env('AAA_INVENTORY_MAX_MIB', 4))),
    'snapshot_max_age_minutes' => max(5, min(120, (int) env('AAA_SNAPSHOT_MAX_AGE_MINUTES', 60))),
    'auto_refresh_minutes' => max(5, min(1440, (int) env('AAA_AUTO_REFRESH_MINUTES', 30))),
    'refresh_max_per_cycle' => max(1, min(20, (int) env('AAA_REFRESH_MAX_PER_CYCLE', 10))),
    'provisioning_expiry_minutes' => max(2, min(15, (int) env('AAA_PROVISIONING_EXPIRY_MINUTES', 10))),
    // Disabled until a server operator explicitly enables this module.
    'enabled' => env('AAA_ENABLED', false),
    'freeradius_write_enabled' => env('AAA_FREERADIUS_WRITE_ENABLED', false),
    'local_write_enabled' => env('AAA_LOCAL_WRITE_ENABLED', false),
    'user_manager_write_enabled' => env('AAA_USER_MANAGER_WRITE_ENABLED', false),
    'user_manager_write_rules' => json_decode((string) env('AAA_USER_MANAGER_WRITE_RULES_JSON', '{}'), true) ?: [],
    'local_write_rules' => json_decode((string) env('AAA_LOCAL_WRITE_RULES_JSON', '{}'), true) ?: [],
    // Operator-owned endpoint registry. No browser-supplied URL, DSN or
    // certificate file. Secrets are configured separately in the admin panel.
    'endpoints' => json_decode((string) env('AAA_ENDPOINTS_JSON', '{}'), true) ?: [],
];
