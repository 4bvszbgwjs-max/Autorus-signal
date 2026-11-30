<?php

namespace App\Notifications;

use Illuminate\Support\Facades\DB;
use PDOException;

final class WorkerHeartbeat
{
    /** @var array<string, int> */
    private array $lastAttempt = [];

    public function tick(string $kind): void
    {
        if (! in_array($kind, config('homer.readiness_workers'), true)) {
            return;
        }
        $now = hrtime(true);
        if (isset($this->lastAttempt[$kind]) && $now - $this->lastAttempt[$kind] < 10_000_000_000) {
            return;
        }
        $this->lastAttempt[$kind] = $now;

        try {
            DB::statement(<<<'SQL'
                INSERT INTO worker_heartbeats (kind, seen_at) VALUES (?, statement_timestamp())
                ON CONFLICT (kind) DO UPDATE SET seen_at = greatest(worker_heartbeats.seen_at, excluded.seen_at)
                SQL, [$kind]);
        } catch (PDOException $error) {
            logger()->warning('Worker heartbeat could not be saved.', ['worker' => $kind, 'sqlstate' => $error->errorInfo[0] ?? null]);
        }
    }

    /** @return array<string, bool> */
    public function checks(): array
    {
        $workers = config('homer.readiness_workers');
        if ($workers === []) {
            return [];
        }

        $active = DB::table('worker_heartbeats')->whereIn('kind', $workers)
            ->whereRaw("seen_at >= statement_timestamp() - (? * interval '1 second')", [config('homer.worker_heartbeat_timeout')])
            ->pluck('kind')->all();

        return array_combine($workers, array_map(static fn (string $worker): bool => in_array($worker, $active, true), $workers));
    }
}
