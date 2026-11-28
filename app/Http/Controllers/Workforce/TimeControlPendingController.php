<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Controller;
use App\Support\Workforce\TimeControlNav;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Compatibilidad legacy: /pendientes redirige a Historial.
 * Las incidencias se resuelven desde Jornada / Empleados.
 */
class TimeControlPendingController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $user = $request->user();
            abort_unless(
                $user && $user->hasAnyPermission([
                    'hr.workforce_punches.view',
                    'hr.workforce_validations.view',
                ]),
                403
            );

            return $next($request);
        });
    }

    public function index(Request $request): RedirectResponse
    {
        $context = TimeControlNav::sharedContext($request);

        return redirect()->to(TimeControlNav::urlForTab(TimeControlNav::TAB_HISTORIAL, $context));
    }
}
