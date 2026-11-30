<?php

namespace App\Providers;

use App\Http\ApiAccess;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('signal-api', function (Request $request): Limit {
            $bucket = $request->routeIs('sending.status') ? 'callback' : 'api';
            $authorized = ApiAccess::isAuthorized($request);
            $limit = config('homer.rate_limit_'.($authorized ? $bucket : 'unauthenticated'));
            $access = $authorized ? 'authorized' : 'rejected';

            return $limit === 0 ? Limit::none() : Limit::perMinute($limit)->by($bucket.':'.$access.':'.$request->ip());
        });
    }
}
