<?php

namespace App\Http;

use App\Notifications\ProviderKind;
use Illuminate\Http\JsonResponse;

final class OpenApiController
{
    public function __invoke(): JsonResponse
    {
        $object = ['type' => 'object'];
        $items = ['type' => 'array', 'items' => $object];
        $singleOrBatch = ['oneOf' => [$object, $items]];
        $pagination = [
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]],
            ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
                'description' => 'Limits the returned records. meta.limit reports the effective page size (default 100).'],
        ];

        $ping = $this->operation('getPing', 200);
        $ping['security'] = [];
        $paths = [
            '/ping/' => ['get' => $ping],
            '/ready/' => ['get' => [
                'operationId' => 'getReadiness',
                'security' => [],
                'responses' => [
                    200 => ['description' => 'PostgreSQL is reachable'],
                    503 => ['description' => 'PostgreSQL is unavailable'],
                ],
            ]],
            '/ready/workers' => ['get' => [
                'operationId' => 'getWorkerReadiness',
                'security' => [],
                'responses' => [
                    200 => ['description' => 'Configured worker groups have recent heartbeats, or worker checks are disabled'],
                    503 => ['description' => 'A worker group heartbeat is missing or stale, or PostgreSQL is unavailable'],
                ],
            ]],
            '/metrics' => ['get' => [
                'operationId' => 'getMetrics',
                'security' => (string) config('homer.metrics_token') !== '' ? [['metricsBearerAuth' => []]] : [],
                'responses' => [401 => ['description' => 'Invalid monitoring token when authentication is enabled'], 200 => [
                    'description' => 'Homer metrics in Prometheus text exposition format',
                    'content' => ['text/plain' => ['schema' => ['type' => 'string']]],
                ]],
            ]],
        ];
        foreach (['channel', 'message', 'recipient', 'scenario', 'sending', 'eventlog'] as $resource) {
            $base = '/api/v1/'.$resource.'/';
            $id = $resource === 'channel' ? 'code' : 'id';
            $paths[$base]['get'] = [...$this->operation('list_'.$resource, 200), 'parameters' => $pagination];
            if (in_array($resource, ['message', 'sending'], true)) {
                array_push($paths[$base]['get']['parameters'],
                    ['name' => 'pagination', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['cursor']],
                        'description' => 'Cursor mode returns meta.limit, meta.next_cursor and meta.previous_cursor without counting all matches.'],
                    ['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 200],
                        'description' => 'An opaque cursor returned by the preceding request. Retain all filters. Do not combine with page.'],
                );
            }
            $detail = $base.'{'.$id.'}/';
            $paths[$detail] = [
                'parameters' => [[
                    'name' => $id, 'in' => 'path', 'required' => true,
                    'schema' => ['type' => $id === 'id' ? 'integer' : 'string'],
                ]],
                'get' => $this->operation('get_'.$resource, 200),
            ];
            if ($resource === 'eventlog') {
                $paths[$base]['get']['parameters'][] = ['name' => 'level', 'in' => 'query', 'schema' => ['type' => 'integer']];
                $paths[$base]['get']['description'] = 'Returns delivery events including an integer level. Use the level parameter to filter them.';
                continue;
            }

            $input = $this->input($resource);
            $create = $resource === 'message'
                ? ['oneOf' => [$input, ['type' => 'array', 'items' => $input]]]
                : $input;
            $paths[$base]['post'] = $this->operation('create_'.$resource, $resource === 'message' ? 200 : 201, $create, $resource === 'sending' ? [409, 410] : []);
            if ($resource === 'message') {
                $paths[$base]['post']['description'] = 'New notifications start at status 0. Omit status. The response data contains only created notifications in request order. Meta reports submitted, created and duplicates. A conflict on UUID rolls back the entire request.';
            }
            if ($resource === 'sending') {
                $paths[$base]['post']['description'] = 'New sendings start at status 0. Omit status from the request. '
                    .'Reuse the same Idempotency-Key for retries of one manual sending.';
                $paths[$base]['post']['parameters'][] = [
                    'name' => 'Idempotency-Key', 'in' => 'header',
                    'schema' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9._:-]{1,128}$'],
                ];
                $paths[$base]['post']['responses'][200] = [
                    ...$paths[$base]['post']['responses'][201],
                    'description' => 'The sending already exists for this key. Returns its current record.',
                ];
                $paths[$base]['post']['responses'][409]['description'] = 'The key was already used with a different payload.';
                $paths[$base]['post']['responses'][410]['description'] = 'The original sending was deleted. The key stays reserved.';
            }
            unset($input['required']);
            $paths[$detail]['patch'] = $this->operation('patch_'.$resource, 200, $input, [404, 409]);
            $paths[$detail]['put'] = $this->operation('replace_'.$resource, 200, $resource === 'sending' ? $this->input($resource) : $input, [404, 409]);
            $paths[$detail]['delete'] = $this->operation('delete_'.$resource, 204, errors: [404, 409]);
            if ($resource === 'message') {
                $paths[$detail]['delete']['description'] = 'Cancels pending sendings and preserves sending history. Returns 409 if a sending is being delivered.';
            }
            if ($resource === 'channel') {
                $paths[$detail]['delete']['description'] = 'Disables the channel while retaining delivery history. Set isDeleted to false to enable it.';
                $paths[$base]['get']['description'] = 'Use code as the channel identifier. The legacy id field is deprecated.';
            }
            if (in_array($resource, ['message', 'sending'], true)) {
                foreach (['patch', 'put'] as $method) {
                    $paths[$detail][$method]['description'] = 'Updates record data. Omit status from the request.';
                }
            }
        }

        foreach ([
            'message/bulk/remove' => 'remove_messages',
            'sending/bulk/remove' => 'remove_sendings',
            'sending/status' => 'update_sending_status',
            'recipient/bulk/upsert' => 'upsert_recipients',
            'recipient/list/phone' => 'list_recipient_phones',
        ] as $path => $operation) {
            $paths['/api/v1/'.$path.'/']['patch'] = $this->operation(
                $operation, 200, $operation === 'list_recipient_phones' ? null : $singleOrBatch, [409],
            );
        }
        $paths['/api/v1/message/bulk/remove/']['patch']['description'] =
            'Deletes matching messages and their sendings. Returns 409 if a sending is being delivered.';
        $paths['/api/v1/sending/status/']['patch']['description'] =
            'Accepts provider statuses 3 through 8. The legacy sending alias maps to sent (3). Queue statuses 0 through 2 are rejected.';
        $paths['/api/v1/sending/status/']['patch']['security'] = [['callbackBearerAuth' => []]];

        return response()->json([
            'openapi' => '3.0.3',
            'info' => ['title' => config('homer_admin.brand').' API', 'version' => '1.0.0'],
            'security' => [['bearerAuth' => []]],
            'paths' => $paths,
            'components' => [
                'x-channel-providers' => array_map(static fn (ProviderKind $provider): array => [
                    'code' => $provider->value,
                    'name' => $provider->label(),
                    'destinationField' => $provider->destinationField(),
                    'configFields' => $provider->configFields(),
                ], ProviderKind::cases()),
                'securitySchemes' => [
                    'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer'],
                    'callbackBearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'Dedicated provider callback token.'],
                    'metricsBearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'Optional monitoring token.'],
                ],
                'schemas' => [
                    'Envelope' => [
                        'type' => 'object', 'required' => ['meta', 'data'],
                        'properties' => ['meta' => $object, 'data' => new \stdClass],
                    ],
                    'Errors' => [
                        'type' => 'object', 'required' => ['errors'],
                        'properties' => ['errors' => ['type' => 'array', 'items' => [
                            'type' => 'object', 'required' => ['code', 'source', 'message'],
                            'properties' => array_fill_keys(['code', 'source', 'message'], ['type' => 'string']),
                        ]]],
                    ],
                ],
            ],
        ]);
    }

    private function input(string $resource): array
    {
        $text = ['type' => 'string'];
        $object = ['type' => 'object'];
        $required = match ($resource) {
            'channel' => ['code', 'name', 'sender'],
            'recipient' => ['phone'],
            'sending' => ['channel', 'content'],
            default => [],
        };
        $properties = array_fill_keys($required, $text);
        $properties += match ($resource) {
            'channel' => ['config' => [...$object, 'nullable' => true, 'description' => 'Read responses return an empty object. On update use null to clear stored settings.']],
            'recipient' => [
                'applicationFirebaseToken' => [...$text, 'nullable' => true, 'description' => 'Read responses return an empty string. On update use null to clear the stored token.'],
                'quietHours' => ['type' => 'object', 'nullable' => true, 'required' => ['timezone', 'start', 'end'],
                    'properties' => ['timezone' => $text, 'start' => $text, 'end' => $text]],
                'telegramChatId' => [...$text, 'nullable' => true, 'description' => 'Telegram chat ID as a string or an @username supported by the Bot API.'],
            ],
            'message' => [
                'templateCode' => [...$text, 'description' => 'Template code for rendering during intake.'],
                'templateLocale' => [...$text, 'default' => 'ru'],
                'templateVersion' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Omit to use the latest version for the chosen locale.'],
                'recipientId' => [...$text, 'description' => 'Optional when the delivery address is resolved from metadata.'],
                'eventId' => $text,
                'content' => [...$text, 'nullable' => true, 'description' => 'Maximum 256 KiB in UTF-8.'],
                'htmlContent' => [...$text, 'nullable' => true, 'description' => 'Maximum 256 KiB in UTF-8.'],
                'channels' => ['type' => 'array', 'items' => $text, 'description' => 'Requested channels before preparation. After preparation, reads return the resolved list.'],
                'metadata' => ['oneOf' => [$object, ['type' => 'array', 'items' => new \stdClass]]],
            ],
            default => [],
        };

        return ['type' => 'object']
            + ($required === [] ? [] : ['required' => $required])
            + ($properties === [] ? [] : ['properties' => $properties]);
    }

    private function operation(string $id, int $status, ?array $input = null, array $errors = []): array
    {
        $content = static fn (string $schema): array => [
            'application/json' => ['schema' => ['$ref' => '#/components/schemas/'.$schema]],
        ];
        $responses = [
            $status => ['description' => 'Success'] + ($status === 204 ? [] : ['content' => $content('Envelope')]),
        ];
        foreach (array_unique([400, 401, 429, ...($input !== null ? [413] : []), ...$errors]) as $error) {
            $responses[$error] = ['description' => 'Request rejected', 'content' => $content('Errors')];
        }

        return ['operationId' => $id, 'responses' => $responses]
            + ($input === null ? [] : ['requestBody' => [
                'required' => true, 'content' => ['application/json' => ['schema' => $input]],
            ]]);
    }
}
