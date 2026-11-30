<?php

namespace App\Notifications\Senders;

use App\Notifications\RabbitMq;
use Ramsey\Uuid\Uuid;

final class NoticesProvider implements ChannelProvider
{
    public function __construct(private readonly RabbitMq $rabbit, private readonly ProviderHttpClient $http) {}

    public function send(array $config, object $sending, ?object $message, string $fallback): mixed
    {
        $perSending = filter_var($config['useSendingUuid'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $id = $perSending
            ? Uuid::uuid5(Uuid::NAMESPACE_URL, 'autorus-signal/sending/'.$sending->id.':'.$sending->createdAt)->toString()
            : ($message->uuid ?? $fallback);
        $payload = [[
            'uuid' => $id,
            ...($perSending && $message !== null ? ['messageUuid' => $message->uuid] : []),
            'subject' => $sending->subject,
            'content' => $sending->content,
            'recipientId' => $message->recipientId ?? $sending->destination,
            ...($message ? [
                'type' => $message->type,
                'tags' => json_decode($message->tags, flags: JSON_THROW_ON_ERROR),
                'metadata' => json_decode($message->metadata, flags: JSON_THROW_ON_ERROR),
            ] : []),
        ]];

        $url = ProviderConfig::required($config, 'url');
        if (in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['amqp', 'amqps'], true)) {
            $this->rabbit->publish($url, ProviderConfig::required($config, 'exchange'), $config['routingKey'] ?? $config['routing_key'] ?? '', $payload, $id);
        } else {
            $this->http->send($config, $url, $payload, 'post');
        }

        return $id;
    }
}
