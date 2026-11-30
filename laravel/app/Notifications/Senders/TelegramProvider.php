<?php

namespace App\Notifications\Senders;

use App\Notifications\DeliveryFailure;

final class TelegramProvider implements ChannelProvider
{
    public function __construct(private readonly ProviderHttpClient $http) {}

    public function send(array $config, object $sending, ?object $message, string $fallback): mixed
    {
        $token = ProviderConfig::required($config, 'token');
        if (! preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', $token)) {
            throw new DeliveryFailure('invalid_telegram_token');
        }
        $base = rtrim($config['apiBaseUrl'] ?? 'https://api.telegram.org', '/');
        $response = $this->http->send(['method' => 'post'], $base.'/bot'.$token.'/sendMessage', [
            'chat_id' => $sending->destination,
            'text' => $sending->content,
        ], 'post')->json();
        if (($response['ok'] ?? false) !== true) {
            throw new DeliveryFailure('telegram_result_unknown', uncertain: true);
        }

        return $response['result']['message_id'] ?? null;
    }
}
