<?php

namespace App\Http;

use App\Notifications\WorkerHeartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use PDOException;

final class ReadinessController
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::selectOne('select 1');
        } catch (PDOException) {
            return response()->json(['status' => 'unavailable'], 503);
        }

        return response()->json(['status' => 'ready']);
    }

    public function workers(WorkerHeartbeat $heartbeats): JsonResponse
    {
        try {
            $checks = $heartbeats->checks();
        } catch (PDOException) {
            return response()->json(['status' => 'unavailable'], 503);
        }

        $ready = ! in_array(false, $checks, true);

        return response()->json([
            'status' => $checks === [] ? 'disabled' : ($ready ? 'ready' : 'unavailable'),
            'workers' => (object) $checks,
        ], $ready ? 200 : 503);
    }
}
