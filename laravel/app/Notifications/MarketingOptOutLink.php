<?php

namespace App\Notifications;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use JsonException;

final class MarketingOptOutLink
{
    public function issue(int $recipient): string
    {
        $snapshot = Crypt::encryptString(json_encode($this->addresses($recipient), JSON_THROW_ON_ERROR));

        return URL::temporarySignedRoute('preferences.unsubscribe', now()->addDays(30), [
            'recipient' => $recipient,
            'addresses' => $snapshot,
        ]);
    }

    /** @return array<string, string> */
    public function decode(?string $snapshot): array
    {
        abort_if($snapshot === null, 410, 'Срок действия ссылки истёк. Запросите новую ссылку.');
        try {
            return json_decode(Crypt::decryptString($snapshot), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException | JsonException) {
            abort(410, 'Ссылка недействительна. Запросите новую ссылку.');
        }
    }

    public function confirm(int $recipient, array $addresses): void
    {
        DB::transaction(function () use ($recipient, $addresses): void {
            $query = Resource::Recipient->query()->where('id', $recipient);
            // Lock the record before reading its destinations or writing the opt-out ledger.
            if ($query->lockForUpdate()->first(['id']) !== null && $this->addresses($recipient) === $addresses) {
                $query->update(['isSubscribe' => false, 'updatedAt' => now()]);

                return;
            }

            $rows = [];
            foreach ($addresses as $field => $key) {
                $rows[] = ['field' => $field, 'address_key' => $key];
            }
            if ($rows !== []) {
                DB::table('marketing_opt_out_addresses')->insertOrIgnore($rows);
            }
        }, 3);
    }

    private function addresses(int $recipient): array
    {
        $rows = DB::selectFromWriteConnection(<<<'SQL'
            SELECT keys.field, keys.address_key
            FROM recipients AS recipient
            CROSS JOIN LATERAL signal_recipient_opt_out_keys(recipient) AS keys
            WHERE recipient.id = ?
            ORDER BY keys.field
            SQL, [$recipient]);

        return array_column($rows, 'address_key', 'field');
    }
}
