<?php

namespace App\Notifications\Senders;

use App\Notifications\DeliveryFailure;
use App\Notifications\FirebaseAccessToken;
use Illuminate\Http\Client\Response;

final class FirebaseProvider implements ChannelProvider
{
    public function __construct(private readonly ProviderHttpClient $http, private readonly FirebaseAccessToken $firebaseTokens) {}

    public function send(array $config, object $sending, ?object $message, string $fallback): mixed
    {
        $score = $config['score'] ?? '3x1';
        $clickAction = $config['clickAction'] ?? 'arus_notification';
        if (! is_string($score) || ! is_string($clickAction)) {
            throw new DeliveryFailure('invalid_firebase_configuration');
        }
        if (isset($config['serviceAccount'])) {
            $account = $config['serviceAccount'];
            if (! is_array($account)) {
                throw new DeliveryFailure('invalid_firebase_credentials');
            }
            $project = rawurlencode(ProviderConfig::required($account, 'project_id'));
            $url = "https://fcm.googleapis.com/v1/projects/$project/messages:send";
            $payload = [
                'message' => [
                    'token' => $sending->destination,
                    'notification' => ['title' => $sending->subject, 'body' => $sending->content ?? ''],
                    'data' => ['score' => $score],
                    'android' => ['ttl' => '3600s', 'priority' => 'HIGH', 'notification' => ['click_action' => $clickAction]],
                ],
            ];
            $send = fn (string $token): Response => $this->http->send(
                ['headers' => ['Authorization' => 'Bearer '.$token]], $url, $payload, 'post',
            );
            $token = $this->firebaseTokens->get($account);
            try {
                $response = $send($token);
            } catch (DeliveryFailure $failure) {
                if ($failure->getMessage() !== 'provider_http_401') {
                    throw $failure;
                }
                // A 401 rejected the request before delivery. Refresh and retry once.
                $token = $this->firebaseTokens->get($account, $token);
                $response = $send($token);
            }
            $response = $response->json();

            return $response['name'] ?? null;
        }

        // Legacy-format payload is for an explicitly configured compatible gateway.
        $response = $this->http->send($config, ProviderConfig::required($config, 'url'), [
            'to' => $sending->destination,
            'priority' => 10,
            'time_to_live' => 3600,
            'data' => ['score' => $score, 'title' => $sending->subject, 'body' => $sending->content],
            'notification' => ['title' => $sending->subject, 'body' => $sending->content, 'sound' => 'default', 'click_action' => $clickAction],
        ], 'post')->json();
        if (! is_array($response)) {
            throw new DeliveryFailure('firebase_result_unknown', uncertain: true);
        }
        if (($response['failure'] ?? 0) > 0 || isset($response['results'][0]['error'])) {
            throw new DeliveryFailure('firebase_rejected');
        }

        return $response['results'][0]['message_id'] ?? $fallback;
    }
}
