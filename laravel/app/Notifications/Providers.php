<?php

namespace App\Notifications;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;

final class Providers
{
    public function __construct(private readonly Container $container) {}

    public function send(string $sender, array $config, object $sending, ?object $message): string
    {
        $kind = ProviderKind::tryFrom($sender) ?? throw new DeliveryFailure('unsupported_sender');
        $provider = $this->container->make($kind->strategy());
        $id = $provider->send($config, $sending, $message, (string) Str::uuid());

        if ((! is_int($id) && ! is_string($id)) || $id === '' || strlen((string) $id) > 200 || str_contains((string) $id, "\0")) {
            throw new DeliveryFailure('invalid_provider_id', uncertain: true);
        }

        return (string) $id;
    }
}
