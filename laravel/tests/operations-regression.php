<?php

use App\Admin\AdminAccounts;
use App\Admin\Totp;
use App\Notifications\DeliveryMetrics;
use App\Notifications\MessageIntake;
use App\Notifications\PurgeJournals;
use App\Notifications\WorkerHeartbeat;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if (! $app->environment('testing')) {
    fwrite(STDERR, "Use APP_ENV=testing with a disposable PostgreSQL database.\n");
    exit(1);
}
$ensure = static function (bool $condition, string $failure): void {
    if (! $condition) {
        throw new RuntimeException($failure);
    }
};
$dispatch = static fn (string $url) => $kernel->handle(Request::create($url, server: [
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer synthetic-operations-token',
]));

$failed = false;
DB::beginTransaction();
try {
    config(['homer.api_token' => 'synthetic-operations-token', 'session.secure' => true]);
    $https = $dispatch('https://signal.example.invalid/admin');
    $cookie = collect($https->headers->getCookies())->first(fn ($item) => $item->getName() === config('session.cookie'));
    $ensure($https->isSuccessful() && $https->headers->get('X-Frame-Options') === 'DENY'
        && str_contains((string) $https->headers->get('Content-Security-Policy'), "frame-ancestors 'none'")
        && $https->headers->get('Strict-Transport-Security') === 'max-age=31536000'
        && $https->headers->hasCacheControlDirective('no-store')
        && $cookie?->isHttpOnly() && $cookie->isSecure() && $cookie->getSameSite() === 'lax',
        'The HTTPS admin response lacks the expected headers or session cookie flags.');
    $ensure(! $dispatch('http://signal.example.invalid/admin')->headers->has('Strict-Transport-Security')
        && ! $dispatch('/ping')->headers->has('Content-Security-Policy'), 'Admin headers affected HTTP or other routes.');

    config(['homer.admin_allowed_networks' => ['192.0.2.0/24'], 'trustedproxy.proxies' => ['10.0.0.5']]);
    $from = static fn (string $ip, string $forwarded) => $kernel->handle(Request::create('/admin', server: [
        'REMOTE_ADDR' => $ip, 'HTTP_X_FORWARDED_FOR' => $forwarded, 'HTTP_X_FORWARDED_PROTO' => 'https',
    ]));
    $denied = $from('198.51.100.3', '192.0.2.9');
    $trusted = $from('10.0.0.5', '192.0.2.9');
    $ensure($denied->getStatusCode() === 403 && ! $denied->headers->has('Strict-Transport-Security')
        && $trusted->getStatusCode() === 200 && $trusted->headers->has('Strict-Transport-Security')
        && $dispatch('/ping')->getStatusCode() === 200, 'The admin allowlist accepted spoofed proxy headers or blocked allowed access.');
    config(['homer.admin_allowed_networks' => []]);

    config(['homer.readiness_workers' => ['scheduler', 'delivery', 'consumer'], 'homer.worker_heartbeat_timeout' => 30]);
    DB::table('worker_heartbeats')->delete();
    $ensure($dispatch('/ready')->getStatusCode() === 200 && $dispatch('/ready/workers')->getStatusCode() === 503,
        'Readiness did not distinguish PostgreSQL from missing workers.');
    $heartbeats = $app->make(WorkerHeartbeat::class);
    foreach (['scheduler', 'delivery', 'consumer'] as $worker) {
        $heartbeats->tick($worker);
    }
    $response = $dispatch('/ready/workers');
    $active = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    $ensure($response->isSuccessful() && $active['workers'] === ['scheduler' => true, 'delivery' => true, 'consumer' => true],
        'Fresh worker heartbeats were ignored.');
    DB::table('worker_heartbeats')->where('kind', 'consumer')->update(['seen_at' => now()->subMinute()]);
    $ensure($dispatch('/ready/workers')->getStatusCode() === 503, 'An expired worker heartbeat was accepted.');

    $ids = array_column($app->make(MessageIntake::class)->create([
        ['eventId' => 'synthetic-cursor-1'], ['eventId' => 'synthetic-cursor-2'], ['eventId' => 'synthetic-cursor-3'],
    ]), 'id');
    $list = static function (string $query) use ($dispatch, $ensure): array {
        $response = $dispatch('/api/v1/message?limit=2&'.$query);
        $ensure($response->isSuccessful(), 'The list request failed with '.$response->getStatusCode());

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    };
    DB::enableQueryLog();
    $first = $list('pagination=cursor');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    DB::flushQueryLog();
    $next = $list('cursor='.rawurlencode($first['meta']['next_cursor']));
    $back = $list('cursor='.rawurlencode($next['meta']['previous_cursor']));
    $offset = $list('page=1');
    $ensure(array_column($first['data'], 'id') === array_slice($ids, 0, 2)
        && array_column($next['data'], 'id') === [$ids[2]]
        && $first['data'] === $back['data'] && $offset['meta']['total'] === 3
        && ! collect($queries)->contains(fn (array $sql) => str_contains(strtolower($sql['query']), 'count('))
        && $dispatch('/api/v1/message?cursor=bad')->getStatusCode() === 400,
        'Cursor pagination counted rows, changed the legacy contract, or returned the wrong page.');

    $journals = $app->make(PurgeJournals::class);
    foreach (['eventlog' => ['timestamp', ['initiator' => 'fixture']], 'admin_audit' => ['occurred_at', array_fill_keys([
        'actor', 'action', 'resource',
    ], 'fixture')]] as $table => [$date, $record]) {
        foreach ([60, 35, 1] as $age) {
            DB::table($table)->insert($record + [$date => now()->subDays($age)]);
        }
    }
    config(['homer.retention_days' => ['eventlog' => 30, 'admin_audit' => 0]]);
    $expected = ['eventlog' => 1, 'admin_audit' => 0];
    $ensure($journals->batch(1, true) === $expected && DB::table('eventlog')->count() === 3
        && $journals->batch(1, false) === $expected && DB::table('eventlog')->count() === 2
        && DB::table('admin_audit')->count() === 3
        && ! DB::table('eventlog')->where('timestamp', '<', now()->subDays(50))->exists(),
        'Journal retention ignored the limit, cutoff, dry run or disabled journal.');
    config(['homer.retention_days.admin_audit' => 30]);
    $ensure($journals->batch(10, false) === ['eventlog' => 1, 'admin_audit' => 2] && DB::table('admin_audit')->count() === 1,
        'Journal retention did not preserve fresh audit entries.');

    config(['homer.rate_limit_api_token' => 2]);
    $fromIp = static fn (string $ip) => $kernel->handle(Request::create('/api/v1/channel', server: [
        'REMOTE_ADDR' => $ip, 'HTTP_AUTHORIZATION' => 'Bearer synthetic-operations-token',
    ]))->getStatusCode();
    $ensure($fromIp('192.0.2.1') === 200 && $fromIp('192.0.2.2') === 200 && $fromIp('192.0.2.3') === 429,
        'Changing the client IP reset the shared token limit.');

    config(['homer.admin_password_hash' => password_hash('synthetic-legacy', PASSWORD_BCRYPT)]);
    $login = static fn (string $password) => $kernel->handle(Request::create('/admin/login', 'POST', [
        'login' => 'untrusted-input', 'password' => $password,
    ]));
    $ensure($login('wrong-password')->isRedirect() && $login('synthetic-legacy')->isRedirect()
        && DB::table('admin_audit')->where('actor', 'anonymous')->where('action', 'login_failed')->whereNull('reference')->exists()
        && DB::table('admin_audit')->where('actor', 'legacy')->where('action', 'login')->exists()
        && ! DB::table('admin_audit')->where('actor', 'untrusted-input')->exists(), 'Login audit did not record attempts safely.');

    $metrics = $app->make(DeliveryMetrics::class);
    $metrics->refresh();
    DB::table('messages')->where('id', $ids[0])->update(['status' => 8]);
    DB::enableQueryLog();
    $snapshot = $metrics->counts(true);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    DB::flushQueryLog();
    $ensure(($snapshot['messages'][0] ?? 0) === 3 && ($metrics->counts(false)['messages'][8] ?? 0) === 1
        && ! collect($queries)->contains(fn (array $sql) => str_contains(strtolower($sql['query']), 'group by')),
        'Snapshot reads ran the historical aggregates or did not keep a consistent copy.');

    $accounts = $app->make(AdminAccounts::class);
    $accounts->save(['login' => 'mfa-fixture', 'role' => 'admin', 'active' => true,
        'password' => 'synthetic-admin', 'password_confirmation' => 'synthetic-admin'], 'console');
    $secret = $accounts->setTotp('mfa-fixture', true);
    $newRequest = static function (): Request {
        $request = Request::create('/admin');
        $request->setLaravelSession(new \Illuminate\Session\Store('mfa-test', new \Illuminate\Session\ArraySessionHandler(1)));

        return $request;
    };
    $admin = $newRequest();
    $code = Totp::code($secret, intdiv(now()->timestamp, 30));
    $ensure(Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1) === '287082'
        && ! $accounts->authenticate($admin, 'mfa-fixture', 'synthetic-admin')
        && $accounts->authenticate($admin, 'mfa-fixture', 'synthetic-admin', $code)
        && ! $accounts->authenticate($newRequest(), 'mfa-fixture', 'synthetic-admin', $code)
        && ! property_exists($accounts->identity($admin), 'totp_secret'),
        'Authenticator enrollment, code validation, replay protection or secret masking failed.');
    $accounts->setTotp('mfa-fixture', false);
    config(['homer.admin_require_mfa' => true]);
    $ensure($accounts->identity($admin) === null && ! $accounts->authenticate($newRequest(), 'mfa-fixture', 'synthetic-admin'),
        'MFA policy or session revocation did not apply.');

    echo "PASS admin security, MFA, worker readiness, cursor pagination, journal retention and metric snapshots\n";
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, $error->getMessage().PHP_EOL);
} finally {
    DB::rollBack();
}
exit($failed ? 1 : 0);
