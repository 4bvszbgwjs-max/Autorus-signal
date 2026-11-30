<?php

namespace App\Notifications;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class MessageIntake
{
    public function __construct(private readonly NotificationTemplates $templates) {}
    public function create(array $messages, bool $allowStatus = false): array
    {
        foreach ($messages as $index => $message) {
            self::validateMetadata($message, "messages.$index.metadata");
        }

        $rules = ['messages' => 'array|max:1000', 'messages.*' => 'required|array'];
        $fields = self::rules() + [
            'templateCode' => 'required_with:messages.*.templateLocale,messages.*.templateVersion|string|alpha_dash:ascii|max:64',
            'templateLocale' => ['string', 'max:35', NotificationTemplates::LOCALE],
            'templateVersion' => 'integer|min:1|max:2147483647',
        ];
        if (! $allowStatus) {
            $fields['status'] = 'missing';
        }
        foreach ($fields as $field => $rule) {
            $rules['messages.*.'.$field] = $rule;
        }
        $validated = Validator::make(['messages' => $messages], $rules)->validate();

        try {
            return DB::transaction(function () use ($validated): array {
                $result = [];
                $batch = [];
                $columns = [];
                $now = now();
                $templates = [];
                foreach ($validated['messages'] as $message) {
                    if (isset($message['templateCode'])) {
                        $code = $message['templateCode'];
                        $locale = strtolower($message['templateLocale'] ?? 'ru');
                        $version = isset($message['templateVersion']) ? (int) $message['templateVersion'] : null;
                        $cacheKey = $code.':'.$locale.':'.$version;
                        $template = $templates[$cacheKey] ??= $this->templates->find($code, $locale, $version);
                        $message = array_replace($message, $this->templates->render($template, (array) ($message['metadata'] ?? []), $message));
                    }
                    $eventId = $message['eventId'] ?? '';
                    $row = [
                        ...Arr::except($message, ['eventId', 'channels', 'tags', 'metadata']),
                        'recipientId' => $message['recipientId'] ?? '',
                        'eventId' => $eventId === '' ? (string) Str::uuid() : $eventId,
                        'uuid' => $message['uuid'] ?? (string) Str::uuid(),
                        'expire' => $message['expire'] ?? $now->copy()->addDay(),
                        'mustBeSend' => $message['mustBeSend'] ?? $now,
                        'subject' => $message['subject'] ?? '',
                        'channels' => json_encode($message['channels'] ?? [], JSON_THROW_ON_ERROR),
                        'tags' => json_encode($message['tags'] ?? [], JSON_THROW_ON_ERROR),
                        'metadata' => json_encode($message['metadata'] ?? (object) [], JSON_THROW_ON_ERROR),
                        'createdAt' => $now,
                        'updatedAt' => $now,
                    ];

                    ksort($row);
                    if ($batch !== [] && (array_keys($row) !== $columns || count($batch) === 250)) {
                        array_push($result, ...$this->insertBatch($batch, $columns));
                        $batch = [];
                    }
                    $columns = array_keys($row);
                    $batch[] = $row;
                }
                if ($batch !== []) {
                    array_push($result, ...$this->insertBatch($batch, $columns));
                }

                return $result;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['uuid' => 'The message UUID is already in use.']);
        }
    }

    public static function rules(): array
    {
        return [
            'eventId' => 'nullable|string|max:200',
            'uuid' => 'sometimes|required|uuid',
            'recipientId' => 'sometimes|required|string|max:200',
            'subject' => 'nullable|string|max:200',
            'content' => ['nullable', 'string', new MaxContentBytes],
            'shortContent' => 'nullable|string|max:200',
            'htmlContent' => ['nullable', 'string', new MaxContentBytes],
            'expire' => 'sometimes|required|date',
            'mustBeSend' => 'sometimes|required|date',
            'type' => 'nullable|integer|between:0,2',
            'status' => 'integer|between:0,8',
            'scenario_id' => 'nullable|uuid|exists:scenarios,uuid',
            'channels' => 'array|list',
            'channels.*' => 'string|max:50',
            'tags' => 'array|list',
            'tags.*' => 'string',
            'metadata' => 'sometimes|present',
            'isDeleted' => 'boolean',
        ];
    }

    public static function validateMetadata(array $message, string $field = 'metadata'): void
    {
        if (array_key_exists('metadata', $message)
            && ! is_array($message['metadata']) && ! $message['metadata'] instanceof \stdClass) {
            throw ValidationException::withMessages([$field => 'Metadata must be a JSON object or array.']);
        }
    }

    private function insertBatch(array $rows, array $columns): array
    {
        $grammar = DB::connection()->getQueryGrammar();
        $fields = $grammar->columnize($columns);
        $tuple = '('.implode(', ', array_fill(0, count($columns), '?')).')';
        $tuples = implode(', ', array_fill(0, count($rows), $tuple));
        $bindings = array_merge(...array_map('array_values', $rows));
        $inserted = collect(DB::select(
            "insert into messages ($fields) values $tuples on conflict (\"eventId\") do nothing returning *",
            $bindings,
            false,
        ))->keyBy('eventId');

        $result = [];
        foreach ($rows as $row) {
            $created = $inserted->pull($row['eventId']);
            if ($created !== null) {
                $result[] = Resource::Message->serialize($created);
            }
        }

        return $result;
    }
}
