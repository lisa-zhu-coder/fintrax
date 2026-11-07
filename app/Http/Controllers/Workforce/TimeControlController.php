<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Controller;
use App\Support\Workforce\TimeControlNav;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Entrada unificada a Control horario. Delega en controladores existentes.
 */
class TimeControlController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless(TimeControlNav::canAccessModule($request->user()), 403);

            return $next($request);
        });
    }

    public function index(Request $request): RedirectResponse
    {
        $tab = $request->input('tab') ?: TimeControlNav::defaultTabKey($request->user());
        abort_unless($tab, 403);

        $context = TimeControlNav::sharedContext($request);

        return redirect()->to(TimeControlNav::urlForTab($tab, $context));
    }
}
