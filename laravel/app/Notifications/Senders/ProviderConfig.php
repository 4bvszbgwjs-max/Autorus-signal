<?php

namespace App\Notifications\Senders;

use App\Notifications\DeliveryFailure;

final class ProviderConfig
{
    public static function required(array $config, string $field): string
    {
        if (! is_string($config[$field] ?? null) || $config[$field] === '') {
            throw new DeliveryFailure('missing_provider_configuration');
        }

        return $config[$field];
    }
}
