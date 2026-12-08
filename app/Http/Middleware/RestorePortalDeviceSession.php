<?php

namespace App\Http\Middleware;

use App\Portal\PortalDeviceSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Si la sesión corta del portal ha caducado, recupera al empleado desde la cookie del dispositivo.
 * No actúa en el backoffice, en el terminal ni en los archivos estáticos de /mi.
 */
class RestorePortalDeviceSession
{
    public function __construct(private PortalDeviceSession $devices) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isPortalPage($request) && ! Auth::check()) {
            $user = $this->devices->restore($request);
            if ($user) {
                Auth::login($user, false);
                AuthenticatePasswordSession::storeCurrent($request);
                $employee = app(\App\Portal\PortalIdentity::class)->resolve($user);
                $request->session()->put('company_id', (int) $employee->company_id);
            }
        }

        $response = $next($request);

        if (! $this->isPortalPage($request)) {
            return $response;
        }

        $user = Auth::user();
        if ($user && $user->isPortalEmployee()) {
            $this->devices->queue($request, $user);
        }

        return $response;
    }

    private function isPortalPage(Request $request): bool
    {
        if (! $request->is('mi', 'mi/*')) {
            return false;
        }

        return ! $request->is(
            'mi/sw.js',
            'mi/manifest.webmanifest',
            'mi/offline.html',
            'mi/css/*',
            'mi/icons/*',
            'mi/apple-touch-icon.png',
        );
    }
}
