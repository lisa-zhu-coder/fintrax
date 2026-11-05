<?php

namespace App\Http\Controllers\Api\Workforce;

use App\Http\Controllers\Controller;
use App\Models\WorkforceDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TerminalController extends Controller
{
    public function bootstrap(Request $request): JsonResponse
    {
        /** @var WorkforceDevice $device */
        $device = $request->attributes->get('workforce_device');
        $store = $device->store()->withoutGlobalScopes()->first();

        return response()->json([
            'ok' => true,
            'server_time' => now()->toIso8601String(),
            'device' => [
                'uuid' => $device->uuid,
                'name' => $device->name,
                'theme' => $device->theme,
                'last_synced_at' => optional($device->last_synced_at)?->toIso8601String(),
            ],
            'store' => [
                'id' => $store?->id,
                'name' => $store?->name,
            ],
            'company_id' => $device->company_id,
            'offline_pin_enabled' => (bool) config('workforce.offline_pin.enabled', false),
            'offline_events_require_review' => (bool) config('workforce.offline_events_require_review', true),
            'offline_credential_ttl_hours' => (int) config('workforce.offline_credential_ttl_hours', 12),
            'messages' => [
                'synced' => 'Fichaje registrado y sincronizado.',
                'local_pending' => 'Fichaje guardado localmente, pendiente de sincronización.',
                'invalid_pin' => 'PIN incorrecto.',
                'duplicate_in' => 'Entrada ya registrada.',
                'out_without_in' => 'Salida sin entrada previa.',
                'must_return' => 'Debes regresar del descanso. Pulsa LLEGADA.',
                'save_error' => 'Error al guardar el fichaje.',
                'sync_error' => 'Error de sincronización.',
                'offline_unavailable' => 'Sin conexión: el fichaje automático no está disponible. Anota la hora y regularízala en Fintrax cuando haya red.',
                'storage_error' => 'No se pudo guardar en este dispositivo. Anota la hora manualmente y avisa a administración.',
                'choice_break' => 'Me voy al descanso',
                'choice_end' => 'He acabado mi turno',
            ],
        ]);
    }
}
