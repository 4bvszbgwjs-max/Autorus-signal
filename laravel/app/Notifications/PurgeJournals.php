<?php

namespace App\Notifications;

use Illuminate\Support\Facades\DB;

final class PurgeJournals
{
    /** @return array<string, int> */
    public function batch(int $limit, bool $dryRun): array
    {
        $results = [];
        foreach (['eventlog' => 'timestamp', 'admin_audit' => 'occurred_at'] as $table => $date) {
            $days = config('homer.retention_days.'.$table);
            $results[$table] = 0;
            if ($days < 1) {
                continue;
            }

            $candidates = DB::table($table)->select('id')->where($date, '<', now()->subDays($days))
                ->orderBy($date)->orderBy('id')->limit($limit);
            $results[$table] = $dryRun
                ? DB::query()->fromSub($candidates, 'eligible')->count()
                : DB::table($table)->whereIn('id', $candidates->lock('for update skip locked'))->delete();
        }

        return $results;
    }
}
