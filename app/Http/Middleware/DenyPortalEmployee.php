<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * El rol portal_employee no entra al backoffice, aunque un company_user
 * intente elevar el rol efectivo.
 */
class DenyPortalEmployee
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->isPortalEmployee()) {
            abort(403, 'Tu cuenta solo puede usar el portal de empleadas.');
        }

        return $next($request);
    }
}
