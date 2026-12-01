<?php

function loadAppConfig(): array
{
    $localConfigPath = __DIR__ . '/local.php';
    if (!is_file($localConfigPath)) {
        throw new RuntimeException('Missing config/local.php. Copy config/local.example.php and configure the database.');
    }

    $config = require $localConfigPath;
    $requiredKeys = ['db_host', 'db_port', 'db_name', 'db_user', 'db_password'];
    foreach ($requiredKeys as $key) {
        if (!array_key_exists($key, $config)) {
            throw new RuntimeException('Missing required database configuration: ' . $key);
        }
    }

    date_default_timezone_set($config['timezone'] ?? 'Africa/Addis_Ababa');
    return $config;
}
