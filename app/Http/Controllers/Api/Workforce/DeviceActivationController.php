<?php

namespace App\Http\Controllers\Api\Workforce;

use App\Http\Controllers\Controller;
use App\Services\Workforce\DeviceAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeviceActivationController extends Controller
{
    public function __construct(
        private readonly DeviceAuthService $devices,
    ) {
    }

    public function activate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'activation_code' => 'required|string|max:32',
            'device_uid' => 'nullable|string|max:191',
        ]);

        $result = $this->devices->activate(
            $validated['activation_code'],
            $validated['device_uid'] ?? null,
        );

        $device = $result['device'];
        $store = $device->store()->withoutGlobalScopes()->first();

        return response()->json([
            'ok' => true,
            'token' => $result['token'],
            'device' => [
                'uuid' => $device->uuid,
                'name' => $device->name,
                'theme' => $device->theme,
                'store' => [
                    'id' => $device->store_id,
                    'name' => $store?->name,
                ],
                'company_id' => $device->company_id,
            ],
            'server_time' => now()->toIso8601String(),
            'message' => 'Dispositivo activado. Conserva el token de forma segura en el almacenamiento del terminal.',
        ]);
    }
}
