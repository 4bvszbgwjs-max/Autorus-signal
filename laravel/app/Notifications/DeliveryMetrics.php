<?php

namespace App\Notifications;

use Illuminate\Support\Facades\DB;

final class DeliveryMetrics
{
    public function refresh(): void
    {
        // One statement publishes mutually consistent totals without blocking ordinary inserts and updates.
        DB::statement(<<<'SQL'
            INSERT INTO metrics_snapshot (name, counts, collected_at)
            VALUES ('delivery', (
                SELECT jsonb_build_object(
                    'messages', (
                        SELECT coalesce(jsonb_object_agg(status, total), '{}'::jsonb)
                        FROM (SELECT status, count(*) AS total FROM messages GROUP BY status) AS message_counts
                    ),
                    'sendings', (
                        SELECT coalesce(jsonb_agg(to_jsonb(rollup)), '[]'::jsonb)
                        FROM (
                            SELECT channel, status, count(*) AS total FROM sendings
                            GROUP BY GROUPING SETS ((channel), (status))
                        ) AS rollup
                    )
                )
            ), statement_timestamp())
            ON CONFLICT (name) DO UPDATE SET counts = excluded.counts, collected_at = excluded.collected_at
            WHERE metrics_snapshot.collected_at < excluded.collected_at
            SQL);
    }

    /** @return array{messages: array, statuses: array, channels: array, age: int|null} */
    public function counts(bool $useSnapshot): array
    {
        $snapshot = $useSnapshot ? DB::table('metrics_snapshot')->where('name', 'delivery')
            ->selectRaw('counts, greatest(floor(extract(epoch FROM statement_timestamp() - collected_at)), 0)::bigint AS age')
            ->first() : null;
        if ($snapshot === null) {
            $messages = Resource::Message->query()->select('status')->selectRaw('count(*) as total')
                ->groupBy('status')->pluck('total', 'status')->all();
            $sendings = DB::select(<<<'SQL'
                SELECT channel, status, count(*) AS total FROM sendings
                GROUP BY GROUPING SETS ((channel), (status))
                SQL);
        } else {
            $counts = json_decode($snapshot->counts, flags: JSON_THROW_ON_ERROR);
            $messages = (array) $counts->messages;
            $sendings = $counts->sendings;
        }

        $channels = array_fill_keys(Resource::Channel->query()->orderBy('code')->pluck('code')->all(), 0);
        $statuses = [];
        foreach ($sendings as $row) {
            if ($row->channel !== null && array_key_exists($row->channel, $channels)) {
                $channels[$row->channel] = $row->total;
            } elseif ($row->status !== null) {
                $statuses[$row->status] = $row->total;
            }
        }

        return ['messages' => $messages, 'statuses' => $statuses, 'channels' => $channels, 'age' => $snapshot?->age];
    }
}
