<?php

namespace App\Notifications;

use Illuminate\Support\Facades\DB;

final class MarketingDelivery
{
    public const TYPE = 2;

    public static function requiresConsent(?object $message): bool
    {
        return $message?->type === self::TYPE || ($message?->status === NotificationStatus::NEW->value
            && $message->scenario_id !== null
            && Resource::Scenario->query()->where('uuid', $message->scenario_id)->where('messageType', self::TYPE)->exists());
    }

    public static function denial(?object $recipient, string $sender, ?string $destination): ?string
    {
        if ($recipient?->isSubscribe === false) {
            return 'recipient_unsubscribed';
        }

        $field = ProviderKind::tryFrom($sender)?->destinationField();
        $registered = $field === null ? null : ($recipient->{$field} ?? null);
        if ($recipient === null || $recipient->isDeleted || $destination === null || trim($destination) === ''
            || ! is_string($registered) || $destination !== $registered) {
            return 'marketing_destination_unverified';
        }

        return null;
    }

    public static function isAddressOptedOut(string $sender, string $destination): bool
    {
        $field = ProviderKind::tryFrom($sender)?->destinationField();

        return $field !== null && DB::table('marketing_opt_out_addresses')->where('field', $field)
            ->whereRaw('address_key = signal_marketing_address_key(?, ?)', [$field, $destination])->exists();
    }

    public static function blockedAddresses(array $recipients): array
    {
        $fields = array_unique(array_map(static fn (ProviderKind $kind): string => $kind->destinationField(), ProviderKind::cases()));
        $blocked = [];
        foreach ($fields as $field) {
            $candidates = [];
            foreach ($recipients as $recipient) {
                if (is_string($recipient->{$field} ?? null) && $recipient->{$field} !== '') {
                    $candidates[] = $recipient->{$field};
                }
            }
            if ($candidates !== []) {
                $matches = DB::select(<<<'SQL'
                    SELECT candidates.address
                    FROM jsonb_array_elements_text(CAST(? AS jsonb)) AS candidates(address)
                    JOIN marketing_opt_out_addresses AS blocked
                      ON blocked.field = ? AND blocked.address_key = signal_marketing_address_key(blocked.field, candidates.address)
                    SQL, [json_encode(array_values(array_unique($candidates)), JSON_THROW_ON_ERROR), $field]);
                $blocked[$field] = array_fill_keys(array_column($matches, 'address'), true);
            }
        }

        return $blocked;
    }

    public static function isBlocked(array $blocked, string $sender, string $destination): bool
    {
        $field = ProviderKind::tryFrom($sender)?->destinationField();

        return $field !== null && isset($blocked[$field][$destination]);
    }
}
