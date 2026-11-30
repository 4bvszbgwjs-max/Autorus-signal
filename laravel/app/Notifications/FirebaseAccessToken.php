<?php

namespace App\Notifications;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

final class FirebaseAccessToken
{
    public function __construct(private readonly ProviderHttpEndpoint $endpoint) {}

    public function get(array $account, ?string $rejected = null): string
    {
        $email = $account['client_email'] ?? null;
        $privateKey = $account['private_key'] ?? null;
        if (! is_string($email) || $email === '' || ! is_string($privateKey) || $privateKey === '') {
            throw new DeliveryFailure('invalid_firebase_credentials');
        }
        $cacheKey = 'signal:fcm-token:'.hash('sha256', json_encode([$email, $privateKey], JSON_THROW_ON_ERROR));
        $token = $this->cached($cacheKey);
        if ($token !== null && $token !== $rejected) {
            return $token;
        }

        try {
            return Cache::lock($cacheKey.':refresh', 30)->block(12, function () use ($cacheKey, $email, $privateKey, $rejected): string {
                $token = $this->cached($cacheKey);
                if ($token !== null && $token !== $rejected) {
                    return $token;
                }
                if ($rejected !== null) {
                    Cache::forget($cacheKey);
                }

                [$token, $ttl] = $this->exchange($email, $privateKey);
                if ($ttl > 0) {
                    Cache::put($cacheKey, Crypt::encryptString($token), $ttl);
                }

                return $token;
            });
        } catch (LockTimeoutException) {
            throw new DeliveryFailure('firebase_token_unavailable', retry: true);
        }
    }

    private function cached(string $cacheKey): ?string
    {
        $encrypted = Cache::get($cacheKey);
        if (is_string($encrypted)) {
            try {
                return Crypt::decryptString($encrypted);
            } catch (DecryptException) {
                // A cache entry from an older application key can be replaced.
            }
        }

        return null;
    }

    private function exchange(string $email, string $privateKey): array
    {
        $encode = static fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $now = time();
        $url = 'https://oauth2.googleapis.com/token';
        $jwt = $encode('{"alg":"RS256","typ":"JWT"}').'.'.$encode(json_encode([
            'iss' => $email,
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => $url,
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));
        $key = openssl_pkey_get_private($privateKey);
        if ($key === false || ! openssl_sign($jwt, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new DeliveryFailure('invalid_firebase_credentials');
        }
        try {
            $response = Http::asForm()->connectTimeout(3)->timeout(8)->withoutRedirecting()
                ->withOptions($this->endpoint->options('oauth2.googleapis.com', 443))->post($url, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt.'.'.$encode($signature),
                ]);
        } catch (ConnectionException) {
            throw new DeliveryFailure('firebase_token_unavailable', retry: true);
        }

        if ($response->status() === 429 || $response->serverError()) {
            throw new DeliveryFailure('firebase_token_unavailable', retry: true);
        }
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new DeliveryFailure('firebase_token_rejected');
        }
        $expiresIn = filter_var($response->json('expires_in'), FILTER_VALIDATE_INT);

        return [$token, max(0, min((int) $expiresIn, 3600) - 30)];
    }
}
