<?php

namespace App\Http\Controllers\Api\Workforce;

use App\Http\Controllers\Controller;
use App\Models\WorkforceDevice;
use App\Services\Workforce\PunchIngestService;
use App\Services\Workforce\PunchSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PunchController extends Controller
{
    public function __construct(
        private readonly PunchIngestService $ingest,
        private readonly PunchSyncService $sync,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        /** @var WorkforceDevice $device */
        $device = $request->attributes->get('workforce_device');

        $validated = $request->validate([
            'intent' => 'required|string|in:arrival,departure,departure_break,departure_end',
            'pin' => 'nullable|string',
            'choice_token' => 'nullable|string|max:128',
            'idempotency_key' => 'nullable|uuid',
            'uuid' => 'nullable|uuid',
            'client_recorded_at' => 'nullable|date',
            'timezone' => 'nullable|string|max:64',
            'utc_offset_minutes' => 'nullable|integer',
            'trusted_server_anchor_at' => 'nullable|date',
            'device_sequence' => 'nullable|integer|min:1',
        ]);

        if (empty($validated['pin']) && empty($validated['choice_token'])) {
            return response()->json([
                'ok' => false,
                'code' => 'pin_required',
                'message' => 'PIN incorrecto.',
            ], 422);
        }

        $result = $this->ingest->ingestOnline($device, $validated);
        $status = ($result['ok'] ?? false) ? 200 : (($result['requires_choice'] ?? false) ? 409 : 422);

        return response()->json($result, $status);
    }

    public function sync(Request $request): JsonResponse
    {
        /** @var WorkforceDevice $device */
        $device = $request->attributes->get('workforce_device');

        $validated = $request->validate([
            'batch_uuid' => 'nullable|uuid',
            'events' => 'required|array|min:1',
            'events.*.uuid' => 'required|uuid',
            'events.*.idempotency_key' => 'required|string|max:191',
            'events.*.employee_id' => 'required|integer',
            'events.*.type' => 'required|string|in:clock_in,break_start,break_end,clock_out',
            'events.*.origin_recorded_at' => 'required|date',
            'events.*.origin_timezone' => 'nullable|string|max:64',
            'events.*.origin_utc_offset_minutes' => 'nullable|integer',
            'events.*.trusted_server_anchor_at' => 'nullable|date',
            'events.*.device_sequence' => 'nullable|integer|min:1',
            'events.*.meta' => 'nullable|array',
        ]);

        $result = $this->sync->syncBatch(
            $device,
            $validated['events'],
            $validated['batch_uuid'] ?? null,
        );

        $status = ($result['ok'] ?? false) ? 200 : 423;

        return response()->json($result, $status);
    }
}
