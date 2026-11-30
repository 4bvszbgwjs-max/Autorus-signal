<?php

namespace App\Notifications\Senders;

use App\Notifications\DeliveryFailure;
use GuzzleHttp\Psr7\Uri;

final class RetailRocketProvider implements ChannelProvider
{
    public function __construct(private readonly ProviderHttpClient $http) {}

    public function send(array $config, object $sending, ?object $message, string $fallback): mixed
    {
        $metadata = $message ? json_decode($message->metadata, flags: JSON_THROW_ON_ERROR) : (object) [];
        $url = new Uri(ProviderConfig::required($config, 'url'));
        if (isset($metadata->campaignId) && (is_string($metadata->campaignId) || is_int($metadata->campaignId))) {
            $url = $url->withPath(rtrim($url->getPath(), '/').'/'.rawurlencode((string) $metadata->campaignId));
        }
        $apiKey = $config['apikey'] ?? $config['apiKeyValue'] ?? null;
        if (! is_string($apiKey) || $apiKey === '') {
            throw new DeliveryFailure('missing_provider_configuration');
        }
        $this->http->send($config, (string) $url, $metadata, 'get', ['apikey' => $apiKey, 'email' => $sending->destination]);

        return $fallback;
    }
}
