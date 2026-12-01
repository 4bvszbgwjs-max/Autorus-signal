<?php

namespace App\Notifications;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class NotificationRecords
{
    public function updateMessage(int $id, array $input): array
    {
        MessageIntake::validateMetadata($input);
        $query = Resource::Message->query()->where('id', $id);

        try {
            return DB::transaction(function () use ($query, $input, $id): array {
                $current = (clone $query)->lockForUpdate()->first() ?? abort(404);
                $rules = MessageIntake::rules();
                $rules['eventId'] = 'sometimes|required|string|max:200';
                if (($input['scenario_id'] ?? null) === $current->scenario_id) {
                    $rules['scenario_id'] = 'nullable|uuid';
                }
                $data = Validator::make($input, $rules)->validate();
                if (isset($data['type'])) {
                    $data['type'] = (int) $data['type'];
                }
                if ($current->status !== NotificationStatus::NEW->value) {
                    if (array_key_exists('type', $data) && $data['type'] !== $current->type) {
                        throw ValidationException::withMessages(['type' => 'Тип уведомления зафиксирован после подготовки отправок.']);
                    }
                    if (isset($data['status']) && (int) $data['status'] === NotificationStatus::NEW->value) {
                        throw ValidationException::withMessages(['status' => 'Подготовленное уведомление нельзя вернуть в очередь подготовки.']);
                    }
                }
                foreach (['metadata', 'channels', 'tags'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $data[$field] = json_encode($data[$field], JSON_THROW_ON_ERROR);
                    }
                }
                if (array_key_exists('subject', $data) && $data['subject'] === null) {
                    $data['subject'] = '';
                }
                if ($data['isDeleted'] ?? false) {
                    $this->lockIdleSendingsForMessages(Resource::Sending->query()->where('message', $id));
                }
                if ($current->status === NotificationStatus::NEW->value
                    && array_intersect_key($data, ['type' => true, 'scenario_id' => true, 'status' => true]) !== []) {
                    $routing = array_intersect_key($data, ['type' => true, 'scenario_id' => true]);
                    if (MarketingDelivery::requiresConsent($current)
                        || MarketingDelivery::requiresConsent((object) array_replace((array) $current, $routing))) {
                        Resource::Sending->query()->where('message', $id)->where('requiresMarketingConsent', false)
                            ->update(['requiresMarketingConsent' => true]);
                    }
                }
                (clone $query)->update([...$data, 'updatedAt' => now()]);

                return Resource::Message->serialize($query->first());
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $detail = $exception->errorInfo[2] ?? '';
            $field = str_contains($detail, 'messages_eventid_unique') || str_contains($detail, 'notification_event_receipts_pkey')
                ? 'eventId' : 'uuid';
            throw ValidationException::withMessages([$field => 'This value is already in use.']);
        }
    }

    public function saveSending(array $input, ?int $id = null, bool $replace = false, bool $restoreMarketingConsent = false): array
    {
        $required = $id === null || $replace ? 'required' : 'sometimes|required';
        $data = Validator::make($input, [
            'uuid' => 'string|max:200',
            'expire' => 'sometimes|required|date',
            'mustBeSend' => 'sometimes|required|date',
            'subject' => 'string|max:200',
            'content' => [...explode('|', $required), 'string', new MaxContentBytes],
            'destination' => 'string|max:200',
            'channel' => "$required|string|max:50|exists:channels,code",
            'message' => 'nullable|integer|exists:messages,id',
            'status' => 'integer|between:0,8',
            'isDeleted' => 'boolean',
        ])->validate();

        if ($restoreMarketingConsent) {
            $data['requiresMarketingConsent'] = true;
        }

        return DB::transaction(function () use ($data, $id): array {
            $now = now();
            if ($id === null) {
                $parent = isset($data['message']) ? (int) $data['message'] : null;
                if ($parent !== null) {
                    $this->lockMessages([$parent], $parent);
                }
                $id = Resource::Sending->query()->insertGetId($data + [
                    'requiresMarketingConsent' => $parent !== null && $this->hasMarketingParent([$parent]),
                    'uuid' => '',
                    'expire' => $now->copy()->addDay(),
                    'mustBeSend' => $now,
                    'createdAt' => $now,
                    'updatedAt' => $now,
                ]);
                if ($parent !== null && ! ($data['isDeleted'] ?? false)) {
                    DeliverSendings::refreshMessages([$parent]);
                }
            } else {
                $query = Resource::Sending->query()->where('id', $id);
                // Preparation deduplicates routes while holding the message lock.
                $locksParent = array_intersect_key($data, array_flip(['message', 'isDeleted', 'status', 'channel', 'destination'])) !== [];
                if ($locksParent) {
                    $previous = (clone $query)->first(['message']) ?? abort(404);
                    $nextParent = array_key_exists('message', $data) ? $data['message'] : $previous->message;
                    $nextParent = $nextParent === null ? null : (int) $nextParent;
                    // Follow the same parent-before-sending lock order as delivery, callbacks and deletion.
                    $parentIds = array_filter([$previous->message, $nextParent], static fn ($parent) => $parent !== null);
                    $parents = $this->lockMessages($parentIds, $nextParent);
                }
                $row = (clone $query)->lockForUpdate()->first() ?? abort(404);
                abort_if($row->claimedAt !== null, 409);
                if ($locksParent) {
                    // The sending may have been reassigned while waiting for the parent locks.
                    abort_if($row->message !== $previous->message, 409);
                    if ($nextParent !== $row->message && ! $row->requiresMarketingConsent && $this->hasMarketingParent($parents->all())) {
                        $data['requiresMarketingConsent'] = true;
                    }
                }
                $query->update([...$data, 'updatedAt' => $now]);
                if ($locksParent && ($nextParent !== $row->message
                    || (array_key_exists('isDeleted', $data) && (bool) $data['isDeleted'] !== $row->isDeleted)
                    || (isset($data['status']) && (int) $data['status'] !== $row->status))) {
                    DeliverSendings::refreshMessages($parents->all());
                }
            }

            return Resource::Sending->serialize(Resource::Sending->query()->where('id', $id)->first());
        }, 3);
    }

    public function delete(Resource $resource, int $id): void
    {
        $query = $resource->query()->where('id', $id);
        if ($resource === Resource::Sending) {
            $this->deleteSendings($query, mustExist: true);

            return;
        }

        DB::transaction(function () use ($query, $id): void {
            abort_if((clone $query)->lockForUpdate()->first() === null, 404);
            $sendings = Resource::Sending->query()->where('message', $id);
            $this->lockIdleSendingsForMessages($sendings);
            // Finish pending children before the foreign key detaches them.
            $sendings->whereIn('status', [NotificationStatus::NEW->value, NotificationStatus::READY->value])->update([
                'status' => NotificationStatus::UNSENT->value,
                'deliveryError' => 'message_deleted',
                'retryAt' => null,
                'updatedAt' => now(),
            ]);
            $query->delete();
        }, 3);
    }

    public function deleteSendings(Builder $sendings, bool $mustExist = false): void
    {
        DB::transaction(function () use ($sendings, $mustExist): void {
            // Lock parents before sendings, in the same order as callbacks and delivery.
            $parentIds = (clone $sendings)->whereNotNull('message')->distinct()->pluck('message');
            $lockedParents = $this->lockMessages($parentIds->all())->flip();
            $locked = $this->lockIdleSendings($sendings);
            abort_if($mustExist && $locked->isEmpty(), 404);
            abort_if($locked->contains(
                fn (object $sending) => $sending->message !== null && ! $lockedParents->has($sending->message),
            ), 409);
            Resource::Sending->query()->whereIntegerInRaw('id', $locked->pluck('id'))->delete();

            DeliverSendings::refreshMessages($locked->pluck('message')->filter()->unique()->values()->all());
        }, 3);
    }

    public function lockIdleSendings(Builder $query): Collection
    {
        $sendings = (clone $query)->orderBy('id')->lockForUpdate()->get(['id', 'uuid', 'channel', 'message', 'status', 'claimedAt']);
        abort_if($sendings->contains(fn (object $sending) => $sending->claimedAt !== null), 409);

        return $sendings;
    }

    public function lockIdleSendingsForMessages(Builder $query): void
    {
        $locked = (clone $query)->select('claimedAt')->orderBy('id')->lockForUpdate();
        // Aggregate above the lock so all matching sendings are locked without materializing them in PHP.
        $claimed = DB::query()->fromSub($locked, 'locked_sendings')
            ->selectRaw('count(*) filter (where "claimedAt" is not null) as claimed')->first()->claimed;
        abort_if($claimed > 0, 409);
    }

    private function hasMarketingParent(array $ids): bool
    {
        return Resource::Message->query()->whereIntegerInRaw('id', $ids)->get(['status', 'type', 'scenario_id'])
            ->contains(static fn (object $message): bool => MarketingDelivery::requiresConsent($message));
    }

    private function lockMessages(array $ids, ?int $requiredId = null): Collection
    {
        $parents = Resource::Message->query()->whereIntegerInRaw('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
        if ($requiredId !== null && ! $parents->containsStrict($requiredId)) {
            throw ValidationException::withMessages(['message' => 'The selected message is invalid.']);
        }

        return $parents;
    }
}
