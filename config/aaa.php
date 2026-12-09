<?php

return [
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
