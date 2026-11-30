<?php

namespace App\Http;

use App\Notifications\NotificationStatus;
use App\Notifications\Resource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class MetricsController
{
    public function __invoke(Request $request): Response
    {
        $token = config('homer.metrics_token');
        abort_if(is_string($token) && $token !== '' && ! hash_equals($token, (string) $request->bearerToken()),
            401, 'Authentication required.', ['WWW-Authenticate' => 'Bearer']);

        $seconds = config('homer.metrics_cache_seconds');
        $body = $seconds > 0
            ? Cache::flexible('homer:metrics:v2', [$seconds, 6 * $seconds], $this->collectMetrics(...), ['seconds' => 60])
            : $this->collectMetrics();

        return response($body, 200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8']);
    }

    private function collectMetrics(): string
    {
        $sendings = DB::select(<<<'SQL'
            SELECT channels.code AS channel, sendings.status, count(sendings.id) AS total
            FROM channels
            LEFT JOIN sendings ON sendings.channel = channels.code
            GROUP BY GROUPING SETS ((channels.code), (sendings.status))
            ORDER BY channels.code, sendings.status
            SQL);
        $channels = [];
        $statuses = [];
        foreach ($sendings as $row) {
            if ($row->channel !== null) {
                $channels[$row->channel] = $row->total;
            } elseif ($row->status !== null) {
                $statuses[$row->status] = $row->total;
            }
        }
        $messages = Resource::Message->query()->select('status')->selectRaw('count(*) as total')
            ->groupBy('status')->pluck('total', 'status')->all();

        return $this->gauge('homer_messages_statistics', 'Statistics of messages by statuses', 'Status', $this->statusCounts($messages))
            .$this->gauge('homer_sendings_statistics_status', 'Statistics of sendings by statuses and type of channels', 'Status', $this->statusCounts($statuses))
            .$this->gauge('homer_sendings_statistics_channel', 'Statistics of sendings by statuses and type of channels', 'Channel', $channels)
            .$this->oldestReadyGauge();
    }

    private function oldestReadyGauge(): string
    {
        $oldest = DB::selectOne(<<<'SQL'
            WITH clock AS (SELECT ?::timestamptz AS at)
            SELECT coalesce(floor(max(extract(epoch FROM (
                clock.at - greatest(s."createdAt", s."mustBeSend", s."retryAt")
            )))), 0)::bigint AS seconds
            FROM sendings AS s CROSS JOIN clock
            WHERE s.status IN (0, 1) AND NOT s."isDeleted" AND s.destination <> ''
              AND s.expire > clock.at AND s."mustBeSend" <= clock.at
              AND (s."retryAt" IS NULL OR s."retryAt" <= clock.at)
              AND s."createdAt" <= clock.at
              AND NOT EXISTS (
                  SELECT 1 FROM messages AS m WHERE m.id = s.message AND m."isDeleted"
              )
            SQL, [now()]);
        $name = 'homer_delivery_oldest_ready_seconds';

        return "# HELP $name Seconds that the oldest ready sending has been eligible for delivery.\n"
            ."# TYPE $name gauge\n".$name.' '.$oldest->seconds."\n";
    }

    private function statusCounts(array $counts): array
    {
        $result = [];
        foreach (NotificationStatus::cases() as $status) {
            $result[$status->name] = $counts[$status->value] ?? 0;
        }

        return $result;
    }

    private function gauge(string $name, string $help, string $label, iterable $counts): string
    {
        $output = "# HELP $name $help\n# TYPE $name gauge\n";
        foreach ($counts as $value => $count) {
            $escaped = strtr((string) $value, ["\\" => "\\\\", '"' => '\\"', "\n" => '\\n']);
            $output .= sprintf("%s{%s=\"%s\"} %d\n", $name, $label, $escaped, $count);
        }

        return $output;
    }
}
