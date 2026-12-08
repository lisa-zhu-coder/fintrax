<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Portal\PortalAccessService;
use App\Services\Workforce\PinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PortalPinController extends Controller
{
    public function reveal(Request $request, PortalAccessService $access, PinService $pins): JsonResponse
    {
        $employee = $this->employee($request);
        $this->confirm($request, $access);

        try {
            $pin = $pins->reveal($employee);
        } catch (ValidationException $e) {
            return $this->secret(response()->json([
                'message' => collect($e->errors())->flatten()->first(),
            ], 422));
        }

        return $this->secret(response()->json(['pin' => $pin]));
    }

    public function regenerate(Request $request, PortalAccessService $access, PinService $pins): JsonResponse|RedirectResponse
    {
        $employee = $this->employee($request);
        $request->validate([
            'confirm' => ['accepted'],
        ], [
            'confirm.accepted' => 'Confirma que quieres un PIN nuevo. El anterior dejará de valer.',
        ]);
        $this->confirm($request, $access);
        $pins->regenerate($employee, $request->user()->id);

        $message = 'Tu PIN de fichaje ya es nuevo. El anterior ya no vale. Puedes consultarlo con Mostrar PIN.';
        if ($request->expectsJson()) {
            return $this->secret(response()->json(['message' => $message]));
        }

        return redirect()
            ->route('portal.perfil.seguridad')
            ->with('status', $message);
    }

    private function confirm(Request $request, PortalAccessService $access): void
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
        ], [
            'current_password.required' => 'Escribe tu contraseña actual.',
        ]);
        $access->confirmCurrentPassword($request->user(), $data['current_password']);
    }

    private function employee(Request $request): Employee
    {
        $employee = $request->attributes->get('portal_employee');
        $user = $request->user();
        if (! $employee instanceof Employee || ! $user || (int) $employee->user_id !== (int) $user->id) {
            abort(403);
        }
        if (! $user->isActiveAccount() || ! $user->portalAccessIsActive()) {
            abort(403);
        }

        return $employee;
    }

    private function secret(JsonResponse $response): JsonResponse
    {
        return $response
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }
}
