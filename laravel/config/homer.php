<?php

$parseEndpoints = static function (string $value): array {
    $endpoints = [];
    foreach (explode(',', $value) as $entry) {
        [$endpoint, $privateIp] = array_pad(explode('=', $entry, 2), 2, null);
        if (trim($endpoint) !== '') {
            $endpoints[strtolower(trim($endpoint))] = $privateIp === null ? null : trim($privateIp);
        }
    }

    return $endpoints;
};

$retentionDays = static fn (string $key): int => filter_var(
    env($key, 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 36500]],
) ?: 0;

return [
    'api_token' => env('HOMER_API_TOKEN'),
    'callback_api_token' => env('HOMER_CALLBACK_API_TOKEN'),
    'rate_limit_api' => max(0, (int) env('HOMER_API_RATE_LIMIT', 600)),
    'rate_limit_callback' => max(0, (int) env('HOMER_CALLBACK_RATE_LIMIT', 600)),
    'rate_limit_api_token' => max(0, (int) env('HOMER_API_TOKEN_RATE_LIMIT', 0)),
    'rate_limit_callback_token' => max(0, (int) env('HOMER_CALLBACK_TOKEN_RATE_LIMIT', 0)),
    'rate_limit_unauthenticated' => max(0, (int) env('HOMER_UNAUTHENTICATED_RATE_LIMIT', 60)),
    'admin_allowed_networks' => array_values(array_filter(array_map(
        trim(...), explode(',', (string) env('HOMER_ADMIN_ALLOWED_NETWORKS', '')),
    ), fn (string $network): bool => $network !== '')),
    'admin_require_mfa' => (bool) env('HOMER_ADMIN_REQUIRE_MFA', false),
    'admin_password_hash' => env('HOMER_ADMIN_PASSWORD_HASH'),
    'rabbitmq_url' => env('RMQ_BROKER_URL'),
    'rabbitmq_exchange' => env('RMQ_CREATE_MESSAGE_EXCHANGE'),
    'metrics_cache_seconds' => max(0, (int) env('HOMER_METRICS_CACHE_SECONDS', 10)),
    'metrics_token' => env('HOMER_METRICS_TOKEN'),
    'readiness_workers' => array_values(array_intersect(
        ['scheduler', 'delivery', 'consumer'],
        array_map(trim(...), explode(',', (string) env('HOMER_READINESS_WORKERS', ''))),
    )),
    'worker_heartbeat_timeout' => min(3600, max(30, (int) env('HOMER_WORKER_HEARTBEAT_TIMEOUT', 180))),
    'retention_days' => [
        'eventlog' => $retentionDays('HOMER_EVENTLOG_RETENTION_DAYS'),
        'admin_audit' => $retentionDays('HOMER_ADMIN_AUDIT_RETENTION_DAYS'),
    ],
    'schedule_delivery' => (bool) env('HOMER_SCHEDULE_DELIVERY', true),
    'purge_expired' => (bool) env('HOMER_PURGE_EXPIRED', false),
    'provider_smtp_relays' => $parseEndpoints((string) env('HOMER_PROVIDER_SMTP_RELAYS', '')),
    'provider_amqp_brokers' => $parseEndpoints((string) env('HOMER_PROVIDER_AMQP_BROKERS', '')),
    'provider_amqp_allow_intake_broker' => (bool) env('HOMER_PROVIDER_AMQP_ALLOW_INTAKE_BROKER', false),
    'provider_http_hosts' => [
        'api.telegram.org',
        'fcm.googleapis.com',
        'oauth2.googleapis.com',
        ...array_filter(array_map(
            fn (string $host): string => strtolower(rtrim(trim($host), '.')),
            explode(',', (string) env('HOMER_PROVIDER_HTTP_HOSTS', '')),
        )),
    ],
];
