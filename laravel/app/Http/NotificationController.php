<?php

namespace App\Http;

use App\Notifications\DeliverSendings;
use App\Notifications\MessageIntake;
use App\Notifications\NotificationRecords;
use App\Notifications\NotificationStatus as Status;
use App\Notifications\Resource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class NotificationController
{
    private const DEFAULT_PAGE_SIZE = 100;

    public function index(Request $request, string $resource): JsonResponse
    {
        $resource = Resource::from($resource);
        $query = $resource->query();
        $rules = ['page' => 'integer|min:1', 'limit' => 'integer|min:1|max:1000'];
        if (in_array($resource, [Resource::Message, Resource::Sending], true)) {
            $rules['pagination'] = 'in:cursor';
            $rules['cursor'] = 'string|max:200';
        }
        foreach ($resource->filters() as $field) {
            $rules[$field] = match ($field) {
                'id', 'status', 'type', 'message', 'messageType', 'level' => 'integer',
                'isDeleted', 'byDefault' => 'in:0,1,true,false,True,False',
                'uuid' => $resource === Resource::Message ? 'uuid' : 'string',
                default => 'string',
            };
        }
        foreach ($resource->dates() as $field) {
            $rules[$field.'_after'] = 'date';
            $rules[$field.'_before'] = 'date';
        }
        $filters = Validator::make($request->query(), $rules)->validate();

        foreach ($resource->filters() as $field) {
            if (isset($filters[$field])) {
                $value = in_array($field, ['isDeleted', 'byDefault'], true) ? filter_var($filters[$field], FILTER_VALIDATE_BOOLEAN) : $filters[$field];
                $query->where($field, $value);
            }
        }
        foreach ($resource->dates() as $field) {
            foreach (['_after' => '>=', '_before' => '<='] as $suffix => $operator) {
                if (isset($filters[$field.$suffix])) {
                    $query->where($field, $operator, $filters[$field.$suffix]);
                }
            }
        }

        $limit = (int) ($filters['limit'] ?? self::DEFAULT_PAGE_SIZE);
        $page = (int) ($filters['page'] ?? 1);
        if ($resource === Resource::EventLog) {
            $query->orderByDesc('timestamp')->orderByDesc('id');
        } else {
            $query->orderBy($resource->key());
        }
        if (($filters['pagination'] ?? null) === 'cursor' || isset($filters['cursor'])) {
            $cursor = RecordCursor::decode($filters['cursor'] ?? null);
            if (isset($filters['cursor']) && $cursor === null) {
                throw ValidationException::withMessages(['cursor' => 'Invalid pagination cursor.']);
            }
            if (isset($filters['page'])) {
                throw ValidationException::withMessages(['page' => 'Use either a page number or cursor pagination.']);
            }

            $result = $query->cursorPaginate($limit, cursor: $cursor);

            return response()->json([
                'meta' => [
                    'limit' => $limit,
                    'next_cursor' => $result->nextCursor()?->encode(),
                    'previous_cursor' => $result->previousCursor()?->encode(),
                ],
                'data' => array_map($resource->serialize(...), $result->items()),
            ]);
        }
        $result = $query->paginate($limit, page: $page);
        abort_if($page > $result->lastPage(), 404);

        return response()->json([
            'meta' => ['total' => $result->total(), 'limit' => $limit, 'page' => $page],
            'data' => array_map($resource->serialize(...), $result->items()),
        ]);
    }

    public function show(string $resource, string $key): JsonResponse
    {
        $resource = Resource::from($resource);
        abort_if($resource->key() === 'id' && filter_var($key, FILTER_VALIDATE_INT) === false, 404);
        $row = $resource->query()->where($resource->key(), $key)->first();
        abort_if($row === null, 404);

        return $this->respond($resource->serialize($row));
    }

    public function createMessage(Request $request, MessageIntake $intake): JsonResponse
    {
        $payload = $this->payload($request);
        $created = $intake->create($payload);

        return response()->json([
            'meta' => ['submitted' => count($payload), 'created' => count($created), 'duplicates' => count($payload) - count($created)],
            'data' => $created,
        ]);
    }

    public function removeMessages(Request $request, NotificationRecords $records): JsonResponse
    {
        $ids = $this->validatedKeys($request, 'uuid', 'uuid');
        DB::transaction(function () use ($ids, $records): void {
            $messageIds = Resource::Message->query()->whereIn('uuid', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
            $sendings = Resource::Sending->query()->whereIn('message', $messageIds);
            $records->lockIdleSendingsForMessages($sendings);
            $sendings->delete();
            Resource::Message->query()->whereIn('id', $messageIds)->delete();
        }, 3);

        return $this->respond(true);
    }

    public function removeSendings(Request $request, NotificationRecords $records): JsonResponse
    {
        $ids = $this->validatedKeys($request, 'id', 'integer');
        $records->deleteSendings(Resource::Sending->query()->whereIn('id', $ids));

        return $this->respond(true);
    }

    public function updateSendingStatus(Request $request, NotificationRecords $records): JsonResponse
    {
        $statuses = [
            'sent' => Status::SENT->value,
            'sending' => Status::SENT->value,
            'unsent' => Status::UNSENT->value,
            'undelivered' => Status::UNDELIVERED->value,
            'delivered' => Status::DELIVERED->value,
        ];
        $items = $this->payload($request);
        foreach ($items as $key => $item) {
            $item = array_change_key_case($item, CASE_LOWER);
            $status = $item['status'] ?? Status::DELIVERED->value;
            $items[$key] = [
                'uuid' => $item['uuid'] ?? $item['messageuuid'] ?? null,
                'channel' => $item['channel'] ?? null,
                'status' => is_string($status) ? ($statuses[strtolower($status)] ?? $status) : $status,
            ];
        }
        $validated = Validator::make(['items' => $items], [
            'items' => 'array|max:1000',
            'items.*.uuid' => 'required|string|max:200',
            'items.*.channel' => 'nullable|string|max:50',
            'items.*.status' => 'required|integer|between:3,8',
        ])->validate();

        $result = DB::transaction(function () use ($validated, $records): array {
            if ($validated['items'] === []) {
                return [];
            }
            $updated = [];
            $changes = [];
            [$unscoped, $scoped] = collect($validated['items'])->partition(fn (array $item) => $item['channel'] === null);
            $sendings = Resource::Sending->query()->where(function ($query) use ($unscoped, $scoped): void {
                if ($unscoped->isNotEmpty()) {
                    $query->whereIn('uuid', $unscoped->pluck('uuid')->uniqueStrict()->values());
                }
                foreach ($scoped as $item) {
                    $query->orWhere(fn ($target) => $target->where('uuid', $item['uuid'])->where('channel', $item['channel']));
                }
            });
            $parentIds = (clone $sendings)->whereNotNull('message')->distinct()->pluck('message');
            $parents = Resource::Message->query()->whereIn('id', $parentIds)->orderBy('id')->lockForUpdate()->pluck('id');
            // Follow the worker's lock order. A callback must not change a claimed row's status.
            $locked = $records->lockIdleSendings($sendings);
            $lockedParents = $parents->flip();
            // Another request can reassign a sending while the callback is waiting on a parent lock.
            abort_if($locked->contains(
                fn (object $sending) => $sending->message !== null && ! $lockedParents->has($sending->message),
            ), 409);
            $byUuid = $locked->groupBy('uuid');

            foreach ($validated['items'] as $item) {
                $matches = $byUuid->get($item['uuid'], collect());
                if (isset($item['channel'])) {
                    $matches = $matches->whereStrict('channel', $item['channel']);
                }
                abort_if($matches->count() > 1, 409);
                if ($matches->isEmpty()) {
                    continue;
                }
                $sending = $matches->first();
                $status = (int) $item['status'];
                $current = $changes[$sending->id]['status'] ?? $sending->status;
                // Evaluate repeated entries in their original order against the locked or staged status.
                $blocksDowngrade = ($current >= Status::READ->value && $status < Status::READ->value)
                    || ($current >= Status::DELIVERED->value && $status < Status::DELIVERED->value);
                if ($blocksDowngrade) {
                    continue;
                }
                $changes[$sending->id] = ['id' => $sending->id, 'status' => $status];
                $updated[] = ['uuid' => $item['uuid'], 'status' => $status];
            }

            if ($changes !== []) {
                DB::update(<<<'SQL'
                    UPDATE sendings AS s
                    SET status = batch.status, "updatedAt" = ?
                    FROM jsonb_to_recordset(CAST(? AS jsonb)) AS batch(id bigint, status smallint)
                    WHERE s.id = batch.id
                    SQL, [now(), json_encode(array_values($changes), JSON_THROW_ON_ERROR)]);
            }

            DeliverSendings::refreshMessages($parents->all());

            return $updated;
        }, 3);

        return $this->respond($result);
    }

    private function validatedKeys(Request $request, string $key, string $rule): array
    {
        $validated = Validator::make(['items' => $this->payload($request)], [
            'items' => 'array|max:1000',
            "items.*.$key" => "required|$rule",
        ])->validate();

        return array_column($validated['items'], $key);
    }

    private function payload(Request $request): array
    {
        return array_map('get_object_vars', JsonPayload::objects($request->getContent()));
    }

    private function respond(mixed $data): JsonResponse
    {
        return response()->json(['meta' => (object) [], 'data' => $data]);
    }
}
