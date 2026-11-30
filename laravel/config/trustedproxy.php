<?php

$proxies = array_filter(array_map(trim(...), explode(',', (string) env('HOMER_TRUSTED_PROXIES', ''))));

return [
    'proxies' => array_values(array_filter($proxies, static function (string $entry): bool {
        [$address, $prefix] = array_pad(explode('/', $entry, 2), 2, null);

        return filter_var($address, FILTER_VALIDATE_IP) !== false
            && ($prefix === null || (ctype_digit($prefix) && (int) $prefix > 0
                && (int) $prefix <= (str_contains($address, ':') ? 128 : 32)));
    })),
];
