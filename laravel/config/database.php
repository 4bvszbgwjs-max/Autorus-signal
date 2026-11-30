<?php

$host = env('DB_HOST', '127.0.0.1');
$url = env('DB_URL');
$embeddedHost = env('DB_EMBEDDED_HOST') ?: null;
$sslmode = env('DB_SSLMODE') ?: match (true) {
    $embeddedHost !== null && $host === $embeddedHost && ! $url => 'disable',
    $embeddedHost !== null || env('APP_ENV', 'production') === 'production' => 'require',
    default => 'prefer',
};

return [
    'default' => env('DB_CONNECTION', 'pgsql'),
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => $url,
            'host' => $host,
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'homer'),
            'username' => env('DB_USERNAME', 'homer'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => $sslmode,
            'sslrootcert' => env('DB_SSLROOTCERT') ?: null,
            'options' => [PDO::ATTR_TIMEOUT => (int) env('DB_CONNECT_TIMEOUT', 2)],
        ],
    ],
];
