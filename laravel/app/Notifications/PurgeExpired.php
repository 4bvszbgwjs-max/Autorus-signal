<?php

namespace App\Notifications;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PurgeExpired
{
    public function preview(int $limit): int
    {
        return DB::query()->fromSub($this->candidates($limit), 'expired_messages')->count();
    }

    public function batch(int $limit): int
    {
        return DB::transaction(function () use ($limit): int {
            $ids = $this->candidates($limit)->lock('for update skip locked')->pluck('id');
            if ($ids->isEmpty()) {
                return 0;
            }

            $locked = Resource::Sending->query()->whereIn('message', $ids)
                ->select('message', 'claimedAt')->orderBy('id')->lockForUpdate();
            // Recheck after acquiring all child locks. A worker can claim while we lock parents.
            $claimed = DB::query()->fromSub($locked, 'locked_sendings')->groupBy('message')
                ->havingRaw('count(*) filter (where "claimedAt" is not null) > 0')->pluck('message');
            $eligible = $ids->diff($claimed)->values();
            Resource::Sending->query()->whereIn('message', $eligible)->delete();

            return Resource::Message->query()->whereIn('id', $eligible)->delete();
        }, 3);
    }

    private function candidates(int $limit): Builder
    {
        return Resource::Message->query()->select('id')->where('expire', '<=', now())
            ->whereNotExists(fn (Builder $query) => $query->from('sendings')
                ->whereColumn('sendings.message', 'messages.id')->whereNotNull('claimedAt'))
            ->orderBy('expire')->orderBy('id')->limit($limit);
    }
}
