<?php

namespace App\Notifications;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DeliverSendings
{
    public const AGGREGATE_STATUS_SQL = <<<'SQL'
        CASE WHEN summary.earliest IS NULL THEN 4
             WHEN summary.earliest < 3 THEN greatest(1, summary.earliest)
             ELSE coalesce(summary.failure, summary.earliest) END
        SQL;

    private const MAX_ATTEMPTS = 4;

    public function __construct(private readonly Providers $providers) {}

    public function batch(int $limit, ?callable $shouldStop = null): int
    {
        return $this->batchWithResults($limit, $shouldStop)['claimed'];
    }

    /** @return array{claimed: int, skipped: int, sent: int, retried: int, deferred: int, failed: int, unsettled: int} */
    public function batchWithResults(int $limit, ?callable $shouldStop = null): array
    {
        $counts = ['claimed' => 0, 'skipped' => 0, 'sent' => 0, 'retried' => 0, 'deferred' => 0, 'failed' => 0, 'unsettled' => 0];
        $this->finishStale($limit);
        while ($counts['claimed'] < $limit && ($shouldStop === null || ! $shouldStop())) {
            $sending = $this->claim();
            if ($sending === null) {
                break;
            }
            $counts['claimed']++;
            [$outcome, $result] = $this->dispatch($sending);
            $counts[$this->finish($sending, $result) ? $outcome : 'unsettled']++;
        }

        return $counts;
    }

    /** @return array{0: 'skipped'|'sent'|'retried'|'deferred'|'failed', 1: array} */
    private function dispatch(object $sending): array
    {
        $channel = Resource::Channel->query()->where('code', $sending->channel)->where('isDeleted', false)->first();
        if ($channel === null) {
            return ['skipped', ['status' => NotificationStatus::UNSENT->value, 'deliveryError' => 'channel_disabled']];
        }

        try {
            $config = json_decode(Crypt::decryptString($channel->config), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return ['skipped', ['status' => NotificationStatus::UNSENT->value, 'deliveryError' => 'channel_configuration_invalid']];
        }
        $message = Resource::Message->query()->where('id', $sending->message)->first();
        if ($message?->isDeleted) {
            return ['skipped', ['status' => NotificationStatus::UNSENT->value, 'deliveryError' => 'message_deleted']];
        }
        $recipient = $message !== null && $message->recipientId !== ''
            ? Resource::Recipient->query()->where('phone', $message->recipientId)->first()
            : null;
        $marketing = $message?->type === MarketingDelivery::TYPE || ($message?->scenario_id !== null
            && Resource::Scenario->query()->where('uuid', $message->scenario_id)->where('messageType', MarketingDelivery::TYPE)->exists());
        if ($marketing) {
            $denial = MarketingDelivery::denial($recipient, $channel->sender, $sending->destination);
            if ($denial !== null || MarketingDelivery::isAddressOptedOut($channel->sender, $sending->destination)) {
                return ['skipped', ['status' => NotificationStatus::UNSENT->value, 'deliveryError' => $denial ?? 'recipient_unsubscribed']];
            }
        }

        $allowedAt = QuietHours::nextAllowed($recipient?->quietHours, now());
        if ($allowedAt !== null) {
            $pastExpiry = $allowedAt->greaterThanOrEqualTo($sending->expire);

            return [$pastExpiry ? 'skipped' : 'deferred', [
                'status' => $pastExpiry ? NotificationStatus::EXPIRED->value : NotificationStatus::READY->value,
                'retryAt' => $pastExpiry ? null : $allowedAt->toIso8601String(),
                'attempts' => DB::raw('greatest(attempts - 1, 0)'),
                'deliveryError' => $pastExpiry ? 'quiet_hours_exceeds_expiry' : null,
            ]];
        }

        try {
            $uuid = $this->providers->send($channel->sender, $config, $sending, $message);

            return ['sent', ['uuid' => $uuid, 'status' => NotificationStatus::SENT->value, 'deliveryError' => null]];
        } catch (DeliveryFailure $error) {
            $retry = $error->retry && $sending->attempts < self::MAX_ATTEMPTS;

            return [$retry ? 'retried' : 'failed', [
                'status' => $retry ? NotificationStatus::READY->value
                    : ($error->uncertain ? NotificationStatus::UNDELIVERED->value : NotificationStatus::UNSENT->value),
                'retryAt' => $retry ? now()->addSeconds(15 * (2 ** ($sending->attempts - 1)) + random_int(0, 5)) : null,
                'deliveryError' => $error->getMessage(),
            ]];
        } catch (Throwable $error) {
            logger()->warning('Delivery outcome unknown', ['sending_id' => $sending->id, 'error_class' => $error::class]);

            // The provider may have accepted the request before the connection failed.
            return ['failed', ['status' => NotificationStatus::UNDELIVERED->value, 'deliveryError' => 'delivery_outcome_unknown']];
        }
    }

    private function claim(): ?object
    {
        $now = now();

        return DB::selectOne(<<<'SQL'
            UPDATE sendings
            SET status = 2, attempts = attempts + 1, "claimedAt" = ?, "retryAt" = NULL, "updatedAt" = ?
            WHERE id = (
                SELECT pending.id FROM sendings AS pending
                WHERE pending.status IN (0, 1) AND NOT pending."isDeleted" AND pending.destination <> ''
                    AND pending.expire > ? AND pending."mustBeSend" <= ?
                    AND (pending."retryAt" IS NULL OR pending."retryAt" <= ?)
                    AND NOT EXISTS (
                        SELECT 1 FROM messages
                        WHERE messages.id = pending.message AND messages."isDeleted"
                    )
                ORDER BY pending."mustBeSend", pending.id
                LIMIT 1 FOR UPDATE OF pending SKIP LOCKED
            )
            RETURNING *
            SQL, [$now, $now, $now, $now, $now], false);
    }

    private function finishStale(int $limit): void
    {
        $now = now();
        $cutoff = $now->copy()->subMinutes(5);
        $stale = Resource::Sending->query()->where('isDeleted', false)->where(function ($query) use ($now, $cutoff): void {
            $query->where(fn ($ready) => $ready->whereIn('status', [0, 1])->where('expire', '<=', $now))
                ->orWhere(fn ($queued) => $queued->where('status', 2)->where(fn ($claim) => $claim
                    ->where('claimedAt', '<=', $cutoff)
                    ->orWhere(fn ($unclaimed) => $unclaimed->whereNull('claimedAt')->where('updatedAt', '<=', $cutoff))));
        })->orderBy('id')->limit($limit)->get();
        foreach ($stale as $sending) {
            $this->finish($sending, $sending->status === 2
                ? ['status' => 5, 'deliveryError' => 'delivery_outcome_unknown']
                : ['status' => 6], stale: true);
        }
    }

    private function finish(object $sending, array $changes, bool $stale = false): bool
    {
        return DB::transaction(function () use ($sending, $changes, $stale): bool {
            // Serialize aggregate updates for all sendings belonging to one message.
            $parentId = $sending->message === null
                ? null
                : Resource::Message->query()->where('id', $sending->message)->lockForUpdate()->value('id');
            $expired = $stale && $changes['status'] === NotificationStatus::EXPIRED->value;
            $query = Resource::Sending->query()->where('id', $sending->id)->where('attempts', $sending->attempts)
                ->where('message', $sending->message)->where('isDeleted', false)
                ->whereIn('status', $expired ? [0, 1] : [2]);
            if ($stale) {
                $query->where($expired ? 'expire' : 'claimedAt', $expired ? $sending->expire : $sending->claimedAt)
                    ->where('updatedAt', $sending->updatedAt);
            }
            $updated = $query->update([...$changes, 'claimedAt' => null, 'updatedAt' => now()]);
            if ($updated && $parentId !== null) {
                self::refreshMessages([$parentId]);
            }
            if ($updated && filled($changes['deliveryError'] ?? null)) {
                Resource::EventLog->query()->insert([
                    'initiator' => 'homer:deliver',
                    'timestamp' => now(),
                    'level' => $changes['status'] === 1 ? 30 : 40,
                    'event' => $changes['deliveryError'],
                    'tracing' => 'sending_id='.$sending->id,
                ]);
            }

            return $updated > 0;
        }, 3);
    }

    public static function refreshMessages(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        // Callers lock the parent rows before changing or aggregating their sendings.
        $summary = DB::table('messages as parent')->select('parent.id')->whereIntegerInRaw('parent.id', $ids)
            ->leftJoin('sendings as child', fn ($join) => $join->on('child.message', '=', 'parent.id')->whereRaw('not child."isDeleted"'))
            ->selectRaw('min(child.status) as earliest, min(child.status) filter (where child.status between 4 and 6) as failure')
            ->groupBy('parent.id');
        Resource::Message->query()->joinSub($summary, 'summary', 'messages.id', '=', 'summary.id')
            // Status 0 is the preparation worker's queue. Only preparation can advance these messages.
            ->where('messages.status', '<>', 0)
            ->where(fn ($query) => $query->whereNotNull('summary.earliest')->orWhereNotIn('messages.status', [4, 6]))
            ->updateFrom([
                'status' => DB::raw(self::AGGREGATE_STATUS_SQL),
                'updatedAt' => now(),
            ]);
    }
}
