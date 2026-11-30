<?php

namespace App\Notifications\Senders;

use App\Notifications\DeliveryFailure;

final class IdgtlProvider implements ChannelProvider
{
    public function __construct(private readonly ProviderHttpClient $http) {}

    public function send(array $config, object $sending, ?object $message, string $fallback): mixed
    {
        $response = $this->http->send($config, ProviderConfig::required($config, 'url'), [[
            'channelType' => 'SMS',
            'senderName' => $config['senderName'] ?? 'autorus.ru',
            'destination' => $sending->destination,
            'content' => $sending->content,
        ]], 'post')->json();
        if (! is_array($response)) {
            throw new DeliveryFailure('sms_result_unknown', uncertain: true);
        }

        return $response['items'][0]['messageUuid'] ?? $fallback;
    }
}
