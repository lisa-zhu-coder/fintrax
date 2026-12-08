<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\Workforce\PinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PinAdminController extends Controller
{
    public function __construct(
        private readonly PinService $pins,
    ) {
        $this->middleware('permission:hr.workforce_pins.manage');
    }

    public function store(Request $request, Employee $employee): JsonResponse|RedirectResponse
    {
        $request->validate([
            'confirm' => ['accepted'],
        ], [
            'confirm.accepted' => 'Confirma la regeneración. El PIN anterior dejará de valer en todas las tiendas.',
        ]);

        $pin = $this->pins->regenerate($employee, Auth::id());
        $account = $employee->user;
        $canConsult = $account
            && $account->portalAccessIsActive()
            && is_string($account->email)
            && filter_var($account->email, FILTER_VALIDATE_EMAIL);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'ok' => true,
                'message' => 'PIN generado. El valor no se muestra por aquí.',
            ], 201);
        }

        $redirect = redirect()->back()->with('success', $canConsult
            ? 'PIN generado. El empleado puede consultarlo en Workforce Móvil y recibirá un aviso sin el número.'
            : 'PIN generado. Se muestra una sola vez porque esta ficha no tiene una cuenta de portal activa.');

        if (! $canConsult) {
            $redirect->with('pin_once', $pin);
        }

        return $redirect;
    }
}
