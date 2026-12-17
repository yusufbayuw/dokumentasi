<?php

return [
    'enabled' => env('WAZUH_ENABLED', false),
    'manager_url' => env('WAZUH_MANAGER_URL'),
    'username' => env('WAZUH_MANAGER_USERNAME'),
    'password' => env('WAZUH_MANAGER_PASSWORD'),
    // Empty uses the system trust store. Never disable certificate verification.
    'ca_bundle' => env('WAZUH_MANAGER_CA_BUNDLE'),
    'alerts_enabled' => env('WAZUH_ALERTS_ENABLED', false),
    'indexer_url' => env('WAZUH_INDEXER_URL'),
    'indexer_username' => env('WAZUH_INDEXER_USERNAME'),
    'indexer_password' => env('WAZUH_INDEXER_PASSWORD'),
    'indexer_ca_bundle' => env('WAZUH_INDEXER_CA_BUNDLE'),
];
