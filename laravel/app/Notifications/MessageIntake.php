<?php

namespace App\Notifications;

use App\Http\JsonPayload;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class MessageIntake
{
    public function __construct(private readonly NotificationTemplates $templates) {}

    public function create(array $messages, bool $allowStatus = false, bool $restoreTemplateSnapshot = false): array
    {
        foreach ($messages as $index => $message) {
            self::validateMetadata($message, "messages.$index.metadata");
        }

        $rules = ['messages' => 'array|max:1000', 'messages.*' => 'required|array'];
        $fields = self::rules() + [
            'templateCode' => 'nullable|required_with:messages.*.templateLocale,messages.*.templateVersion|string|alpha_dash:ascii|max:64',
            'templateLocale' => ['nullable', 'string', 'max:35', NotificationTemplates::LOCALE],
            'templateVersion' => 'nullable|integer|min:1|max:2147483647',
        ];
        if ($restoreTemplateSnapshot) {
            $fields['templateCode'] .= '|required';
            $fields['templateLocale'][] = 'required';
            $fields['templateVersion'] .= '|required';
        }
        if (! $allowStatus) {
            $fields['status'] = 'missing';
        }
        foreach ($fields as $field => $rule) {
            $rules['messages.*.'.$field] = $rule;
        }
        $validated = Validator::make(['messages' => $messages], $rules)->validate();
        // Wildcard validation can build sparse rows in field order before their original position.
        ksort($validated['messages'], SORT_NUMERIC);

        try {
            return DB::transaction(function () use ($validated, $restoreTemplateSnapshot): array {
                $result = [];
                $batch = [];
                $columns = [];
                $now = now();
                $templates = [];
                $remainingTemplateBytes = JsonPayload::MAX_BYTES;
                $events = array_map(static fn (array $message): string => ($message['eventId'] ?? '') !== ''
                    ? $message['eventId'] : (string) Str::uuid(), $validated['messages']);
                $keys = array_map(static fn (string $event): string => hash('sha256', $event), $events);
                $reserved = $this->reserveEvents($keys);
                foreach ($validated['messages'] as $index => $message) {
                    if (! isset($reserved[$keys[$index]])) {
                        continue;
                    }
                    unset($reserved[$keys[$index]]);
                    if ($restoreTemplateSnapshot) {
                        $message['templateLocale'] = strtolower($message['templateLocale']);
                    } elseif (isset($message['templateCode'])) {
                        $code = $message['templateCode'];
                        $locale = strtolower($message['templateLocale'] ?? 'ru');
                        $version = isset($message['templateVersion']) ? (int) $message['templateVersion'] : null;
                        $cacheKey = $code.':'.$locale.':'.$version;
                        $template = $templates[$cacheKey] ??= $this->templates->find($code, $locale, $version);
                        $rendered = $this->templates->render($template, (array) ($message['metadata'] ?? []), $message);
                        $textFields = array_intersect_key($rendered, array_flip(['subject', 'shortContent', 'content', 'htmlContent']));
                        foreach ($textFields as $text) {
                            $remainingTemplateBytes -= strlen($text);
                        }
                        if ($remainingTemplateBytes < 0) {
                            throw ValidationException::withMessages(['templateCode' => 'Rendered templates may not exceed 4 MiB per batch.']);
                        }
                        $message = array_replace($message, $rendered);
                    }
                    $row = [
                        ...Arr::except($message, ['eventId', 'channels', 'tags', 'metadata']),
                        'recipientId' => $message['recipientId'] ?? '',
                        'eventId' => $events[$index],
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

    /** @return array<string, true> */
    private function reserveEvents(array $keys): array
    {
        // Keep reservation, template rendering and message inserts in the same transaction.
        $rows = DB::select(<<<'SQL'
            INSERT INTO notification_event_receipts (event_key)
            SELECT DISTINCT event_key
            FROM jsonb_array_elements_text(CAST(? AS jsonb)) AS events(event_key)
            ORDER BY event_key
            ON CONFLICT DO NOTHING
            RETURNING event_key
            SQL, [json_encode(array_values($keys), JSON_THROW_ON_ERROR)], false);

        return array_fill_keys(array_column($rows, 'event_key'), true);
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
