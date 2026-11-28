<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\WorkforceDevice;
use App\Services\Workforce\DeviceAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DeviceAdminController extends Controller
{
    public function __construct(
        private readonly DeviceAuthService $devices,
    ) {
        $this->middleware('permission:hr.workforce_devices.manage');
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => 'required|exists:stores,id',
            'name' => 'required|string|max:120',
            'theme' => 'nullable|in:light,dark,system',
        ]);

        $store = Store::findOrFail($validated['store_id']);
        $user = Auth::user();
        if (! $user->canAccessStore((int) $store->id) && ! $user->isAdmin() && ! $user->isSuperAdmin()) {
            abort(403);
        }

        $result = $this->devices->createPendingDevice(
            $store,
            $validated['name'],
            $validated['theme'] ?? 'system',
            $user->id,
        );

        return response()->json([
            'ok' => true,
            'device_uuid' => $result['device']->uuid,
            'activation_code' => $result['activation_code'],
            'expires_at' => optional($result['device']->activation_expires_at)?->toIso8601String(),
            'message' => 'Introduce este código una sola vez en el iPad. No se volverá a mostrar completo.',
        ], 201);
    }

    public function revoke(int $device): JsonResponse
    {
        $model = WorkforceDevice::withoutGlobalScopes()->findOrFail($device);
        $user = Auth::user();
        if (! $user->canAccessStore((int) $model->store_id) && ! $user->isAdmin() && ! $user->isSuperAdmin()) {
            abort(403);
        }

        $this->devices->revoke($model, Auth::id());

        return response()->json(['ok' => true, 'message' => 'Dispositivo revocado.']);
    }

    public function destroy(int $device): JsonResponse
    {
        $model = WorkforceDevice::withoutGlobalScopes()->findOrFail($device);
        $user = Auth::user();
        if (! $user->canAccessStore((int) $model->store_id) && ! $user->isAdmin() && ! $user->isSuperAdmin()) {
            abort(403);
        }

        $this->devices->removeFromList($model, Auth::id());

        return response()->json(['ok' => true, 'message' => 'Terminal eliminado del listado.']);
    }
}
