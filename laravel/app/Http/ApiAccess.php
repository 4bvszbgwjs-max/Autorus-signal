<?php

namespace App\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ApiAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::isAuthorized($request)) {
            return response()->json(['errors' => [[
                'code' => 'not_authenticated',
                'source' => 'detail',
                'message' => 'Authentication credentials were not provided or are invalid.',
            ]]], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        if ($request->isMethod('POST') || $request->isMethod('PUT') || $request->isMethod('PATCH')) {
            abort_if(strlen($request->getContent()) > JsonPayload::MAX_BYTES, 413);
        }

        return $next($request);
    }

    public static function isAuthorized(Request $request): bool
    {
        $apiToken = config('homer.api_token');
        $callback = $request->routeIs('sending.status');
        $expected = $callback ? config('homer.callback_api_token') : $apiToken;

        return is_string($expected) && $expected !== '' && (! $callback || $expected !== $apiToken)
            && hash_equals($expected, (string) $request->bearerToken());
    }
}
