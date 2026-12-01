<?php

namespace App\Notifications;

use Illuminate\Support\Facades\DB;

final class ManualSendingIntake
{
    public function __construct(private readonly NotificationRecords $records) {}

    /** @return array{record: array, created: bool} */
    public function create(array $input, ?string $key): array
    {
        if ($key === null) {
            return ['record' => $this->records->saveSending($input), 'created' => true];
        }

        ksort($input);
        $keyHash = hash('sha256', $key);
        $requestHash = hash('sha256', serialize($input));

        return DB::transaction(function () use ($keyHash, $requestHash, $input): array {
            $receipt = DB::table('manual_sending_requests')->where('key_hash', $keyHash);
            $reserved = DB::table('manual_sending_requests')->insertOrIgnore(['key_hash' => $keyHash, 'request_hash' => $requestHash]);
            if ($reserved === 1) {
                $record = $this->records->saveSending($input);
                $receipt->update(['sending_id' => $record['id']]);

                return ['record' => $record, 'created' => true];
            }

            $previous = $receipt->first();
            abort_unless(hash_equals($previous->request_hash, $requestHash), 409, 'Idempotency-Key already used with a different payload.');
            abort_if($previous->sending_id === null, 410, 'The original sending was deleted.');
            $sending = Resource::Sending->query()->where('id', $previous->sending_id)->first();
            abort_if($sending === null, 410, 'The original sending was deleted.');

            return ['record' => Resource::Sending->serialize($sending), 'created' => false];
        }, 3);
    }
}
