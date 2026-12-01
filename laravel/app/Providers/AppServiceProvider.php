<?php

namespace App\Providers;

use App\Http\ApiAccess;
use App\Http\RecordCursor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        CursorPaginator::currentCursorResolver(static fn (string $name) => RecordCursor::decode(request()->query($name)));
        RateLimiter::for('signal-api', function (Request $request): Limit|array {
            $bucket = $request->routeIs('sending.status') ? 'callback' : 'api';
            $authorized = ApiAccess::isAuthorized($request);
            $limit = config('homer.rate_limit_'.($authorized ? $bucket : 'unauthenticated'));
            $access = $authorized ? 'authorized' : 'rejected';

            $limits = $limit === 0 ? [] : [Limit::perMinute($limit)->by($bucket.':'.$access.':'.$request->ip())];
            $tokenLimit = config('homer.rate_limit_'.$bucket.'_token');
            if ($authorized && $tokenLimit > 0) {
                $fingerprint = hash('sha256', (string) $request->bearerToken());
                $limits[] = Limit::perMinute($tokenLimit)->by($bucket.':token:'.$fingerprint);
            }

            return $limits === [] ? Limit::none() : $limits;
        });
    }
}
