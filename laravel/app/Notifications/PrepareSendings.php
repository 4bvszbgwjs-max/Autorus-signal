<?php

namespace App\Notifications;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PrepareSendings
{
    public function __construct(private readonly ScenarioRouting $routing) {}

    public function batch(int $limit): int
    {
        return DB::transaction(function () use ($limit): int {
            $now = now();
            $messages = Resource::Message->query()
                ->where('status', NotificationStatus::NEW->value)->where('isDeleted', false)
                ->orderBy('id')->limit($limit)->lock('for update skip locked')->get();
            if ($messages->isEmpty()) {
                return 0;
            }

            [$expired, $active] = $messages->partition(fn ($message) => Carbon::parse($message->expire)->lte($now));
            if ($expired->isNotEmpty()) {
                Resource::Message->query()->whereIn('id', $expired->pluck('id'))
                    ->update(['status' => NotificationStatus::EXPIRED->value, 'updatedAt' => $now]);
            }
            if ($active->isEmpty()) {
                return $messages->count();
            }

            $recipients = Resource::Recipient->query()
                ->whereIn('phone', $active->pluck('recipientId')->unique()->values())
                ->get()->keyBy('phone');
            $explicitIds = $active->pluck('scenario_id')->filter()->unique()->values();
            $types = $active->pluck('type')->filter(fn ($type) => $type !== null)->unique()->values();
            $scenarios = Resource::Scenario->query()->where('isDeleted', false)
                ->where(fn ($query) => $query->whereIn('uuid', $explicitIds)
                    ->orWhere(fn ($defaults) => $defaults->where('byDefault', true)->whereIn('messageType', $types)))
                ->orderBy('id')->get();
            $byUuid = $scenarios->keyBy('uuid');
            $defaults = $scenarios->where('byDefault', true)->whereNotNull('messageType')
                ->unique('messageType')->keyBy('messageType');

            $scenarioRules = [];
            $codes = [];
            foreach ($scenarios as $scenario) {
                $first = json_decode($scenario->channelsFirstOf, true, flags: JSON_THROW_ON_ERROR);
                $every = json_decode($scenario->channelsEveryOf, true, flags: JSON_THROW_ON_ERROR);
                $scenarioRules[$scenario->uuid] = [$first, $every];
                foreach ([...$first, ...$every] as $rule) {
                    if ($rule['isActive']) {
                        $codes[$rule['channel']] = true;
                    }
                }
            }
            $requestedChannels = [];
            foreach ($active as $message) {
                $channels = json_decode($message->channels, true, flags: JSON_THROW_ON_ERROR);
                $requestedChannels[$message->id] = $channels;
                foreach ($channels as $code) {
                    $codes[$code] = true;
                }
            }
            $available = new Collection;
            foreach (array_chunk(array_keys($codes), 1000) as $chunk) {
                $available = $available->union(Resource::Channel->query()->whereIn('code', $chunk)
                    ->where('isDeleted', false)->pluck('sender', 'code'));
            }

            $sendings = [];
            $prepared = [];
            $marketingIds = [];
            $blockedAddresses = null;
            foreach ($active as $message) {
                $storedRecipient = $recipients->get($message->recipientId);
                $recipient = $storedRecipient !== null && ! $storedRecipient->isDeleted ? $storedRecipient : null;
                $explicitScenario = $message->scenario_id;
                $scenario = $explicitScenario === null ? $defaults->get($message->type) : $byUuid->get($explicitScenario);
                [$first, $every] = $scenarioRules[$scenario?->uuid] ?? [[], []];
                $metadata = (array) json_decode($message->metadata, true, flags: JSON_THROW_ON_ERROR);
                $type = $message->type === MarketingDelivery::TYPE ? MarketingDelivery::TYPE : ($scenario ? $scenario->messageType : $message->type);
                $marketing = $type === MarketingDelivery::TYPE;
                $allowsDestination = null;
                if ($marketing) {
                    $marketingIds[] = $message->id;
                    $blockedAddresses ??= MarketingDelivery::blockedAddresses($recipients->all());
                    $allowsDestination = static fn (string $sender, string $destination): bool =>
                        MarketingDelivery::denial($storedRecipient, $sender, $destination) === null
                        && ! MarketingDelivery::isBlocked($blockedAddresses, $sender, $destination);
                }
                $rules = $this->routing->selectChannels($first, $every, $recipient, $available, $metadata, $allowsDestination);
                $channels = $scenario === null && $explicitScenario === null
                    ? $requestedChannels[$message->id]
                    : array_map('strval', array_keys($rules));
                if ($marketing && $storedRecipient?->isSubscribe === false) {
                    $channels = [];
                    Resource::Sending->query()->where('message', $message->id)->whereIn('status', [0, 1])->update([
                        'status' => NotificationStatus::UNSENT->value,
                        'deliveryError' => 'recipient_unsubscribed',
                        'retryAt' => null,
                        'updatedAt' => $now,
                    ]);
                }
                $selectedChannels = [];
                foreach (array_unique($channels) as $code) {
                    $sender = $available->get($code);
                    if ($sender === null) {
                        continue;
                    }
                    $rule = $rules[$code] ?? [];
                    $destination = $this->routing->destination($metadata, $recipient, $rule, $sender);
                    if ($destination === null || ($allowsDestination !== null && ! $allowsDestination($sender, $destination))) {
                        continue;
                    }
                    $selectedChannels[] = $code;
                    $sendings[] = [
                        'ordinal' => count($sendings),
                        'message' => $message->id,
                        'channel' => $code,
                        'destination' => $destination,
                        'content' => $message->{$rule['contentField'] ?? 'content'},
                        'subject' => $message->subject,
                        'expire' => $message->expire,
                        'mustBeSend' => $message->mustBeSend,
                        'requiresMarketingConsent' => $marketing,
                    ];
                    if (count($sendings) === 500) {
                        $this->insertMissingSendings($sendings, $now);
                        $sendings = [];
                    }
                }

                $prepared[] = [
                    'id' => $message->id,
                    'channels' => $marketing ? $selectedChannels : $channels,
                    'scenario_id' => $scenario?->uuid ?? $explicitScenario,
                    'type' => $type,
                ];
            }

            if ($sendings !== []) {
                $this->insertMissingSendings($sendings, $now);
            }

            if ($marketingIds !== []) {
                Resource::Sending->query()->whereIntegerInRaw('message', $marketingIds)->where('requiresMarketingConsent', false)
                    ->update(['requiresMarketingConsent' => true]);
            }

            $status = DeliverSendings::AGGREGATE_STATUS_SQL;
            foreach (array_chunk($prepared, 500) as $chunk) {
                DB::update(<<<SQL
                    UPDATE messages AS m
                    SET status = $status, channels = batch.channels,
                        scenario_id = batch.scenario_id, type = batch.type, "updatedAt" = ?
                    FROM jsonb_to_recordset(CAST(? AS jsonb))
                        AS batch(id bigint, channels jsonb, scenario_id uuid, type smallint)
                    CROSS JOIN LATERAL (
                        SELECT min(s.status) AS earliest, min(s.status) FILTER (WHERE s.status BETWEEN 4 AND 6) AS failure
                        FROM sendings AS s
                        WHERE s.message = batch.id AND NOT s."isDeleted"
                    ) AS summary
                    WHERE m.id = batch.id
                    SQL, [$now, json_encode($chunk, JSON_THROW_ON_ERROR)]);
            }

            return $messages->count();
        }, 3);
    }

    private function insertMissingSendings(array $sendings, Carbon $now): void
    {
        // The parent rows stay locked from route selection through insertion and aggregation.
        DB::insert(<<<'SQL'
            INSERT INTO sendings (
                uuid, message, channel, destination, content, subject, expire, "mustBeSend",
                status, "createdAt", "updatedAt", "requiresMarketingConsent"
            )
            SELECT '', candidate.message, candidate.channel, candidate.destination, candidate.content, candidate.subject,
                   candidate.expire, candidate."mustBeSend", 0, ?, ?, candidate."requiresMarketingConsent"
            FROM jsonb_to_recordset(CAST(? AS jsonb)) AS candidate(
                ordinal integer, message bigint, channel text, destination text, content text, subject text,
                expire timestamptz, "mustBeSend" timestamptz, "requiresMarketingConsent" boolean
            )
            WHERE NOT EXISTS (
                SELECT 1 FROM sendings AS existing
                WHERE existing.message = candidate.message AND existing.channel = candidate.channel
                  AND existing.destination = candidate.destination AND NOT existing."isDeleted"
            )
            ORDER BY candidate.ordinal
            SQL, [$now, $now, json_encode($sendings, JSON_THROW_ON_ERROR)]);
    }
}
