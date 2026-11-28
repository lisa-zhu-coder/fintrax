<?php

namespace App\Http\Middleware;

use App\Services\Workforce\DeviceAuthService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateWorkforceDevice
{
    public function __construct(
        private readonly DeviceAuthService $devices,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = $request->bearerToken()
            ?: $request->header('X-Workforce-Device-Token');

        $device = $this->devices->findActiveByToken($header);
        if (! $device) {
            return response()->json([
                'ok' => false,
                'code' => 'device_unauthorized',
                'message' => 'Dispositivo no autorizado o revocado.',
            ], 401);
        }

        // Aísla consultas BelongsToCompany en esta petición
        session(['company_id' => $device->company_id]);
        $request->attributes->set('workforce_device', $device);

        return $next($request);
    }
}
