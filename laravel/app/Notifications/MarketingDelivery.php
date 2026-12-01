<?php

namespace App\Notifications;

use Illuminate\Support\Facades\DB;

final class MarketingDelivery
{
    public const TYPE = 2;

    private const PHONE_PATTERN = '^[+]?[0-9][0-9 .()-]*$';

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

        return $field !== null && Resource::Recipient->query()->where('isSubscribe', false)
            ->where(DB::raw(self::column($field)), self::normalized($field, $destination))->exists();
    }

    public static function blockedAddresses(array $recipients): array
    {
        $fields = array_unique(array_map(static fn (ProviderKind $kind): string => $kind->destinationField(), ProviderKind::cases()));
        $blocked = [];
        foreach ($fields as $field) {
            $candidates = [];
            foreach ($recipients as $recipient) {
                if (is_string($recipient->{$field} ?? null) && $recipient->{$field} !== '') {
                    $candidates[] = self::normalized($field, $recipient->{$field});
                }
            }
            if ($candidates !== []) {
                $column = self::column($field);
                $matches = Resource::Recipient->query()->where('isSubscribe', false)
                    ->whereIn(DB::raw($column), array_values(array_unique($candidates)))
                    ->selectRaw("$column AS address")->distinct()->pluck('address')->all();
                $blocked[$field] = array_fill_keys($matches, true);
            }
        }

        return $blocked;
    }

    public static function isBlocked(array $blocked, string $sender, string $destination): bool
    {
        $field = ProviderKind::tryFrom($sender)?->destinationField();

        return $field !== null && isset($blocked[$field][self::normalized($field, $destination)]);
    }

    private static function normalized(string $field, string $value): string
    {
        return match ($field) {
            'email' => mb_strtolower(trim($value, ' ')),
            'telegramChatId' => strtolower($value),
            'phone' => preg_match('/'.self::PHONE_PATTERN.'/D', trim($value, ' ')) === 1 ? preg_replace('/[^0-9]/', '', $value) : $value,
            default => $value,
        };
    }

    private static function column(string $field): string
    {
        return match ($field) {
            'email' => 'lower(btrim(email))',
            'telegramChatId' => 'lower("telegramChatId")',
            'phone' => '(CASE WHEN btrim(phone) ~ \''.self::PHONE_PATTERN.'\' THEN regexp_replace(phone, \'[^0-9]\', \'\', \'g\') ELSE phone END)',
            'applicationFirebaseToken' => '"applicationFirebaseToken"',
        };
    }
}
