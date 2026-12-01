<?php

use App\Notifications\DeliverSendings;
use App\Notifications\Directory;
use App\Notifications\MessageIntake;
use App\Notifications\NotificationRecords;
use App\Notifications\PurgeExpired;
use App\Notifications\Resource;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || DB::table('messages')->exists() || DB::table('sendings')->exists()) {
    fwrite(STDERR, "Use an empty test database with background workers stopped.\n");
    exit(1);
}

$primary = DB::getDefaultConnection();
$peer = 'delivery_concurrency_peer';
config(['database.connections.'.$peer => config('database.connections.'.$primary)]);
DB::connection($peer)->statement("SET statement_timeout = '3s'");
$other = static function (callable $operation) use ($peer, $primary): mixed {
    DB::setDefaultConnection($peer);
    try {
        return $operation();
    } finally {
        DB::setDefaultConnection($primary);
    }
};
$ensure = static function (bool $condition, string $failure): void {
    if (! $condition) {
        throw new RuntimeException($failure);
    }
};

$url = 'https://public.provider.invalid/cancel-race';
config(['homer.provider_http_hosts' => ['public.provider.invalid']]);
$delivery = $app->make(DeliverSendings::class);
$intake = $app->make(MessageIntake::class);
$records = $app->make(NotificationRecords::class);
$purge = $app->make(PurgeExpired::class);
$channel = 'test-delivery-concurrency';
$eventPrefix = 'delivery-concurrency-'.Str::uuid().'-';
$fixture = static function (string $key, bool $expired) use ($intake, $records, $channel, $eventPrefix): array {
    $parent = $intake->create([['eventId' => $eventPrefix.$key, 'expire' => $expired ? now()->subMinute() : now()->addMinute()]])[0]['id'];
    $child = $records->saveSending([
        'channel' => $channel, 'message' => $parent, 'content' => 'Synthetic only', 'destination' => 'synthetic',
        'expire' => now()->addHour(),
    ])['id'];

    return [$parent, $child];
};

$failed = false;
try {
    $app->make(Directory::class)->save(Resource::Channel, [
        'code' => $channel, 'sender' => 'smsIdgtl', 'name' => 'Concurrency test', 'config' => ['url' => $url],
    ]);
    Http::preventStrayRequests();

    foreach ([false, true] as $expired) {
        [$parent, $child] = $fixture($expired ? 'purge-won' : 'delete-won', $expired);
        DB::transaction(static function () use ($expired, $parent, $records, $purge, $other, $delivery, $ensure): void {
            if ($expired) {
                $ensure($purge->batch(10) === 1, 'The purge did not pick the expired parent.');
            } else {
                $records->delete(Resource::Message, $parent);
            }
            $ensure($other(fn () => $delivery->batch(1)) === 0, 'A worker crossed a locked sending.');
        });
        $ensure($delivery->batch(1) === 0, 'A worker picked a removed or cancelled sending after commit.');
        $row = DB::table('sendings')->find($child);
        $ensure($expired ? $row === null : $row?->deliveryError === 'message_deleted', 'Unexpected sending after removal.');
    }

    [$parent, $child] = $fixture('claim-won', true);
    Http::fake([$url => static function () use ($parent, $other, $records, $purge, $delivery, $ensure) {
        $other(static function () use ($parent, $records, $purge, $delivery, $ensure): void {
            try {
                $records->delete(Resource::Message, $parent);
                throw new RuntimeException('Deletion unexpectedly accepted a claimed sending.');
            } catch (HttpExceptionInterface $error) {
                $ensure($error->getStatusCode() === 409, 'Deletion did not return 409 for an active claim.');
            }
            $ensure($purge->batch(10) === 0, 'Purge removed a sending while the provider call was active.');
            $ensure($delivery->batch(1) === 0, 'A second worker claimed the same sending.');
        });

        return Http::response(['items' => [['messageUuid' => 'synthetic-concurrency']]]);
    }]);
    $ensure($delivery->batch(1) === 1, 'The worker did not acquire the sending.');
    $row = DB::table('sendings')->find($child);
    $ensure($row?->uuid === 'synthetic-concurrency' && $row->status === 3 && $row->attempts === 1
        && Http::recorded()->count() === 1, 'The sending was not completed exactly once.');
    $ensure($purge->batch(10) === 1 && DB::table('sendings')->find($child) === null, 'Purge did not recover after delivery.');

    echo "PASS PostgreSQL delivery, deletion and purge lock ordering\n";
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, $error->getMessage().PHP_EOL);
} finally {
    DB::table('sendings')->where('channel', $channel)->delete();
    DB::table('messages')->whereIn('eventId', [$eventPrefix.'purge-won', $eventPrefix.'delete-won', $eventPrefix.'claim-won'])->delete();
    DB::table('channels')->where('code', $channel)->delete();
    DB::disconnect($peer);
}

exit($failed ? 1 : 0);
