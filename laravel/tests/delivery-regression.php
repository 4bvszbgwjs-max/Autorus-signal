<?php

use App\Notifications\DeliveryFailure;
use App\Notifications\MarketingDelivery;
use App\Notifications\MarketingOptOutLink;
use App\Notifications\PrepareSendings;
use App\Notifications\ProviderAmqpEndpoint;
use App\Notifications\ProviderDns;
use App\Notifications\ProviderHttpEndpoint;
use App\Notifications\Providers;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Request as ProviderRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if (! $app->environment('testing')) {
    fwrite(STDERR, "Use APP_ENV=testing with a migrated test PostgreSQL database.\n");
    exit(1);
}

$token = Str::random(32);
$callbackToken = Str::random(32);
config(['homer.api_token' => $token, 'homer.callback_api_token' => $callbackToken, 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);

$request = function (string $method, string $path, array $payload, int $expected, ?string $credential = null, array $headers = []) use ($kernel, $token, $callbackToken): array {
    $request = Request::create('/api/v1/'.$path, $method, server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.($credential ?? ($path === 'sending/status' ? $callbackToken : $token)),
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
    ] + $headers, content: json_encode($payload, JSON_THROW_ON_ERROR));
    $response = $kernel->handle($request);
    if ($response->getStatusCode() !== $expected) {
        throw new RuntimeException("$method $path expected HTTP $expected, got ".$response->getStatusCode());
    }

    return $response->getContent() === '' ? [] : json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
};

$createChannel = function (string $sender = 'smsIdgtl') use ($request): string {
    $code = 'review-'.Str::lower(Str::random(10));
    $request('POST', 'channel', ['code' => $code, 'name' => 'Regression channel', 'sender' => $sender], 201);

    return $code;
};

$cases = [
    'payload limits and independent API throttles' => function () use ($request, $kernel, $token, $callbackToken): void {
        $request('POST', 'message', ['content' => str_repeat('я', 131073)], 400);
        $request('POST', 'message', ['metadata' => ['data' => str_repeat('a', 4 * 1024 * 1024)]], 413);
        $send = function (string $method, string $path, string $token, string $body = '', string $forwardedFor = '198.51.100.1') use ($kernel): int {
            return $kernel->handle(Request::create('/api/v1/'.$path, $method, server: [
                'REMOTE_ADDR' => '192.0.2.128', 'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'HTTP_X_FORWARDED_FOR' => $forwardedFor,
                'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            ], content: $body))->getStatusCode();
        };
        $settings = ['homer.rate_limit_api', 'homer.rate_limit_callback', 'homer.rate_limit_unauthenticated', 'trustedproxy.proxies'];
        $previous = config()->getMany($settings);
        config(array_combine($settings, [1, 1, 1, []]));
        try {
            if ($send('GET', 'channel', 'invalid') !== 401
                || $send('GET', 'channel', 'another-invalid', forwardedFor: '198.51.100.2') !== 429
                || $send('GET', 'channel', $token) !== 200
                || $send('GET', 'channel', $token, forwardedFor: '198.51.100.2') !== 429
                || $send('PATCH', 'sending/status', $callbackToken, '[]') !== 200
                || $send('PATCH', 'sending/status', $callbackToken, '[]') !== 429) {
                throw new RuntimeException('Authenticated and rejected requests did not use independent limits.');
            }
            config(['trustedproxy.proxies' => ['192.0.2.0/24']]);
            if ($send('GET', 'channel', $token) !== 200 || $send('GET', 'channel', $token) !== 429
                || $send('GET', 'channel', $token, forwardedFor: '198.51.100.2') !== 200) {
                throw new RuntimeException('Clients behind a trusted proxy did not get independent limits.');
            }
        } finally {
            config($previous);
        }
    },
    'metrics token protects live delivery statistics when configured' => function () use ($kernel): void {
        config(['homer.metrics_token' => 'monitor-fixture']);
        try {
            $anonymous = $kernel->handle(Request::create('/metrics'));
            $authorized = $kernel->handle(Request::create('/metrics', server: ['HTTP_AUTHORIZATION' => 'Bearer monitor-fixture']));
            if ($anonymous->getStatusCode() !== 401 || $anonymous->headers->get('WWW-Authenticate') !== 'Bearer'
                || $authorized->getStatusCode() !== 200) {
                throw new RuntimeException('The configured token did not protect metrics.');
            }
        } finally {
            config(['homer.metrics_token' => null]);
        }
    },
    'message intake batches inserts and reports duplicate events' => function () use ($request): void {
        $rows = array_map(fn (int $i) => ['eventId' => 'bulk.review.'.$i, 'subject' => 'Fixture'], range(1, 501));
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $request('POST', 'message', [...$rows, $rows[0]], 200);
            $inserts = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_starts_with($sql, 'insert into messages'))->count();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        if ($inserts !== 3 || array_column($response['data'], 'eventId') !== array_column($rows, 'eventId')
            || $response['meta'] !== ['submitted' => 502, 'created' => 501, 'duplicates' => 1]) {
            throw new RuntimeException('Batched intake changed ordering, deduplication, or insert count.');
        }
        $request('POST', 'message', [
            ['eventId' => 'bulk-rollback'],
            ['eventId' => 'bulk-conflict', 'uuid' => $response['data'][0]['uuid']],
        ], 400);
        if (DB::table('messages')->where('eventId', 'bulk-rollback')->exists()) {
            throw new RuntimeException('An invalid UUID did not roll back earlier inserts.');
        }
    },
    'sparse notification batches return records in request order' => function () use ($request): void {
        $created = $request('POST', 'message', [
            ['content' => 'First'],
            ['eventId' => 'sparse-batch-event', 'content' => 'Second'],
            ['shortContent' => 'Third'],
        ], 200)['data'];
        $labels = array_map(fn (array $row) => $row['content'] ?: $row['shortContent'], $created);
        if ($labels !== ['First', 'Second', 'Third'] || $created[1]['eventId'] !== 'sparse-batch-event') {
            throw new RuntimeException('Mixed-field validation reordered the accepted records.');
        }
    },
    'manual sending requests can be retried without creating duplicates' => function () use ($request, $createChannel): void {
        $channel = $createChannel();
        $payload = ['channel' => $channel, 'content' => 'Synthetic', 'destination' => 'fixture'];
        $headers = ['HTTP_IDEMPOTENCY_KEY' => 'sms:request-'.Str::uuid()];
        $request('POST', 'sending', ['content' => 'Missing channel'], 400, headers: $headers);
        $created = $request('POST', 'sending', $payload, 201, headers: $headers)['data'];
        $replay = $request('POST', 'sending', array_reverse($payload, true), 200, headers: $headers)['data'];
        $request('POST', 'sending', array_replace($payload, ['content' => 'Different']), 409, headers: $headers);
        $request('POST', 'sending', $payload, 400, headers: ['HTTP_IDEMPOTENCY_KEY' => 'invalid header']);
        if ($replay['id'] !== $created['id'] || DB::table('sendings')->where('channel', $channel)->count() !== 1) {
            throw new RuntimeException('Replaying a manual request created a second sending.');
        }
        $request('DELETE', 'sending/'.$created['id'], [], 204);
        $request('POST', 'sending', $payload, 410, headers: $headers);
        $new = $request('POST', 'sending', $payload, 201, headers: ['HTTP_IDEMPOTENCY_KEY' => 'sms:request-'.Str::uuid()])['data'];
        if ($new['id'] === $created['id'] || DB::table('sendings')->where('channel', $channel)->count() !== 1) {
            throw new RuntimeException('A deleted request was recreated or a separate manual request was blocked.');
        }
    },
    'Telegram routing uses a chat ID and event log includes level' => function () use ($app, $request, $createChannel): void {
        $telegram = $createChannel('telegram');
        $request('POST', 'recipient', ['phone' => 'test-telegram-phone'], 201);
        $first = $request('POST', 'message', ['recipientId' => 'test-telegram-phone', 'channels' => [$telegram]], 200)['data'][0];
        $app->make(PrepareSendings::class)->batch(100);
        $recipient = $request('GET', 'recipient?phone=test-telegram-phone', [], 200)['data'][0];
        $request('PATCH', 'recipient/'.$recipient['id'], ['telegramChatId' => '-100123456789'], 200);
        $second = $request('POST', 'message', ['recipientId' => 'test-telegram-phone', 'channels' => [$telegram]], 200)['data'][0];
        $app->make(PrepareSendings::class)->batch(100);
        if (DB::table('sendings')->where('message', $first['id'])->exists()
            || DB::table('sendings')->where('message', $second['id'])->value('destination') !== '-100123456789') {
            throw new RuntimeException('Telegram routing used the phone or ignored the chat ID.');
        }
        DB::table('eventlog')->insert(['timestamp' => now(), 'initiator' => 'fixture', 'event' => 'synthetic', 'level' => 40]);
        $entries = $request('GET', 'eventlog?level=40', [], 200)['data'];
        if (count($entries) !== 1 || $entries[0]['level'] !== 40) {
            throw new RuntimeException('The filtered event log omitted its level.');
        }
    },
    'channel and recipient credentials' => function () use ($request): void {
        $channel = 'review-'.Str::lower(Str::random(10));
        $createdChannel = $request('POST', 'channel', [
            'code' => $channel, 'name' => 'Regression test', 'sender' => 'smsIdgtl',
            'config' => ['token' => 'synthetic-channel-credential'],
        ], 201)['data'];
        $storedConfig = fn () => DB::table('channels')->where('code', $channel)->value('config');
        $ciphertext = $storedConfig();
        if (! array_key_exists('config', $createdChannel) || $createdChannel['config'] !== []
            || str_contains($ciphertext, 'synthetic-channel-credential')) {
            throw new RuntimeException('Channel credentials were not masked and encrypted.');
        }
        $request('PATCH', 'channel/'.$channel, ['config' => (object) []], 200);
        if ($storedConfig() !== $ciphertext) {
            throw new RuntimeException('Saving a masked channel cleared its stored configuration.');
        }
        $request('PATCH', 'channel/'.$channel, ['config' => null], 200);
        if (Crypt::decryptString($storedConfig()) !== '{}') {
            throw new RuntimeException('An explicit clear did not remove the channel configuration.');
        }

        $phone = Str::random(16);
        $recipient = $request('POST', 'recipient', [
            'phone' => $phone, 'applicationFirebaseToken' => 'synthetic-push-token',
        ], 201)['data'];
        $recipientPath = 'recipient/'.$recipient['id'];
        $storedToken = fn () => DB::table('recipients')->where('id', $recipient['id'])->value('applicationFirebaseToken');
        if (($recipient['applicationFirebaseToken'] ?? null) !== '') {
            throw new RuntimeException('The response did not mask the Firebase token.');
        }
        $request('PATCH', $recipientPath, $recipient, 200);
        $request('PATCH', 'recipient/bulk/upsert', [['phone' => $phone, 'applicationFirebaseToken' => '']], 200);
        if ($storedToken() !== 'synthetic-push-token') {
            throw new RuntimeException('Saving a masked recipient cleared its stored token.');
        }
        $request('PATCH', $recipientPath, ['applicationFirebaseToken' => null], 200);
        if ($storedToken() !== null) {
            throw new RuntimeException('An explicit clear did not remove the Firebase token.');
        }
    },
    'bulk recipients preserve sparse fields and request order' => function () use ($request): void {
        $existing = $request('POST', 'recipient', [
            'phone' => 'batch-existing', 'name' => 'Retain', 'email' => 'old@example.invalid',
            'isConfirmed' => true, 'applicationFirebaseToken' => 'synthetic-push-token',
        ], 201)['data'];
        $createdAt = now()->subDay();
        DB::table('recipients')->where('id', $existing['id'])->update(['createdAt' => $createdAt]);

        $rows = [
            ['phone' => 'batch-first', 'name' => 'First'],
            ['phone' => 'batch-existing', 'email' => null, 'applicationFirebaseToken' => ''],
            ['phone' => 'batch-second', 'name' => 'Second'],
            ['phone' => 'batch-third', 'name' => 'Third'],
        ];
        [$first, $updated, $second, $third] = $request('PATCH', 'recipient/bulk/upsert', $rows, 200)['data'];
        $stored = DB::table('recipients')->where('id', $existing['id'])->first();
        if ([$first['phone'], $updated['phone'], $second['phone'], $third['phone']] !== array_column($rows, 'phone')
            || ! ($first['id'] < $second['id'] && $second['id'] < $third['id'])
            || $first['isSubscribe'] !== false || $updated['id'] !== $existing['id']
            || $updated['name'] !== 'Retain' || $updated['email'] !== null || $updated['isConfirmed'] !== true
            || $updated['applicationFirebaseToken'] !== '' || $stored->applicationFirebaseToken !== 'synthetic-push-token'
            || ! Carbon::parse($stored->createdAt)->equalTo($createdAt->copy()->startOfSecond())) {
            throw new RuntimeException('Bulk upsert altered a default, an omitted field, or the request order.');
        }
        $request('PATCH', 'recipient/bulk/upsert', [['phone' => 'batch-existing', 'applicationFirebaseToken' => null]], 200);
        if (DB::table('recipients')->where('id', $existing['id'])->value('applicationFirebaseToken') !== null) {
            throw new RuntimeException('Bulk upsert did not clear an explicitly null token.');
        }
        $request('PATCH', 'recipient/bulk/upsert', [
            ['phone' => 'batch-rollback'], ['phone' => 'batch-invalid', 'name' => []],
        ], 400);
        if (DB::table('recipients')->where('phone', 'batch-rollback')->exists()) {
            throw new RuntimeException('Invalid recipient batch wrote a partial result.');
        }
    },
    'homogeneous recipient batch uses one write query' => function () use ($request): void {
        $rows = array_map(
            fn (int $index): array => ['phone' => 'recipient-'.(1000 - $index), 'name' => 'Synthetic '.$index],
            range(1, 1000),
        );
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $request('PATCH', 'recipient/bulk/upsert', $rows, 200);
            $queries = array_values(array_filter(DB::getQueryLog(),
                fn (array $query) => str_starts_with(strtolower($query['query']), 'insert into "recipients"')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        if (count($queries) !== 1 || ! str_ends_with(strtolower($queries[0]['query']), ' returning *')
            || array_column($response['data'], 'phone') !== array_column($rows, 'phone')) {
            throw new RuntimeException('Homogeneous recipient batch did not return all rows in one query.');
        }
    },
    'status write permissions and pagination' => function () use ($request, $createChannel, $token, $callbackToken): void {
        $channel = $createChannel();
        $message = $request('POST', 'message', ['recipientId' => 'synthetic-recipient'], 200)['data'][0];
        $request('POST', 'message', ['status' => 8], 400);
        $request('POST', 'message', [['status' => null], ['subject' => 'Synthetic batch']], 400);
        $page = $request('GET', 'message?limit=1', [], 200);
        if ($message['status'] !== 0 || $page['meta']['limit'] !== 1 || count($page['data']) !== 1) {
            throw new RuntimeException('New notifications or explicit page size violate the API contract.');
        }
        $request('PATCH', 'message/'.$message['id'], ['status' => 3], 400);
        $request('PUT', 'message/'.$message['id'], ['status' => null], 400);
        $request('POST', 'sending', ['channel' => $channel, 'content' => 'Synthetic', 'status' => 3], 400);
        $sending = $request('POST', 'sending', ['channel' => $channel, 'content' => 'Synthetic'], 201)['data'];
        $request('PATCH', 'sending/'.$sending['id'], ['status' => 3], 400);
        $request('PUT', 'sending/'.$sending['id'], ['channel' => $channel, 'content' => 'Synthetic', 'status' => 3], 400);
        $request('PATCH', 'sending/status', ['uuid' => 'synthetic', 'status' => 'delivered'], 401, credential: $token);
        $request('GET', 'message?limit=1', [], 401, credential: $callbackToken);
        config(['homer.callback_api_token' => $token]);
        try {
            $request('PATCH', 'sending/status', ['uuid' => 'synthetic', 'status' => 'delivered'], 401, credential: $token);
        } finally {
            config(['homer.callback_api_token' => $callbackToken]);
        }
        if ($request('GET', 'sending/'.$sending['id'], [], 200)['data']['status'] !== 0
            || $request('GET', 'message/'.$message['id'], [], 200)['data']['status'] !== 0) {
            throw new RuntimeException('A rejected status mutation changed persisted data.');
        }
    },
    'provider callbacks, aggregate statuses and channel history' => function () use ($request, $createChannel): void {
        $channel = $createChannel();
        $message = $request('POST', 'message', ['recipientId' => 'synthetic-recipient'], 200)['data'][0];
        DB::table('messages')->where('id', $message['id'])->update(['status' => 1]);
        $providerId = (string) Str::uuid();
        $sending = $request('POST', 'sending', [
            'channel' => $channel,
            'message' => $message['id'],
            'uuid' => $providerId,
            'content' => 'Synthetic message',
            'destination' => 'synthetic-recipient',
        ], 201)['data'];
        $row = DB::table('sendings')->where('id', $sending['id']);
        (clone $row)->update(['status' => 2, 'claimedAt' => now()]);

        $request('PATCH', 'sending/status', ['uuid' => $providerId, 'status' => 'delivered'], 409);
        $request('DELETE', 'channel/'.$channel, [], 204);
        $request('PATCH', 'channel/'.$channel, ['isDeleted' => false], 200);
        $request('PATCH', 'message/'.$message['id'], ['isDeleted' => true], 409);
        if ((int) (clone $row)->value('status') !== 2 || (clone $row)->value('claimedAt') === null) {
            throw new RuntimeException('A provider callback changed a sending held by the worker.');
        }

        (clone $row)->update(['status' => 3, 'claimedAt' => null]);
        foreach ([0, 1, 2] as $queueStatus) {
            $request('PATCH', 'sending/status', ['uuid' => $providerId, 'status' => $queueStatus], 400);
        }
        $request('PATCH', 'sending/status', [
            ['uuid' => $providerId, 'status' => 'delivered'],
            ['uuid' => $providerId, 'status' => 1],
        ], 400);
        if ((int) (clone $row)->value('status') !== 3) {
            throw new RuntimeException('A rejected callback changed a sent record.');
        }
        $request('PATCH', 'sending/status', ['uuid' => $providerId, 'status' => 'delivered'], 200);
        $request('PATCH', 'sending/status', ['uuid' => $providerId, 'status' => 'sent'], 200);
        if ((int) (clone $row)->value('status') !== 7 || (int) DB::table('messages')->where('id', $message['id'])->value('status') !== 7) {
            throw new RuntimeException('The late callback regressed the sending or its parent.');
        }

        $otherChannel = $channel.'-other';
        $request('POST', 'channel', ['code' => $otherChannel, 'name' => 'Other channel', 'sender' => 'smsIdgtl'], 201);
        $other = $request('POST', 'sending', [
            'channel' => $otherChannel, 'uuid' => $providerId, 'content' => 'Synthetic collision',
        ], 201)['data'];
        DB::table('sendings')->where('id', $other['id'])->update(['status' => 3]);
        $request('PATCH', 'sending/status', ['uuid' => $providerId, 'status' => 'delivered'], 409);
        $request('PATCH', 'sending/status', ['uuid' => $providerId, 'channel' => $otherChannel, 'status' => 'delivered'], 200);
        if ((int) DB::table('sendings')->where('id', $other['id'])->value('status') !== 7) {
            throw new RuntimeException('A channel-scoped callback did not update its sending.');
        }
        $scoped = ['uuid' => $providerId, 'channel' => $otherChannel];
        $request('PATCH', 'sending/status', [$scoped + ['status' => 8], ['uuid' => $providerId, 'status' => 7]], 409);
        if (DB::table('sendings')->where('id', $other['id'])->value('status') !== 7) {
            throw new RuntimeException('An ambiguous callback did not reject the entire batch.');
        }
        $duplicateBatch = $request('PATCH', 'sending/status', [
            $scoped + ['status' => 7],
            $scoped + ['status' => 3],
            $scoped + ['status' => 8],
            $scoped + ['status' => 7],
            $scoped + ['status' => 8],
        ], 200)['data'];
        if (array_column($duplicateBatch, 'status') !== [7, 8, 8]
            || DB::table('sendings')->where('id', $other['id'])->value('status') !== 8) {
            throw new RuntimeException('Repeated callbacks were not applied in input order.');
        }

        foreach ([4, 5, 6] as $failure) {
            $parent = $request('POST', 'message', ['subject' => 'Status rollup'], 200)['data'][0];
            DB::table('messages')->where('id', $parent['id'])->update(['status' => 1]);
            $child = ['message' => $parent['id'], 'content' => 'Multi-channel notification'];
            $first = $request('POST', 'sending', $child + ['channel' => $channel], 201)['data'];
            $failureUuid = (string) Str::uuid();
            $second = $request('POST', 'sending', $child + ['channel' => $otherChannel, 'uuid' => $failureUuid], 201)['data'];
            DB::table('sendings')->whereIn('id', [$first['id'], $second['id']])->update(['status' => 3]);
            $request('PATCH', 'sending/status', ['uuid' => $failureUuid, 'status' => $failure], 200);
            if ((int) DB::table('messages')->where('id', $parent['id'])->value('status') !== $failure) {
                throw new RuntimeException('A successful channel masked a failed or expired channel.');
            }
        }
        (clone $row)->update(['status' => 8]);
        $request('DELETE', 'channel/'.$channel, [], 204);
        if ($request('GET', 'sending/'.$sending['id'], [], 200)['data']['status'] !== 8
            || ! $request('GET', 'channel/'.$channel, [], 200)['data']['isDeleted']) {
            throw new RuntimeException('Disabling a channel altered archived delivery history.');
        }
        try {
            DB::transaction(fn () => DB::table('channels')->where('code', $channel)->delete());
            throw new RuntimeException('The database allowed physical deletion of a channel with history.');
        } catch (\Illuminate\Database\QueryException $error) {
            if (($error->errorInfo[0] ?? null) !== '23503') {
                throw $error;
            }
        }
    },
    'deleting sendings refreshes the parent' => function () use ($request, $createChannel): void {
        $failedChannel = $createChannel();
        $sentChannel = $createChannel();
        $parent = $request('POST', 'message', ['subject' => 'Deletion rollup'], 200)['data'][0];
        $id = $parent['id'];
        $child = ['message' => $id, 'content' => 'Synthetic delivery'];
        $sent = $request('POST', 'sending', $child + ['channel' => $sentChannel], 201)['data'];
        $failed = $request('POST', 'sending', $child + ['channel' => $failedChannel], 201)['data'];
        DB::table('sendings')->where('id', $sent['id'])->update(['status' => 3]);
        DB::table('sendings')->where('id', $failed['id'])->update(['status' => 4]);
        DB::table('messages')->where('id', $id)->update(['status' => 4]);
        $request('DELETE', 'sending/'.$failed['id'], [], 204);
        $request('DELETE', 'sending/'.$failed['id'], [], 404);
        if (DB::table('messages')->where('id', $id)->value('status') !== 3) {
            throw new RuntimeException('Removing a failed sending did not reveal the remaining successful sending.');
        }

        DB::table('sendings')->where('id', $sent['id'])->update(['claimedAt' => now()]);
        $request('PATCH', 'sending/bulk/remove', ['id' => $sent['id']], 409);
        DB::table('sendings')->where('id', $sent['id'])->update(['claimedAt' => null]);
        $request('PATCH', 'sending/bulk/remove', [['id' => $sent['id']]], 200);
        $request('PATCH', 'sending/bulk/remove', [['id' => $sent['id']]], 200);
        if (DB::table('messages')->where('id', $id)->value('status') !== 4
            || DB::table('sendings')->where('message', $id)->exists()) {
            throw new RuntimeException('Removing the last sending kept the notification in a sent state.');
        }
    },
    'moving or marking a sending refreshes affected notifications' => function () use ($app, $request, $createChannel): void {
        $channel = $createChannel();
        $source = $request('POST', 'message', ['subject' => 'Source'], 200)['data'][0]['id'];
        $target = $request('POST', 'message', ['subject' => 'Target'], 200)['data'][0]['id'];
        DB::table('messages')->whereIn('id', [$source, $target])->update(['status' => 1]);
        $sending = ['channel' => $channel, 'content' => 'Synthetic', 'mustBeSend' => '2099-01-01T00:00:00Z'];
        $request('POST', 'sending', $sending + ['message' => $source, 'uuid' => 'source-ok'], 201);
        $request('POST', 'sending', $sending + ['message' => $target, 'uuid' => 'target-ok'], 201);
        $failed = $request('POST', 'sending', $sending + ['message' => $source, 'uuid' => 'movable'], 201)['data']['id'];
        $path = 'sending/'.$failed;
        $request('PATCH', 'sending/status', [
            ['uuid' => 'source-ok', 'status' => 3], ['uuid' => 'target-ok', 'status' => 3], ['uuid' => 'movable', 'status' => 4],
        ], 200);
        DB::table('sendings')->where('id', $failed)->update(['claimedAt' => now()]);
        $request('PATCH', $path, ['message' => $target], 409);
        $request('PATCH', $path, ['isDeleted' => true], 409);
        DB::table('sendings')->where('id', $failed)->update(['claimedAt' => null]);
        $request('PATCH', $path, ['message' => (string) $target], 200);
        $status = fn (int $id) => $request('GET', 'message/'.$id, [], 200)['data']['status'];
        if ($status($source) !== 3 || $status($target) !== 4) {
            throw new RuntimeException('Moving a failed sending did not refresh both notifications.');
        }

        DB::table('sendings')->where('id', $failed)->update(['status' => 0, 'expire' => now()->subDay()]);
        $request('PATCH', $path, ['isDeleted' => true], 200);
        $request('PATCH', 'sending/status', ['uuid' => 'target-ok', 'status' => 7], 200);
        $app->make(App\Notifications\DeliverSendings::class)->batch(1);
        if ($status($target) !== 7 || DB::table('sendings')->where('id', $failed)->value('status') !== 0) {
            throw new RuntimeException('A marked sending influenced the parent or was expired by the worker.');
        }

        $request('PATCH', $path, ['isDeleted' => false], 200);
        if ($status($target) !== 1) {
            throw new RuntimeException('Restoring a pending sending did not refresh its notification.');
        }
        $request('PATCH', $path, ['message' => null], 200);
        if ($status($target) !== 7) {
            throw new RuntimeException('Detaching a sending did not refresh its former notification.');
        }
        $empty = $request('POST', 'message', ['subject' => 'Only sending'], 200)['data'][0]['id'];
        DB::table('messages')->where('id', $empty)->update(['status' => 1]);
        $request('PATCH', $path, ['message' => $empty], 200);
        $request('PATCH', $path, ['isDeleted' => true], 200);
        if ($status($empty) !== 4) {
            throw new RuntimeException('Marking the last active sending left the notification queued.');
        }
    },
    'linked sendings preserve preparation and refresh prepared notifications' => function () use ($app, $request, $createChannel): void {
        $manual = $createChannel();
        $automatic = $createChannel();
        $phone = Str::random(16);
        $request('POST', 'recipient', ['phone' => $phone], 201);
        $scenario = $request('POST', 'scenario', ['channelsFirstOf' => [['channel' => $automatic, 'isActive' => true]]], 201)['data'];
        $source = $request('POST', 'message', ['subject' => 'Prepared source'], 200)['data'][0]['id'];
        $prepare = $app->make(PrepareSendings::class);
        $prepare->batch(100);
        $data = ['channel' => $manual, 'content' => 'Synthetic', 'destination' => $phone, 'message' => $source];
        $request('POST', 'sending', $data + ['uuid' => 'already-sent'], 201);
        $request('PATCH', 'sending/status', ['uuid' => 'already-sent', 'status' => 3], 200);
        $pending = $request('POST', 'sending', $data + ['uuid' => 'to-move'], 201)['data']['id'];
        $status = fn (int $id) => $request('GET', 'message/'.$id, [], 200)['data']['status'];
        if ($status($source) !== 1) {
            throw new RuntimeException('Adding a new sending did not refresh a previously sent notification.');
        }

        $target = $request('POST', 'message', ['scenario_id' => $scenario['uuid'], 'recipientId' => $phone], 200)['data'][0]['id'];
        $request('PATCH', 'sending/'.$pending, ['message' => $target], 200);
        if ($status($source) !== 3 || $status($target) !== 0) {
            throw new RuntimeException('A transfer changed the target before its scenario could be prepared.');
        }
        $request('PATCH', 'sending/status', ['uuid' => 'to-move', 'status' => 3], 200);
        if ($status($target) !== 0) {
            throw new RuntimeException('A callback skipped scenario preparation.');
        }
        $prepare->batch(100);
        if ($status($target) !== 1 || DB::table('sendings')->where('message', $target)->where('channel', $automatic)->count() !== 1) {
            throw new RuntimeException('Preparation did not generate the scenario sending after a transfer.');
        }

        $linked = $request('POST', 'message', ['subject' => 'Prepared with an existing sending'], 200)['data'][0]['id'];
        $request('POST', 'sending', ['message' => $linked] + $data + ['uuid' => 'sent-before-prepare'], 201);
        $request('PATCH', 'sending/status', ['uuid' => 'sent-before-prepare', 'status' => 7], 200);
        if ($status($linked) !== 0) {
            throw new RuntimeException('Linking a sending to a new notification skipped preparation.');
        }
        $prepare->batch(100);
        if ($status($linked) !== 7) {
            throw new RuntimeException('Preparation ignored an existing delivered sending.');
        }
    },
    'batched callbacks write sendings and messages in two updates' => function () use ($request, $createChannel): void {
        $channel = $createChannel();
        DB::insert(<<<'SQL'
            INSERT INTO messages (uuid, "eventId", expire, "mustBeSend", "recipientId", status, channels, tags, metadata, "createdAt", "updatedAt")
            SELECT gen_random_uuid(), 'callback-batch-' || n, now() + interval '1 day', now(),
                   '', 1, '[]', '[]', '{}', now(), now()
            FROM generate_series(1, 500) AS n
            SQL);
        DB::insert(<<<'SQL'
            INSERT INTO sendings (uuid, message, channel, expire, "mustBeSend", status, "createdAt", "updatedAt")
            SELECT CASE WHEN x.target THEN split_part(m."eventId", '-', 3)
                        ELSE '0' || split_part(m."eventId", '-', 3) END,
                   m.id, ?, m.expire, m."mustBeSend",
                   CASE WHEN x.target THEN 3 ELSE (split_part(m."eventId", '-', 3)::int % 3) * 2 END,
                   now(), now()
            FROM messages AS m CROSS JOIN (VALUES (true), (false)) AS x(target)
            WHERE m."eventId" LIKE 'callback-batch-%'
            SQL, [$channel]);
        DB::insert(<<<'SQL'
            INSERT INTO sendings (uuid, message, channel, expire, "mustBeSend", status, "createdAt", "updatedAt")
            SELECT 'still-pending', id, ?, expire, "mustBeSend", 0, now(), now()
            FROM messages WHERE "eventId" = 'callback-batch-3'
            SQL, [$channel]);
        $payload = [];
        foreach (range(1, 500) as $index) {
            $payload[] = ['uuid' => (string) $index, 'status' => 7];
            // A leading zero is part of the provider ID, not a numeric normalization.
            $payload[] = ['uuid' => '0'.$index, 'status' => $index % 3 === 1 ? 3 : 4]
                + ($index % 2 === 0 ? ['channel' => $channel] : []);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $request('PATCH', 'sending/status', $payload, 200);
            $writes = collect(DB::getQueryLog())->pluck('query')->filter(
                fn (string $sql) => preg_match('/^update (sendings |"messages" )/i', $sql) === 1,
            )->values();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $statuses = DB::table('messages')->where('eventId', 'like', 'callback-batch-%')->pluck('status', 'eventId');
        if ($response['data'] !== array_map(fn (array $item) => ['uuid' => $item['uuid'], 'status' => $item['status']], $payload)
            || $writes->count() !== 2 || ! str_starts_with($writes[0], 'UPDATE sendings AS s')
            || ! str_starts_with($writes[1], 'update "messages"') || $statuses->count() !== 500) {
            throw new RuntimeException('The callback must update all affected messages together.');
        }
        $request('PATCH', 'sending/status', [...$payload, $payload[0]], 400);
        foreach (range(1, 500) as $index) {
            $expected = match (true) {
                $index === 3 => 1,
                $index % 3 === 1 => 3,
                default => 4,
            };
            if ($statuses['callback-batch-'.$index] !== $expected) {
                throw new RuntimeException('A message did not reflect the final status of its channels.');
            }
        }
    },
    'explicit, default and deleted scenario routing' => function () use ($app, $request, $createChannel): void {
        $channel = $createChannel();
        $otherChannel = $createChannel();
        $phone = Str::random(16);
        $request('POST', 'recipient', ['phone' => $phone], 201);
        $scenario = $request('POST', 'scenario', [
            'messageType' => 2,
            'byDefault' => true,
            'channelsFirstOf' => [[
                'channel' => $otherChannel, 'isActive' => true, 'fieldsConditions' => ['equalTrue' => ['isSubscribe']],
            ]],
        ], 201)['data'];
        $direct = ['recipientId' => $phone, 'channels' => [$channel], 'mustBeSend' => '2099-01-01T00:00:00Z'];
        $explicit = $request('POST', 'message', $direct + ['scenario_id' => $scenario['uuid']], 200)['data'][0];
        $byType = $request('POST', 'message', $direct + ['type' => 2], 200)['data'][0];
        $noScenario = $request('POST', 'message', $direct + ['type' => 0], 200)['data'][0];
        $disabled = $request('POST', 'scenario', ['messageType' => 0, 'isDeleted' => true], 201)['data'];
        $explicitDisabled = $request('POST', 'message', $direct + ['scenario_id' => $disabled['uuid']], 200)['data'][0];
        $removed = $request('POST', 'scenario', ['messageType' => 0], 201)['data'];
        $explicitRemoved = $request('POST', 'message', $direct + ['scenario_id' => $removed['uuid']], 200)['data'][0];
        $request('DELETE', 'scenario/'.$removed['id'], [], 204);
        $app->make(PrepareSendings::class)->batch(100);
        foreach ([$explicit['id'], $byType['id'], $explicitDisabled['id'], $explicitRemoved['id']] as $blocked) {
            $prepared = $request('GET', 'message/'.$blocked, [], 200)['data'];
            if ((int) $prepared['status'] !== 4 || $prepared['channels'] !== [] || DB::table('sendings')->where('message', $blocked)->exists()) {
                throw new RuntimeException('The worker used a direct channel despite a selected scenario.');
            }
        }
        if (DB::table('messages')->where('id', $explicitDisabled['id'])->value('scenario_id') !== $disabled['uuid']) {
            throw new RuntimeException('The worker lost the explicitly selected disabled scenario.');
        }
        if (DB::table('messages')->where('id', $explicitRemoved['id'])->value('scenario_id') !== $removed['uuid']) {
            throw new RuntimeException('Physical deletion removed the explicit scenario UUID from a pending notification.');
        }
        $request('PATCH', 'message/'.$explicitRemoved['id'], ['scenario_id' => $removed['uuid'], 'subject' => 'Still editable'], 200);
        $request('PATCH', 'message/'.$noScenario['id'], ['scenario_id' => $removed['uuid']], 400);
        if (! DB::table('sendings')->where('message', $noScenario['id'])->where('channel', $channel)->exists()) {
            throw new RuntimeException('The worker ignored direct channels on a message without a scenario.');
        }
    },
    'first available channel requires a destination' => function () use ($app, $request, $createChannel): void {
        $email = $createChannel('builtinEmail');
        $sms = $createChannel();
        $phone = Str::random(16);
        $request('POST', 'recipient', ['phone' => $phone], 201);
        $scenario = $request('POST', 'scenario', [
            'channelsFirstOf' => [
                ['channel' => $email, 'isActive' => true, 'destinationFieldPath' => 'contact.email'],
                ['channel' => $sms, 'isActive' => true],
            ],
            'channelsEveryOf' => [
                ['channel' => $sms, 'isActive' => true, 'destinationFieldPath' => 'contact.backupPhone'],
            ],
        ], 201)['data'];
        $input = ['recipientId' => $phone, 'scenario_id' => $scenario['uuid']];
        $fallback = $request('POST', 'message', $input, 200)['data'][0];
        $preferred = $request('POST', 'message', $input + ['metadata' => ['contact' => ['email' => 'test@example.invalid']]], 200)['data'][0];
        $app->make(PrepareSendings::class)->batch(100);
        foreach ([
            [$fallback, $sms, $phone],
            [$preferred, $email, 'test@example.invalid'],
        ] as [$message, $expectedChannel, $expectedDestination]) {
            $sendings = DB::table('sendings')->where('message', $message['id'])->get();
            if ($sendings->count() !== 1 || $sendings[0]->channel !== $expectedChannel
                || $sendings[0]->destination !== $expectedDestination
                || DB::table('messages')->where('id', $message['id'])->value('status') !== 1) {
                throw new RuntimeException('The first available channel did not use a valid destination.');
            }
        }
    },
    'batch preparation update count and routing' => function () use ($app, $request, $createChannel): void {
        $channel = $createChannel();
        $phone = Str::random(16);
        $request('POST', 'recipient', ['phone' => $phone], 201);
        DB::insert(<<<'SQL'
            INSERT INTO messages (uuid, "eventId", expire, "mustBeSend", "recipientId", type,
                                  channels, tags, metadata, "createdAt", "updatedAt")
            SELECT gen_random_uuid(), 'batch-regression-' || n, now() + interval '1 day', now(), ?, NULL,
                   CAST(? AS jsonb), '[]', '{}', now(), now()
            FROM generate_series(1, 501) AS n
            SQL, [$phone, json_encode([$channel], JSON_THROW_ON_ERROR)]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $processed = $app->make(PrepareSendings::class)->batch(501);
            $updates = collect(DB::getQueryLog())->filter(
                fn (array $query) => str_starts_with(strtolower($query['query']), 'update messages'),
            )->count();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        if ($processed !== 501 || $updates !== 2
            || DB::table('messages')->where('recipientId', $phone)->where('status', 1)->whereNull('type')->count() !== 501
            || DB::table('sendings')->where('channel', $channel)->where('destination', $phone)->count() !== 501) {
            throw new RuntimeException('Batch preparation did not route 501 messages in two updates.');
        }
    },
    'metrics include empty channels and every status' => function () use ($kernel, $request, $createChannel): void {
        $active = $createChannel();
        $empty = $createChannel();
        $message = $request('POST', 'message', ['subject' => 'Metrics fixture'], 200)['data'][0];
        $sending = $request('POST', 'sending', ['channel' => $active, 'content' => 'Metrics fixture'], 201)['data'];
        DB::table('messages')->where('id', $message['id'])->update(['status' => 8]);
        DB::table('sendings')->where('id', $sending['id'])->update(['status' => 3]);
        $oldest = $request('POST', 'sending', ['channel' => $active, 'content' => 'Ready', 'destination' => 'synthetic'], 201)['data'];
        $ready = DB::table('sendings')->where('id', $oldest['id']);
        (clone $ready)->update(['mustBeSend' => now()->subMinutes(10), 'createdAt' => now()->subMinutes(10), 'retryAt' => now()->addHour()]);
        $previousCacheSeconds = config('homer.metrics_cache_seconds');
        config(['homer.metrics_cache_seconds' => 10]);
        Cache::forget('homer:metrics:v3');
        $response = $kernel->handle(Request::create('/metrics'));
        $body = $response->getContent();
        foreach ([
            'homer_sendings_statistics_channel{Channel="'.$active.'"} 2',
            'homer_sendings_statistics_channel{Channel="'.$empty.'"} 0',
            'homer_sendings_statistics_status{Status="SENT"} 1',
            'homer_messages_statistics{Status="DELIVERED"} 0',
            'homer_messages_statistics{Status="READ"} 1',
            'homer_delivery_oldest_ready_seconds 0',
        ] as $sample) {
            if ($response->getStatusCode() !== 200 || ! str_contains($body, $sample."\n")) {
                throw new RuntimeException('Unexpected Prometheus metric: '.$sample);
            }
        }
        DB::table('sendings')->where('id', $sending['id'])->update(['status' => 4]);
        (clone $ready)->update(['retryAt' => now()->subSeconds(60)]);
        try {
            if ($kernel->handle(Request::create('/metrics'))->getContent() !== $body) {
                throw new RuntimeException('The second scrape did not reuse the cached metrics.');
            }
            config(['homer.metrics_cache_seconds' => 0]);
            $updated = $kernel->handle(Request::create('/metrics'))->getContent();
            if (! str_contains($updated, 'homer_sendings_statistics_status{Status="UNSENT"} 1'."\n")
                || ! preg_match('/^homer_delivery_oldest_ready_seconds (\d+)$/m', $updated, $age)
                || (int) $age[1] < 59 || (int) $age[1] > 70) {
                throw new RuntimeException('The scrape did not read current metrics with caching disabled.');
            }
        } finally {
            config(['homer.metrics_cache_seconds' => $previousCacheSeconds]);
            Cache::forget('homer:metrics:v3');
        }
    },
    'single message deletion cancels pending children and preserves delivery history' => function () use ($app, $request, $createChannel): void {
        $channel = $createChannel();
        $parent = $request('POST', 'message', ['eventId' => 'deleted-with-children'], 200)['data'][0];
        $payload = ['channel' => $channel, 'content' => 'Synthetic cancellation', 'destination' => 'synthetic-recipient'];
        $pending = [];
        foreach ([0, 1] as $status) {
            $child = $request('POST', 'sending', $payload + ['message' => $parent['id']], 201)['data'];
            DB::table('sendings')->where('id', $child['id'])->update(['status' => $status, 'retryAt' => now()]);
            $pending[] = $child['id'];
        }
        $history = $request('POST', 'sending', $payload + ['message' => $parent['id']], 201)['data'];
        DB::table('sendings')->where('id', $history['id'])->update(['status' => 7, 'uuid' => 'synthetic-provider-id']);
        $standalone = $request('POST', 'sending', $payload, 201)['data'];

        DB::table('sendings')->where('id', $pending[0])->update(['claimedAt' => now()]);
        $request('DELETE', 'message/'.$parent['id'], [], 409);
        if (DB::table('sendings')->whereIn('id', $pending)->where('message', $parent['id'])->count() !== 2) {
            throw new RuntimeException('A rejected deletion changed the child records.');
        }
        DB::table('sendings')->where('id', $pending[0])->update(['claimedAt' => null]);
        $request('DELETE', 'message/'.$parent['id'], [], 204);

        if (DB::table('sendings')->whereIn('id', $pending)->whereNull('message')->whereNull('retryAt')
                ->where('status', 4)->where('deliveryError', 'message_deleted')->count() !== 2
            || ! DB::table('sendings')->where('id', $history['id'])->whereNull('message')
                ->where('uuid', 'synthetic-provider-id')->where('status', 7)->exists()) {
            throw new RuntimeException('Deletion did not safely cancel pending sendings or changed delivery history.');
        }
        $disabledChannel = $createChannel();
        $disabled = $request('POST', 'sending', array_replace($payload, ['channel' => $disabledChannel]), 201)['data'];
        $request('DELETE', 'channel/'.$disabledChannel, [], 204);
        $delivery = $app->make(App\Notifications\DeliverSendings::class);
        $counts = ['claimed' => 2, 'skipped' => 1, 'sent' => 0, 'retried' => 0, 'deferred' => 0, 'failed' => 1, 'unsettled' => 0];
        if ($delivery->batchWithResults(10) !== $counts || DB::table('sendings')->where('id', $standalone['id'])->value('attempts') !== 1
            || DB::table('sendings')->where('id', $disabled['id'])->value('deliveryError') !== 'channel_disabled'
            || DB::table('sendings')->whereIn('id', $pending)->where('attempts', '<>', 0)->exists()) {
            throw new RuntimeException('The worker claimed a cancelled delivery or skipped a standalone sending.');
        }
    },
    'marketing unsubscribe blocks new and queued promotions' => function () use ($app, $kernel, $request, $createChannel): void {
        $channel = $createChannel();
        $phone = 'fixture-marketing-phone';
        $person = $request('POST', 'recipient', ['phone' => $phone, 'isSubscribe' => true], 201)['data'];
        $payload = ['recipientId' => $phone, 'channels' => [$channel], 'type' => 2];
        $queued = $request('POST', 'message', $payload + ['eventId' => 'promotion-queued'], 200)['data'][0];
        $prepare = $app->make(PrepareSendings::class);
        $prepare->batch(10);

        $link = $app->make(MarketingOptOutLink::class)->issue($person['id']);
        $status = fn (string $url, string $method) => $kernel->handle(Request::create($url, $method))->getStatusCode();
        if ($status($link.'&altered=1', 'POST') !== 403 || $status($link, 'GET') !== 200
            || DB::table('recipients')->where('id', $person['id'])->value('isSubscribe') !== true
            || $status($link, 'POST') !== 200) {
            throw new RuntimeException('Unsubscribe did not enforce signed POST confirmation.');
        }
        $new = $request('POST', 'message', $payload + ['eventId' => 'promotion-new'], 200)['data'][0];
        $service = $request('POST', 'message', array_replace($payload, ['type' => 0]), 200)['data'][0];
        $prepare->batch(10);
        if (DB::table('sendings')->where('message', $new['id'])->exists()
            || ! DB::table('sendings')->where('message', $service['id'])->exists()) {
            throw new RuntimeException('The opt-out affected service notifications or left new marketing in the queue.');
        }
        $app->make(App\Notifications\DeliverSendings::class)->batch(3);
        if (DB::table('sendings')->where('message', $queued['id'])->value('deliveryError') !== 'recipient_unsubscribed') {
            throw new RuntimeException('Marketing already queued before opt-out was not cancelled.');
        }
    },
    'unsubscribe link keeps its original addresses after contact changes' => function () use ($app, $kernel, $request): void {
        $recipient = $request('POST', 'recipient', [
            'phone' => 'previous-phone', 'email' => 'previous@example.invalid', 'isSubscribe' => true,
        ], 201)['data'];
        $link = $app->make(MarketingOptOutLink::class)->issue($recipient['id']);
        $legacy = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'preferences.unsubscribe', now()->addDay(), ['recipient' => $recipient['id']],
        );
        $request('PATCH', 'recipient/'.$recipient['id'], [
            'phone' => 'new-phone', 'email' => 'new@example.invalid',
        ], 200);
        $status = fn (string $url, string $method) => $kernel->handle(Request::create($url, $method))->getStatusCode();
        if ($status($legacy, 'POST') !== 410 || $status($link, 'GET') !== 200
            || MarketingDelivery::isAddressOptedOut('builtinEmail', 'previous@example.invalid')
            || $status($link, 'POST') !== 200
            || ! MarketingDelivery::isAddressOptedOut('builtinEmail', 'previous@example.invalid')
            || ! MarketingDelivery::isAddressOptedOut('smsIdgtl', 'previous-phone')
            || MarketingDelivery::isAddressOptedOut('builtinEmail', 'new@example.invalid')
            || DB::table('recipients')->where('id', $recipient['id'])->value('isSubscribe') !== true) {
            throw new RuntimeException('An unsubscribe link changed its scope after the contact was edited.');
        }

        $newLink = $app->make(MarketingOptOutLink::class)->issue($recipient['id']);
        $request('DELETE', 'recipient/'.$recipient['id'], [], 204);
        if ($status($newLink, 'POST') !== 200 || ! MarketingDelivery::isAddressOptedOut('builtinEmail', 'new@example.invalid')) {
            throw new RuntimeException('Deleting a contact invalidated the opt-out for its original addresses.');
        }
    },
    'editing a prepared promotion cannot bypass its opt-out' => function () use ($app, $request, $createChannel): void {
        $sms = $createChannel();
        $recipient = $request('POST', 'recipient', ['phone' => 'promotion-type-phone', 'isSubscribe' => true], 201)['data'];
        $message = $request('POST', 'message', ['type' => 2, 'recipientId' => $recipient['phone'], 'channels' => [$sms]], 200)['data'][0];
        $app->make(PrepareSendings::class)->batch(10);
        $request('PATCH', 'recipient/'.$recipient['id'], ['isSubscribe' => false], 200);
        $request('PATCH', 'message/'.$message['id'], ['type' => 0], 400);
        $request('PATCH', 'message/'.$message['id'], ['type' => 2, 'subject' => 'Allow unrelated edits'], 200);
        try {
            $app->make(App\Notifications\NotificationRecords::class)->updateMessage($message['id'], ['status' => 0]);
            throw new RuntimeException('A prepared message was reset to the intake queue.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            if (! isset($error->errors()['status'])) {
                throw $error;
            }
        }
        $app->make(App\Notifications\DeliverSendings::class)->batch(10);
        if (DB::table('sendings')->where('message', $message['id'])->value('deliveryError') !== 'recipient_unsubscribed') {
            throw new RuntimeException('Editing a queued promotion bypassed the recipient opt-out.');
        }
    },
    'advertising classification survives detaching moving and editing the parent' => function () use ($app, $request, $createChannel): void {
        $channel = $createChannel();
        $phone = 'sticky-marketing-test';
        $recipient = $request('POST', 'recipient', ['phone' => $phone, 'isSubscribe' => true], 201)['data'];
        $promotion = ['type' => 2, 'recipientId' => $phone, 'channels' => [$channel]];
        $detached = $request('POST', 'message', $promotion, 200)['data'][0];
        $moved = $request('POST', 'message', $promotion, 200)['data'][0];
        $service = $request('POST', 'message', ['type' => 0, 'recipientId' => $phone], 200)['data'][0];
        $app->make(PrepareSendings::class)->batch(10);
        $detachedId = DB::table('sendings')->where('message', $detached['id'])->value('id');
        $movedId = DB::table('sendings')->where('message', $moved['id'])->value('id');

        $scenario = $request('POST', 'scenario', ['messageType' => 2], 201)['data'];
        $draft = $request('POST', 'message', ['scenario_id' => $scenario['uuid'], 'recipientId' => $phone], 200)['data'][0];
        $manual = $request('POST', 'sending', [
            'message' => $draft['id'], 'channel' => $channel, 'destination' => $phone, 'content' => 'Manual promotion',
        ], 201)['data'];
        $request('PATCH', 'recipient/'.$recipient['id'], ['isSubscribe' => false], 200);
        $request('PATCH', 'sending/'.$detachedId, ['message' => null, 'requiresMarketingConsent' => false], 200);
        $request('PATCH', 'sending/'.$movedId, ['message' => $service['id']], 200);
        $request('PATCH', 'message/'.$draft['id'], ['type' => 0, 'scenario_id' => null], 200);
        $app->make(App\Notifications\DeliverSendings::class)->batch(10);

        foreach ([
            $detachedId => 'marketing_destination_unverified',
            $movedId => 'recipient_unsubscribed',
            $manual['id'] => 'recipient_unsubscribed',
        ] as $id => $reason) {
            $sending = DB::table('sendings')->find($id);
            if ($sending->status !== 4 || $sending->deliveryError !== $reason || ! $sending->requiresMarketingConsent) {
                throw new RuntimeException('Editing the sending or its parent removed required marketing consent.');
            }
        }
        if (array_key_exists('requiresMarketingConsent', $manual)) {
            throw new RuntimeException('The internal consent marker leaked into the public API.');
        }
    },
    'automatic preparation reuses a matching manual sending' => function () use ($app, $request, $createChannel): void {
        $channel = $createChannel();
        $url = 'https://public.provider.invalid/manual-route-fixture';
        $previousHosts = config('homer.provider_http_hosts');
        config(['homer.provider_http_hosts' => ['public.provider.invalid']]);
        Http::fake([$url => Http::response(['items' => [['messageUuid' => 'synthetic-manual']]])]);
        try {
            $request('PATCH', 'channel/'.$channel, ['config' => ['url' => $url]], 200);
            $prepare = $app->make(PrepareSendings::class);
            $delivery = $app->make(App\Notifications\DeliverSendings::class);
            $phone = 'manual-route-fixture';
            $request('POST', 'recipient', ['phone' => $phone], 201);
            $payload = ['recipientId' => $phone, 'channels' => [$channel], 'content' => 'Same text'];
            $first = $request('POST', 'message', $payload, 200)['data'][0];
            $row = ['message' => $first['id'], 'channel' => $channel, 'destination' => $phone, 'content' => 'Same text'];
            $manual = $request('POST', 'sending', $row, 201)['data'];
            $before = Http::recorded()->count();
            $delivery->batch(10);
            $prepare->batch(10);
            $delivery->batch(10);
            $prepared = DB::table('sendings')->where('message', $first['id'])->pluck('id')->all();
            if ($prepared !== [$manual['id']] || Http::recorded()->count() !== $before + 1
                || DB::table('messages')->where('id', $first['id'])->value('status') !== 3) {
                throw new RuntimeException('Preparing the parent duplicated a previously delivered manual sending.');
            }

            $second = $request('POST', 'message', $payload, 200)['data'][0];
            $row['message'] = $second['id'];
            $matching = $request('POST', 'sending', $row, 201)['data'];
            $request('PATCH', 'sending/'.$matching['id'], ['isDeleted' => true], 200);
            $request('POST', 'sending', array_replace($row, ['destination' => 'other-fixture']), 201);
            $prepare->batch(10);
            if (DB::table('sendings')->where('message', $second['id'])->where('destination', $phone)->where('isDeleted', false)->count() !== 1) {
                throw new RuntimeException('A deleted or different route suppressed a valid automatic sending.');
            }
        } finally {
            config(['homer.provider_http_hosts' => $previousHosts]);
        }
    },
    'marketing cannot select another contact through metadata or bypass preparation' => function () use ($app, $request, $createChannel): void {
        $email = $createChannel('builtinEmail');
        $sms = $createChannel('smsIdgtl');
        $person = $request('POST', 'recipient', [
            'phone' => 'bound-marketing-fixture', 'email' => 'bound@example.invalid', 'isSubscribe' => true,
        ], 201)['data'];
        $request('POST', 'recipient', [
            'phone' => 'opted-out-marketing-fixture', 'email' => 'opted-out@example.invalid', 'isSubscribe' => false,
        ], 201);
        $scenario = $request('POST', 'scenario', [
            'messageType' => 2,
            'channelsFirstOf' => [
                ['channel' => $email, 'isActive' => true, 'destinationFieldPath' => 'email'],
                ['channel' => $sms, 'isActive' => true],
            ],
        ], 201)['data'];
        $payload = ['scenario_id' => $scenario['uuid'], 'metadata' => ['email' => 'opted-out@example.invalid']];
        $anonymous = $request('POST', 'message', $payload, 200)['data'][0];
        $known = $request('POST', 'message', $payload + ['recipientId' => $person['phone']], 200)['data'][0];

        $manual = $request('POST', 'sending', [
            'message' => $known['id'], 'channel' => $email, 'content' => 'Fixture',
            'destination' => 'opted-out@example.invalid',
        ], 201)['data'];
        $app->make(App\Notifications\DeliverSendings::class)->batch(1);
        if (DB::table('sendings')->where('id', $manual['id'])->value('deliveryError') !== 'marketing_destination_unverified') {
            throw new RuntimeException('An explicitly linked marketing scenario was bypassed before preparation.');
        }

        $app->make(PrepareSendings::class)->batch(10);
        if (DB::table('sendings')->where('message', $anonymous['id'])->exists()
            || ! DB::table('sendings')->where('message', $known['id'])->where('channel', $sms)->where('destination', $person['phone'])->exists()
            || DB::table('messages')->where('id', $known['id'])->value('channels') !== json_encode([$sms])) {
            throw new RuntimeException('The marketing route accepted an unverified address or ignored an eligible fallback.');
        }

        $sameAddress = $request('POST', 'recipient', [
            'phone' => 'same-address-fixture', 'email' => 'BOUND@example.invalid', 'isSubscribe' => true,
        ], 201)['data'];
        $request('POST', 'recipient', ['phone' => ' +7 (901) 123-45-67 ', 'isSubscribe' => false], 201);
        if (! App\Notifications\MarketingDelivery::isAddressOptedOut('smsIdgtl', '+79011234567')) {
            throw new RuntimeException('An alternate phone format did not respect opt-out.');
        }
        $scheduled = $request('POST', 'message', ['type' => 2, 'recipientId' => $person['phone'], 'channels' => [$email]], 200)['data'][0];
        $app->make(PrepareSendings::class)->batch(10);
        $request('PATCH', 'recipient/'.$sameAddress['id'], ['isSubscribe' => false], 200);
        $app->make(App\Notifications\DeliverSendings::class)->batch(10);
        if (DB::table('sendings')->where('message', $scheduled['id'])->value('deliveryError') !== 'recipient_unsubscribed') {
            throw new RuntimeException('A queued shared email did not respect a later opt-out with different casing.');
        }
    },
    'shared address opt-out survives contact changes and deletion' => function () use ($app, $request, $createChannel): void {
        $email = $createChannel('builtinEmail');
        $address = 'durable@example.invalid';
        $active = $request('POST', 'recipient', ['phone' => 'active-address-fixture', 'email' => $address, 'isSubscribe' => true], 201)['data'];
        $opted = $request('POST', 'recipient', ['phone' => 'opted-address-fixture', 'email' => strtoupper($address), 'isSubscribe' => true], 201)['data'];
        $payload = ['type' => 2, 'recipientId' => $active['phone'], 'channels' => [$email]];
        $queued = $request('POST', 'message', $payload, 200)['data'][0];
        $prepare = $app->make(PrepareSendings::class);
        $prepare->batch(10);

        $request('PATCH', 'recipient/'.$opted['id'], ['isSubscribe' => false], 200);
        $request('PATCH', 'recipient/'.$opted['id'], ['email' => 'other@example.invalid', 'isSubscribe' => true], 200);
        $request('DELETE', 'recipient/'.$opted['id'], [], 204);
        $new = $request('POST', 'message', $payload, 200)['data'][0];
        $prepare->batch(10);
        $app->make(App\Notifications\DeliverSendings::class)->batch(10);
        if (DB::table('sendings')->where('message', $new['id'])->exists()
            || DB::table('sendings')->where('message', $queued['id'])->value('deliveryError') !== 'recipient_unsubscribed') {
            throw new RuntimeException('Editing or deleting a shared contact removed a previous opt-out.');
        }
    },
    'editing scenario type does not reclassify prepared delivery' => function () use ($app, $request, $createChannel): void {
        $sms = $createChannel();
        $scenario = $request('POST', 'scenario', [
            'messageType' => 0,
            'channelsFirstOf' => [['channel' => $sms, 'isActive' => true, 'destinationFieldPath' => 'phone']],
        ], 201)['data'];
        $payload = ['scenario_id' => $scenario['uuid'], 'metadata' => ['phone' => '+79010000000']];
        $message = $request('POST', 'message', $payload, 200)['data'][0];
        $prepare = $app->make(PrepareSendings::class);
        $prepare->batch(10);
        $sending = DB::table('sendings')->where('message', $message['id']);
        if (! $sending->exists()) {
            throw new RuntimeException('The fixture did not prepare a service sending.');
        }
        $request('PATCH', 'scenario/'.$scenario['id'], ['messageType' => 2], 200);
        $app->make(App\Notifications\DeliverSendings::class)->batch(1);
        // The channel has no URL. A configuration failure proves dispatch reached the provider.
        if ($sending->value('deliveryError') !== 'missing_provider_configuration') {
            throw new RuntimeException('The edited scenario was applied to an already prepared sending.');
        }
        $new = $request('POST', 'message', $payload, 200)['data'][0];
        $prepare->batch(10);
        if (DB::table('sendings')->where('message', $new['id'])->exists()) {
            throw new RuntimeException('The edited scenario was not applied to a newly prepared message.');
        }
    },
    'event receipts survive removal and avoid re-rendering accepted events' => function () use ($app, $request): void {
        $templates = $app->make(App\Notifications\NotificationTemplates::class);
        $templates->publish(['code' => 'receipt-fixture', 'locale' => 'ru', 'content' => '{{ first }}']);
        $original = ['eventId' => 'receipt-fixture', 'templateCode' => 'receipt-fixture', 'metadata' => ['first' => 'Original']];
        $first = $request('POST', 'message', $original, 200)['data'][0];
        $templates->publish(['code' => 'receipt-fixture', 'locale' => 'ru', 'content' => '{{ new_variable }}']);
        $request('DELETE', 'message/'.$first['id'], [], 204);
        $fresh = ['eventId' => 'receipt-fresh', 'content' => 'New notification'];
        $retry = $request('POST', 'message', [$original, $fresh], 200);
        if ($retry['meta']['duplicates'] !== 1 || array_column($retry['data'], 'eventId') !== ['receipt-fresh']
            || DB::table('messages')->where('eventId', $original['eventId'])->exists()) {
            throw new RuntimeException('A deleted receipt was replayed, re-rendered or blocked unrelated notifications.');
        }

        $firstFresh = $retry['data'][0];
        $request('PATCH', 'message/'.$firstFresh['id'], ['eventId' => 'receipt-renamed'], 200);
        $request('DELETE', 'message/'.$firstFresh['id'], [], 204);
        if ($request('POST', 'message', [$fresh, ['eventId' => 'receipt-renamed']], 200)['meta']['duplicates'] !== 2) {
            throw new RuntimeException('Changing an event ID removed its original or replacement receipt.');
        }
    },
    'template rendering checks expansion and rolls back a rejected receipt' => function () use ($app, $request): void {
        $templates = $app->make(App\Notifications\NotificationTemplates::class);
        $templates->publish(['code' => 'bounded-fixture', 'locale' => 'ru', 'htmlContent' => '{{ data }}{{ data }}']);
        $message = ['eventId' => 'bounded-fixture', 'templateCode' => 'bounded-fixture'];
        $request('POST', 'message', $message + ['metadata' => ['data' => str_repeat('&', 30_000)]], 400);
        $accepted = $request('POST', 'message', $message + ['metadata' => ['data' => '&']], 200);
        if ($accepted['data'][0]['htmlContent'] !== '&amp;&amp;') {
            throw new RuntimeException('A rejected render left a receipt or changed HTML escaping.');
        }

        $templates->publish(['code' => 'bounded-batch', 'locale' => 'ru', 'content' => str_repeat('A', 250_000)]);
        $batch = array_map(fn (int $id) => ['eventId' => 'bounded-batch-'.$id, 'templateCode' => 'bounded-batch'], range(1, 17));
        $request('POST', 'message', $batch, 400);
        if (DB::table('messages')->where('eventId', 'like', 'bounded-batch-%')->exists()) {
            throw new RuntimeException('Template batch render overflow left a partial batch.');
        }
    },
    'quiet hours defer the sending without exhausting retries' => function () use ($app, $request, $createChannel): void {
        $quiet = ['timezone' => 'Europe/Moscow', 'start' => '22:00', 'end' => '08:00'];
        $channel = $createChannel();
        $recipient = $request('POST', 'recipient', ['phone' => 'quiet-fixture', 'quietHours' => $quiet], 201)['data'];
        ksort($quiet);
        $actual = $recipient['quietHours'];
        ksort($actual);
        if ($actual !== $quiet) {
            throw new RuntimeException('Quiet hours did not round trip.');
        }
        $request('PATCH', 'recipient/'.$recipient['id'], ['quietHours' => (object) []], 400);
        Carbon::setTestNow(Carbon::parse('2026-11-30T21:30:00Z'));
        try {
            $message = $request('POST', 'message', ['recipientId' => 'quiet-fixture', 'channels' => [$channel]], 200)['data'][0];
            $app->make(PrepareSendings::class)->batch(10);
            $delivery = $app->make(App\Notifications\DeliverSendings::class);
            $counts = $delivery->batchWithResults(10);
            $sending = DB::table('sendings')->where('message', $message['id']);
            $row = (clone $sending)->first();
            if ($counts['deferred'] !== 1 || $row->attempts !== 0 || $row->status !== 1
                || ! Carbon::parse($row->retryAt)->equalTo(Carbon::parse('2026-12-01T05:00:00Z'))) {
                throw new RuntimeException('The worker did not use the end of quiet hours in the recipient timezone.');
            }
            if ($delivery->batch(10) !== 0) {
                throw new RuntimeException('A deferred sending was claimed too early.');
            }
            $request('PATCH', 'recipient/'.$recipient['id'], ['quietHours' => null], 200);
            $next = $request('POST', 'message', ['recipientId' => 'quiet-fixture', 'channels' => [$channel]], 200)['data'][0];
            $app->make(PrepareSendings::class)->batch(10);
            if ($delivery->batchWithResults(10)['deferred'] !== 0 || ! DB::table('sendings')->where('message', $next['id'])->where('attempts', 1)->exists()) {
                throw new RuntimeException('Disabling quiet hours did not restore immediate delivery.');
            }
        } finally {
            Carbon::setTestNow();
        }
    },
    'quiet hours resolve skipped and repeated local times' => function () use ($app, $request, $createChannel): void {
        $channel = $createChannel();
        $quiet = ['timezone' => 'America/New_York', 'start' => '23:00', 'end' => '02:30'];
        $request('POST', 'recipient', ['phone' => 'dst-fixture', 'quietHours' => $quiet], 201);
        Carbon::setTestNow(Carbon::parse('2026-03-08T01:45:00-05:00'));
        try {
            $message = $request('POST', 'message', [
                'recipientId' => 'dst-fixture', 'channels' => [$channel], 'expire' => '2026-03-08T03:15:00-04:00',
            ], 200)['data'][0];
            $app->make(PrepareSendings::class)->batch(10);
            $counts = $app->make(App\Notifications\DeliverSendings::class)->batchWithResults(10);
            $retryAt = DB::table('sendings')->where('message', $message['id'])->value('retryAt');
            if ($counts['deferred'] !== 1 || $retryAt === null
                || ! Carbon::parse($retryAt)->equalTo(Carbon::parse('2026-03-08T03:00:00-04:00'))) {
                throw new RuntimeException('A spring clock change incorrectly expired a deliverable notification.');
            }
        } finally {
            Carbon::setTestNow();
        }

        $quiet['end'] = '01:30';
        $settings = json_encode($quiet, JSON_THROW_ON_ERROR);
        foreach (['-04:00', '-05:00'] as $offset) {
            $allowed = App\Notifications\QuietHours::nextAllowed($settings, '2026-11-01T01:15:00'.$offset);
            if ($allowed?->toIso8601String() !== '2026-11-01T01:30:00'.$offset) {
                throw new RuntimeException('Quiet hours used the wrong occurrence of a repeated local time.');
            }
        }
    },
    'templates render fixed revisions and escape HTML variables' => function () use ($app, $request): void {
        $templates = $app->make(App\Notifications\NotificationTemplates::class);
        $first = $templates->publish(['code' => 'order', 'locale' => 'RU', 'subject' => 'Привет, {{name}}', 'htmlContent' => '<p>{{name}}</p>']);
        $second = $templates->publish(['code' => 'order', 'locale' => 'ru', 'subject' => 'Заказ {{order}}']);
        $english = $templates->publish(['code' => 'order', 'locale' => 'en', 'subject' => 'Order {{order}}']);
        $old = $request('POST', 'message', ['templateCode' => 'order', 'templateVersion' => 1, 'metadata' => ['name' => '<Лена>']], 200)['data'][0];
        $new = $request('POST', 'message', ['templateCode' => 'order', 'metadata' => ['order' => 42]], 200)['data'][0];
        $localized = $request('POST', 'message', ['templateCode' => 'order', 'templateLocale' => 'EN', 'metadata' => ['order' => 42]], 200)['data'][0];
        $request('POST', 'message', ['templateCode' => 'order'], 400);
        $request('POST', 'message', ['templateLocale' => 'en'], 400);
        if ([$first, $second, $english, $old['templateVersion'], $new['templateVersion'], $localized['templateLocale']] !== [1, 2, 1, 1, 2, 'en']
            || $old['subject'] !== 'Привет, <Лена>' || $old['htmlContent'] !== '<p>&lt;Лена&gt;</p>'
            || $new['subject'] !== 'Заказ 42' || $localized['subject'] !== 'Order 42') {
            throw new RuntimeException('Template revision, locale or rendered content was incorrect.');
        }
    },
    'worker cancellation and stale claims' => function () use ($app, $request, $createChannel): void {
        $channel = $createChannel();
        $message = $request('POST', 'message', ['recipientId' => 'synthetic-recipient'], 200)['data'][0];
        $request('POST', 'sending', [
            'channel' => $channel, 'message' => $message['id'],
            'destination' => 'synthetic-recipient', 'content' => 'Pending cancellation',
        ], 201);
        $request('PATCH', 'message/'.$message['id'], ['isDeleted' => true], 200);
        if ($app->make(App\Notifications\DeliverSendings::class)->batch(1) !== 0) {
            throw new RuntimeException('The worker claimed a child of a soft-deleted message.');
        }

        $queued = ['channel' => $channel, 'destination' => 'synthetic-recipient', 'content' => 'Queued without a claim'];
        $stale = $request('POST', 'sending', $queued, 201)['data'];
        $recent = $request('POST', 'sending', $queued, 201)['data'];
        DB::table('sendings')->whereIn('id', [$stale['id'], $recent['id']])->update(['status' => 2]);
        DB::table('sendings')->where('id', $stale['id'])->update(['updatedAt' => now()->subMinutes(10)]);
        $app->make(App\Notifications\DeliverSendings::class)->batch(10);
        $settled = DB::table('sendings')->where('id', $stale['id'])->first();
        if ((int) $settled->status !== 5 || $settled->deliveryError !== 'delivery_outcome_unknown' || (int) $settled->attempts !== 0
            || (int) DB::table('sendings')->where('id', $recent['id'])->value('status') !== 2) {
            throw new RuntimeException('The worker did not settle only the stale sending without repeating delivery.');
        }
    },
    'Firebase v1 shares an OAuth token, refreshes after rejection and respects expiry' => function () use ($app): void {
        $oauth = 'https://oauth2.googleapis.com/token';
        $push = 'https://fcm.googleapis.com/v1/projects/synthetic/messages:send';
        $originalStore = Cache::getDefaultDriver();
        Cache::setDefaultDriver('array');
        $now = now();
        Carbon::setTestNow($now);
        try {
            $privateKey = '';
            if (! openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $privateKey)) {
                throw new RuntimeException('Could not generate a synthetic Firebase signing key.');
            }
            $account = ['client_email' => 'test@example.invalid', 'project_id' => 'synthetic', 'private_key' => $privateKey];
            $config = ['serviceAccount' => $account];
            $sample = (object) ['destination' => 'synthetic', 'subject' => 'Subject', 'content' => 'Test'];
            $oauthCalls = 0;
            Http::preventStrayRequests();
            Http::fake([
                $oauth => static function () use (&$oauthCalls) {
                    return Http::response(['access_token' => 'synthetic-token-'.(++$oauthCalls), 'expires_in' => 300]);
                },
                $push => Http::sequence()
                    ->push(['name' => 'sent-first'])
                    ->push(['name' => 'sent-cached'])
                    ->push([], 401)
                    ->push(['name' => 'sent-refreshed'])
                    ->push(['name' => 'sent-expired'])
                    ->push([], 401)
                    ->push([], 401),
            ]);
            $provider = $app->make(Providers::class);
            $ids = [$provider->send('pushFirebase', $config, $sample, null), $provider->send('pushFirebase', $config, $sample, null)];
            if ($oauthCalls !== 1) {
                throw new RuntimeException('The token was requested for each push.');
            }
            $ids[] = $provider->send('pushFirebase', $config, $sample, null);
            if ($oauthCalls !== 2) {
                throw new RuntimeException('A rejected token was not refreshed exactly once.');
            }
            Carbon::setTestNow($now->copy()->addSeconds(271));
            $ids[] = $provider->send('pushFirebase', $config, $sample, null);
            if ($oauthCalls !== 3 || $ids !== ['sent-first', 'sent-cached', 'sent-refreshed', 'sent-expired']) {
                throw new RuntimeException('Firebase did not refresh the token before the OAuth expiry.');
            }
            $headers = Http::recorded(fn (ProviderRequest $call) => $call->url() === $push)
                ->map(fn (array $call) => $call[0]->header('Authorization')[0])->values()->all();
            if ($headers !== array_map(fn (int $n) => 'Bearer synthetic-token-'.$n, [1, 1, 1, 2, 3])) {
                throw new RuntimeException('Firebase used an unexpected bearer token.');
            }
            try {
                $provider->send('pushFirebase', $config, $sample, null);
                throw new RuntimeException('Firebase accepted a push rejected twice.');
            } catch (DeliveryFailure $failure) {
                if ($failure->getMessage() !== 'provider_http_401' || $oauthCalls !== 4) {
                    throw new RuntimeException('Firebase retry on unauthorized responses was not bounded.');
                }
            }
        } finally {
            Carbon::setTestNow();
            Cache::setDefaultDriver($originalStore);
        }
    },
    'HTTP provider request format and address checks' => function () use ($app): void {
        $sms = 'https://public.provider.invalid/sms';
        $push = 'https://public.provider.invalid/push';
        $retail = 'https://public.provider.invalid/retail';
        $notices = 'https://public.provider.invalid/notices';
        config(['homer.provider_http_hosts' => [
            'public.provider.invalid', 'private.provider.invalid', 'mixed.provider.invalid', 'metadata.provider.invalid',
            'ipv6.provider.invalid', 'multicast.provider.invalid',
        ]]);
        Http::preventStrayRequests();
        Http::fake([
            $sms => Http::response(['items' => [['messageUuid' => 'synthetic-sms']]]),
            $push => Http::response(['results' => [['message_id' => 'synthetic-push']]]),
            $retail.'/*' => Http::response([], 200),
            $notices => Http::response([], 200),
        ]);
        $providers = $app->make(Providers::class);
        $sample = (object) ['destination' => 'test-address', 'subject' => 'Subject', 'content' => 'Synthetic body'];
        $message = (object) ['uuid' => (string) Str::uuid(), 'recipientId' => 'synthetic', 'type' => 0, 'tags' => '[]', 'metadata' => '{}'];
        $first = (object) ((array) $sample + ['id' => 101, 'createdAt' => '2026-01-01 00:00:00']);
        $second = (object) ((array) $sample + ['id' => 102, 'createdAt' => '2026-01-01 00:00:00']);
        $noticeConfig = ['url' => $notices, 'useSendingUuid' => true];
        $firstId = $providers->send('notices', $noticeConfig, $first, $message);
        if ($providers->send('notices', $noticeConfig, $first, $message) !== $firstId
            || $providers->send('notices', $noticeConfig, $second, $message) === $firstId
            || $providers->send('notices', ['url' => $notices], $first, $message) !== $message->uuid
            || Http::recorded(fn (ProviderRequest $call) => $call->url() === $notices
                && ($call[0]['uuid'] ?? null) === $firstId && ($call[0]['messageUuid'] ?? null) === $message->uuid)->count() !== 2) {
            throw new RuntimeException('Notices sending IDs are not stable or broke legacy correlation.');
        }
        foreach (['smsIdgtl' => $sms, 'pushFirebase' => $push] as $sender => $url) {
            $providers->send($sender, ['url' => $url], $sample, null);
            $providers->send($sender, ['url' => $url, 'method' => 'PUT'], $sample, null);
            if (Http::recorded(fn (ProviderRequest $call) => $call->url() === $url && $call->method() === 'POST'
                && str_contains($call->body(), 'Synthetic body'))->count() !== 1
                || Http::recorded(fn (ProviderRequest $call) => $call->url() === $url && $call->method() === 'PUT')->count() !== 1) {
                throw new RuntimeException('A provider did not send JSON with POST by default or ignored an explicit method.');
            }
        }
        $mixedCaseId = $providers->send('smsIdgtl', ['url' => 'https://PUBLIC.Provider.INVALID./sms'], $sample, null);
        if ($mixedCaseId !== 'synthetic-sms'
            || Http::recorded(fn (ProviderRequest $call) => $call->url() === $sms && $call->method() === 'POST')->count() !== 2) {
            throw new RuntimeException('A mixed-case provider URL did not use the canonical host.');
        }
        $providers->send('emailRetailRocket', ['url' => $retail.'?mode=synthetic', 'apikey' => 'synthetic-key'], $sample,
            (object) ['metadata' => '{"campaignId":42,"synthetic":true}']);
        $retailCalls = Http::recorded(function (ProviderRequest $call) use ($retail): bool {
            parse_str((string) parse_url($call->url(), PHP_URL_QUERY), $query);

            return strtok($call->url(), '?') === $retail.'/42' && $call->method() === 'GET'
                && $query == ['mode' => 'synthetic', 'apikey' => 'synthetic-key', 'email' => 'test-address']
                && json_decode($call->body(), true) === ['campaignId' => 42, 'synthetic' => true];
        });
        if ($retailCalls->count() !== 1) {
            throw new RuntimeException('Retail Rocket did not receive the expected path, query and JSON body.');
        }

        $options = $app->make(ProviderHttpEndpoint::class)->options('public.provider.invalid', 443);
        $mixedCaseOptions = $app->make(ProviderHttpEndpoint::class)->options('PUBLIC.Provider.INVALID.', 443);
        if ($options['curl'][CURLOPT_RESOLVE] !== ['public.provider.invalid:443:93.184.216.34']
            || $mixedCaseOptions !== $options
            || ! $options['curl'][CURLOPT_FRESH_CONNECT] || ! $options['curl'][CURLOPT_FORBID_REUSE]
            || $options['curl'][CURLOPT_PROXY] !== '') {
            throw new RuntimeException('Provider connection was not pinned to the validated address.');
        }
        foreach ([
            [['url' => 'http://127.0.0.1/'], 'provider_host_not_allowed'],
            [['url' => 'http://different.provider.invalid/'], 'provider_host_not_allowed'],
            [['url' => 'http://private.provider.invalid/'], 'provider_address_not_allowed'],
            [['url' => 'http://mixed.provider.invalid/'], 'provider_address_not_allowed'],
            [['url' => 'http://metadata.provider.invalid/'], 'provider_address_not_allowed'],
            [['url' => 'http://ipv6.provider.invalid/'], 'provider_address_not_allowed'],
            [['url' => 'http://multicast.provider.invalid/'], 'provider_address_not_allowed'],
            [['url' => $sms, 'headers' => ['hOsT' => 'different.provider.invalid']], 'invalid_http_configuration'],
        ] as [$config, $code]) {
            try {
                $providers->send('smsIdgtl', $config, $sample, null);
                throw new RuntimeException('An unsafe provider request reached the HTTP client.');
            } catch (DeliveryFailure $failure) {
                if ($failure->getMessage() !== $code) {
                    throw $failure;
                }
            }
        }
    },
    'SMTP relay ports and pinned DNS addresses' => function () use ($app): void {
        config(['homer.provider_smtp_relays' => [
            'private.provider.invalid:587' => null,
            'mixed.provider.invalid:587' => '10.0.0.1',
            'metadata.provider.invalid:587' => '169.254.169.254',
            'ipv6.provider.invalid:587' => 'fd00:ec2::254',
        ]]);
        $providers = $app->make(Providers::class);
        $sample = (object) ['destination' => 'recipient@example.invalid', 'subject' => 'Test', 'content' => 'Test'];
        foreach ([
            ['other.provider.invalid', 587, 'smtp_relay_not_allowed'],
            ['private.provider.invalid', 465, 'smtp_relay_not_allowed'],
            ['private.provider.invalid', 587, 'provider_address_not_allowed'],
            ['mixed.provider.invalid', 587, 'provider_address_not_allowed'],
            ['metadata.provider.invalid', 587, 'provider_address_not_allowed'],
            ['ipv6.provider.invalid', 587, 'provider_address_not_allowed'],
        ] as [$host, $port, $expected]) {
            try {
                $providers->send('builtinEmail', ['server' => $host, 'port' => $port, 'email' => 'sender@example.invalid'], $sample, null);
                throw new RuntimeException('Unexpected SMTP connection.');
            } catch (DeliveryFailure $failure) {
                if ($failure->getMessage() !== $expected) {
                    throw $failure;
                }
            }
        }
        if ($app->make(ProviderDns::class)->addresses('private.provider.invalid', '10.0.0.1') !== ['10.0.0.1']) {
            throw new RuntimeException('The trusted private relay address was not pinned.');
        }
        foreach (['', '10.0.0.typo'] as $pin) {
            try {
                $app->make(ProviderDns::class)->addresses('public.provider.invalid', $pin);
                throw new RuntimeException('An invalid private address pin fell back to public DNS.');
            } catch (DeliveryFailure $failure) {
                if ($failure->getMessage() !== 'provider_address_not_allowed') {
                    throw $failure;
                }
            }
        }
    },
    'outgoing Notices brokers are restricted to approved endpoints' => function () use ($app): void {
        $previousUrl = config('homer.rabbitmq_url');
        $previousTrust = config('homer.provider_amqp_allow_intake_broker');
        config([
            'homer.rabbitmq_url' => 'amqps://private.provider.invalid',
            'homer.provider_amqp_allow_intake_broker' => false,
            'homer.provider_amqp_brokers' => [
                'amqp://public.provider.invalid:5672' => null,
                'amqps://mixed.provider.invalid:5671' => '10.0.0.1',
                'amqps://metadata.provider.invalid:5671' => null,
            ],
        ]);
        try {
            $endpoints = $app->make(ProviderAmqpEndpoint::class);
            try {
                $endpoints->addresses('amqps', 'private.provider.invalid', 5671);
                throw new RuntimeException('An incoming broker was implicitly trusted for outgoing Notices.');
            } catch (DeliveryFailure $failure) {
                if ($failure->getMessage() !== 'amqp_broker_not_allowed') {
                    throw $failure;
                }
            }
            if ($endpoints->addresses('amqp', 'public.provider.invalid', 5672) !== ['93.184.216.34']) {
                throw new RuntimeException('An explicitly approved AMQP broker was blocked.');
            }
            config(['homer.provider_amqp_allow_intake_broker' => true]);
            if ($endpoints->addresses('amqps', 'private.provider.invalid', 5671) !== ['10.0.0.1']
                || $endpoints->addresses('amqp', 'public.provider.invalid', 5672) !== ['93.184.216.34']) {
                throw new RuntimeException('An approved AMQP endpoint was not pinned to its checked DNS address.');
            }
            $providers = $app->make(Providers::class);
            $sample = (object) ['destination' => 'synthetic', 'subject' => 'Test', 'content' => 'Test'];
            foreach ([
                ['amqp://private.provider.invalid:5671', 'amqp_broker_not_allowed'],
                ['amqps://private.provider.invalid:5672', 'amqp_broker_not_allowed'],
                ['amqps://127.0.0.1:5671', 'amqp_broker_not_allowed'],
                ['amqps://mixed.provider.invalid', 'provider_address_not_allowed'],
                ['amqps://metadata.provider.invalid', 'provider_address_not_allowed'],
            ] as [$url, $expected]) {
                try {
                    $providers->send('notices', ['url' => $url, 'exchange' => 'synthetic'], $sample, null);
                    throw new RuntimeException('Unexpected AMQP connection.');
                } catch (DeliveryFailure $failure) {
                    if ($failure->getMessage() !== $expected) {
                        throw $failure;
                    }
                }
            }
        } finally {
            config([
                'homer.rabbitmq_url' => $previousUrl,
                'homer.provider_amqp_allow_intake_broker' => $previousTrust,
                'homer.provider_amqp_brokers' => [],
            ]);
        }
    },
    'IPv6 provider address classification' => function () use ($app): void {
        $dns = $app->make(ProviderDns::class);
        foreach (['2001:db8::1', '3fff::1', '3fff:fff:ffff:ffff:ffff:ffff:ffff:ffff', '2001::1', '2002::1', '64:ff9b::1', '5f00::1'] as $ip) {
            try {
                $dns->addresses($ip, trustedBroker: true);
                throw new RuntimeException('A reserved IPv6 address was accepted: '.$ip);
            } catch (DeliveryFailure $failure) {
                if ($failure->getMessage() !== 'provider_address_not_allowed') {
                    throw $failure;
                }
            }
        }
        if ($dns->addresses('3fff:1000::1', trustedBroker: true) !== ['[3fff:1000::1]']) {
            throw new RuntimeException('The documentation range mask exceeded /20.');
        }
    },
    'expiry preview and cleanup' => function () use ($request, $createChannel): void {
        $channel = $createChannel();
        $subjects = [
            'expired-oldest' => now()->subDays(3),
            'expired-next' => now()->subDays(2),
            'expired-claimed' => now()->subDays(4),
            'still-current' => now()->addDay(),
        ];
        $purgeRows = [];
        foreach ($subjects as $subject => $expire) {
            $parent = $request('POST', 'message', ['subject' => $subject, 'expire' => $expire->toIso8601String()], 200)['data'][0];
            $child = $request('POST', 'sending', [
                'channel' => $channel, 'message' => $parent['id'], 'content' => 'Cleanup regression',
                'expire' => $expire->toIso8601String(),
            ], 201)['data'];
            $purgeRows[$subject] = ['message' => $parent['id'], 'sending' => $child['id']];
        }
        DB::table('sendings')->where('id', $purgeRows['expired-claimed']['sending'])->update(['status' => 2, 'claimedAt' => now()]);

        if (Artisan::call('homer:purge-expired', ['--dry-run' => true, '--limit' => 0]) !== 1
            || Artisan::call('homer:purge-expired', ['--dry-run' => true, '--limit' => 10]) !== 0
            || trim(Artisan::output()) !== 'Eligible messages in this batch: 2'
            || Artisan::call('homer:purge-expired', ['--dry-run' => true, '--limit' => 1]) !== 0
            || trim(Artisan::output()) !== 'Eligible messages in this batch: 1') {
            throw new RuntimeException('The cleanup preview ignored eligibility or the batch limit.');
        }
        foreach ($purgeRows as $ids) {
            foreach ($ids as $resource => $id) {
                $request('GET', $resource.'/'.$id, [], 200);
            }
        }

        if (Artisan::call('homer:purge-expired', ['--limit' => 1]) !== 0 || trim(Artisan::output()) !== 'Purged messages: 1') {
            throw new RuntimeException('Cleanup did not delete exactly one expired message.');
        }
        foreach ($purgeRows as $subject => $ids) {
            foreach ($ids as $resource => $id) {
                $request('GET', $resource.'/'.$id, [], $subject === 'expired-oldest' ? 404 : 200);
            }
        }
        DB::table('sendings')->where('id', $purgeRows['expired-claimed']['sending'])->update(['status' => 6, 'claimedAt' => null]);
    },
];

$failed = false;
foreach ($cases as $name => $test) {
    DB::beginTransaction();
    try {
        $test();
        echo "PASS $name".PHP_EOL;
    } catch (Throwable $error) {
        $failed = true;
        fwrite(STDERR, "FAIL $name - ".$error->getMessage().PHP_EOL);
    } finally {
        DB::rollBack();
    }
}

exit($failed ? 1 : 0);
