<?php

namespace App\Http;

use Illuminate\Pagination\Cursor;

final class RecordCursor
{
    public static function decode(mixed $token): ?Cursor
    {
        if (! is_string($token) || strlen($token) > 200 || ! preg_match('/\A[A-Za-z0-9_-]+\z/', $token)) {
            return null;
        }

        $payload = base64_decode(strtr($token, '-_', '+/'), true);
        $data = $payload === false ? null : json_decode($payload, true);
        if (! is_array($data) || count($data) !== 2 || ! is_int($data['id'] ?? null) || $data['id'] < 1
            || ! is_bool($data['_pointsToNextItems'] ?? null)) {
            return null;
        }

        return new Cursor(['id' => $data['id']], $data['_pointsToNextItems']);
    }
}
