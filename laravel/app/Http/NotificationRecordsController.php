<?php

namespace App\Http;

use App\Notifications\ManualSendingIntake;
use App\Notifications\NotificationRecords;
use App\Notifications\Resource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

final class NotificationRecordsController
{
    public function createSending(Request $request, ManualSendingIntake $intake): JsonResponse
    {
        $input = JsonPayload::object($request->getContent());
        Validator::make($input, ['status' => 'missing'])->validate();

        $keys = $request->headers->all('Idempotency-Key');
        abort_if(count($keys) > 1 || ($keys !== [] && ! preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $keys[0])),
            400, 'Invalid Idempotency-Key.');
        $result = $intake->create($input, $keys[0] ?? null);

        return $this->respond($result['record'], $result['created'] ? 201 : 200);
    }

    public function update(Request $request, NotificationRecords $records, string $record, string $key): JsonResponse
    {
        $id = $this->id($key);
        $replace = $request->isMethod('PUT');
        $input = get_object_vars(JsonPayload::singleObject($request->getContent()));
        Validator::make($input, ['status' => 'missing'])->validate();
        $data = match (Resource::from($record)) {
            Resource::Message => $records->updateMessage($id, $input),
            Resource::Sending => $records->saveSending($input, $id, $replace),
        };

        return $this->respond($data);
    }

    public function delete(NotificationRecords $records, string $record, string $key): Response
    {
        $records->delete(Resource::from($record), $this->id($key));

        return response()->noContent();
    }

    private function id(string $key): int
    {
        $id = filter_var($key, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        return $id;
    }

    private function respond(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['meta' => (object) [], 'data' => $data], $status);
    }
}
