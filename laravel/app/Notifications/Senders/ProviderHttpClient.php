<?php

namespace App\Notifications\Senders;

use App\Notifications\DeliveryFailure;
use App\Notifications\ProviderHttpEndpoint;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class ProviderHttpClient
{
    public function __construct(private readonly ProviderHttpEndpoint $endpoint) {}

    public function send(array $config, string $url, array|object $data, string $default, array $query = []): Response
    {
        $uri = new Uri($url);
        $method = strtoupper($config['method'] ?? $default);
        $host = rtrim($uri->getHost(), '.');
        $headers = $config['headers'] ?? [];
        if (! in_array($uri->getScheme(), ['http', 'https'], true) || $host === ''
            || ! is_array($headers) || array_key_exists('host', array_change_key_case($headers))
            || ! in_array($method, ['GET', 'POST', 'PATCH', 'PUT'], true)) {
            throw new DeliveryFailure('invalid_http_configuration');
        }

        $uri = $uri->withHost($host);
        $request = Http::connectTimeout(3)->timeout(8)->withoutRedirecting()->withHeaders($headers);
        if ($uri->getUserInfo() !== '') {
            [$user, $password] = array_pad(explode(':', $uri->getUserInfo(), 2), 2, '');
            $request = $request->withBasicAuth(rawurldecode($user), rawurldecode($password));
            $uri = $uri->withUserInfo('');
        }
        $options = $this->endpoint->options($host, $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80));
        $options['json'] = $data;
        if ($query !== []) {
            parse_str($uri->getQuery(), $configuredQuery);
            $options['query'] = [...$configuredQuery, ...$query];
        }

        try {
            $response = $request->send($method, (string) $uri, $options);
        } catch (ConnectionException) {
            throw new DeliveryFailure('provider_outcome_unknown', uncertain: true);
        }

        if ($response->status() === 429) {
            throw new DeliveryFailure('provider_rate_limited', retry: true);
        }
        if (! $response->successful()) {
            throw new DeliveryFailure('provider_http_'.$response->status(), uncertain: $response->serverError());
        }

        return $response;
    }
}
