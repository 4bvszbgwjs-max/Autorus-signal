<?php

use App\Notifications\AdminSpreadsheet;
use App\Notifications\AdminTransfer;
use App\Notifications\DeliverSendings;
use App\Notifications\NotificationTemplates;
use App\Notifications\Resource;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Reader;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
});

if (! $app->environment('testing')) {
    fwrite(STDERR, "Use APP_ENV=testing with a migrated test PostgreSQL database.\n");
    exit(1);
}

$sheets = $app->make(AdminSpreadsheet::class);
$transfer = $app->make(AdminTransfer::class);
$csv = tempnam(sys_get_temp_dir(), 'signal-test-');

DB::beginTransaction();
try {
    file_put_contents($csv, "\xEF\xBB\xBF\n\nphone;name\n0123;Тест\n");
    $rows = $sheets->read(Resource::Recipient, $csv, 'csv');
    if (count($rows) !== 1 || $rows[0]->phone !== '0123' || $rows[0]->name !== 'Тест') {
        throw new RuntimeException('CSV with blank lines before the header was parsed incorrectly.');
    }
    file_put_contents($csv, "phone,name\r\n0123,\"Строка 1\nСтрока 2 \"\"текст\"\"\"\r\n");
    $rows = $sheets->read(Resource::Recipient, $csv, 'csv');
    if (count($rows) !== 1 || $rows[0]->name !== "Строка 1\nСтрока 2 \"текст\"") {
        throw new RuntimeException('CSV did not preserve legitimate quoted multiline data.');
    }
    file_put_contents($csv, "phone,name\n0123,Первый\n0124,\"Обрезанная запись");
    try {
        $sheets->read(Resource::Recipient, $csv, 'csv');
        throw new RuntimeException('A truncated CSV was accepted.');
    } catch (ValidationException $error) {
        if (! str_contains($error->getMessage(), 'Запись CSV 3')) {
            throw $error;
        }
    }
    $recipientId = Resource::Recipient->query()->insertGetId([
        'phone' => Str::random(32), 'createdAt' => now(), 'updatedAt' => now(),
    ]);
    $xlsx = $sheets->writeXlsx(Resource::Recipient);
    $reader = new Reader;
    $reader->open($xlsx);
    try {
        $rows = $reader->getSheetIterator()->current()->getRowIterator();
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = $row->toArray()[0];
        }
        if (! in_array((string) $recipientId, $ids, true)) {
            throw new RuntimeException('XLSX exported an identifier without preserving its text type.');
        }
    } finally {
        $reader->close();
        unlink($xlsx);
    }

    $message = $transfer->save(Resource::Message, [
        'eventId' => (string) Str::uuid(), 'metadata' => (object) ['email' => 'test@example.invalid'],
        'content' => str_repeat('Я', 32_768),
    ]);
    if ($message['recipientId'] !== '' || $transfer->import(Resource::Message, [(object) $message]) !== 1) {
        throw new RuntimeException('Could not reimport a message with no recipient ID.');
    }
    $exported = json_decode(json_encode($message, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
    $exported->eventId = (string) Str::uuid();
    $exported->uuid = (string) Str::uuid();
    if ($transfer->import(Resource::Message, [$exported]) !== 1
        || ! DB::table('messages')->where('eventId', $exported->eventId)->whereNull('templateCode')->exists()) {
        throw new RuntimeException('A JSON export with null template provenance could not create a new ordinary message.');
    }
    $templates = $app->make(NotificationTemplates::class);
    $templates->publish(['code' => 'export-fixture', 'locale' => 'en', 'content' => 'Hello {{name}}']);
    $templated = $transfer->save(Resource::Message, [
        'templateCode' => 'export-fixture', 'templateLocale' => 'en', 'metadata' => (object) ['name' => 'QA'],
    ]);
    $source = Resource::Message->query()->find($templated['id']);
    $snapshot = json_decode(json_encode(AdminTransfer::exportRecord(Resource::Message, $source), JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
    $snapshot->eventId = (string) Str::uuid();
    $snapshot->uuid = (string) Str::uuid();
    $eventId = (string) Str::uuid();
    $csvRows = [
        ['eventId', 'templateCode', 'templateLocale', 'templateVersion', 'metadata'],
        [$eventId, 'export-fixture', 'en', '1', '{"name":"From CSV"}'],
    ];
    $file = fopen($csv, 'wb');
    foreach ($csvRows as $row) {
        fputcsv($file, $row, escape: '');
    }
    fclose($file);
    if ($transfer->import(Resource::Message, $sheets->read(Resource::Message, $csv, 'csv')) !== 1
        || DB::table('messages')->where('eventId', $eventId)->value('content') !== 'Hello From CSV') {
        throw new RuntimeException('A pinned template reference without a snapshot did not render on CSV import.');
    }

    ob_start();
    try {
        $sheets->writeCsv(Resource::Message);
        file_put_contents($csv, ob_get_contents());
    } finally {
        ob_end_clean();
    }
    $exportedCsv = collect($sheets->read(Resource::Message, $csv, 'csv'))->firstWhere('eventId', $templated['eventId']);
    if (($exportedCsv->templateSnapshot ?? null) !== true) {
        throw new RuntimeException('The CSV export did not preserve the snapshot marker.');
    }
    $exportedCsv->eventId = (string) Str::uuid();
    $exportedCsv->uuid = (string) Str::uuid();
    $templates->query()->where('code', 'export-fixture')->delete();
    if ($transfer->import(Resource::Message, [$snapshot]) !== 1
        || ! DB::table('messages')->where('eventId', $snapshot->eventId)
            ->where('content', 'Hello QA')->where('templateCode', 'export-fixture')
            ->where('templateLocale', 'en')->where('templateVersion', 1)->exists()) {
        throw new RuntimeException('A rendered message could not be restored without its original template.');
    }
    if ($transfer->import(Resource::Message, [$exportedCsv]) !== 1
        || DB::table('messages')->where('eventId', $exportedCsv->eventId)->value('content') !== 'Hello QA') {
        throw new RuntimeException('The CSV export did not restore the original rendered text.');
    }
    $channel = 'restore-promotion';
    $transfer->save(Resource::Channel, ['code' => $channel, 'name' => 'Fixture', 'sender' => 'smsIdgtl']);
    $parent = $transfer->save(Resource::Message, ['type' => 2]);
    $sending = $transfer->save(Resource::Sending, [
        'message' => $parent['id'], 'channel' => $channel, 'destination' => 'opted-out-fixture', 'content' => 'Synthetic',
    ]);
    $transfer->save(Resource::Sending, ['message' => null], (string) $sending['id']);
    $stored = Resource::Sending->query()->find($sending['id']);
    $json = json_decode(json_encode(AdminTransfer::exportRecord(Resource::Sending, $stored), JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
    ob_start();
    try {
        $sheets->writeCsv(Resource::Sending);
        file_put_contents($csv, ob_get_contents());
    } finally {
        ob_end_clean();
    }
    $exportedCsv = $sheets->read(Resource::Sending, $csv, 'csv')[0];
    $xlsx = $sheets->writeXlsx(Resource::Sending);
    try {
        $exportedXlsx = $sheets->read(Resource::Sending, $xlsx, 'xlsx')[0];
    } finally {
        unlink($xlsx);
    }

    $id = $sending['id'];
    foreach ([$json, $exportedCsv, $exportedXlsx] as $export) {
        $transfer->remove(Resource::Sending, (string) $id);
        $transfer->import(Resource::Sending, [$export]);
        $restored = Resource::Sending->query()->where('channel', $channel)->first();
        $id = $restored->id;
        $transfer->import(Resource::Sending, [(object) ['id' => $id, 'requiresMarketingConsent' => false]]);
        $app->make(DeliverSendings::class)->batch(1);
        $result = Resource::Sending->query()->find($id);
        if (! $result->requiresMarketingConsent || $result->message !== null || $result->deliveryError !== 'marketing_destination_unverified') {
            throw new RuntimeException('The detached promotion lost its consent marker on export or import.');
        }
    }

    try {
        $unexpected = $sheets->writeXlsx(Resource::Message);
        unlink($unexpected);
        throw new RuntimeException('An overlong XLSX cell was silently truncated.');
    } catch (ValidationException $error) {
        if (! str_contains($error->getMessage(), 'CSV или JSON')) {
            throw $error;
        }
    }
} finally {
    DB::rollBack();
    unlink($csv);
}

echo "Admin spreadsheet and transfer regression checks passed.\n";
