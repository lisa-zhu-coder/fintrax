<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePortalPasswordIsCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $route = $request->route()?->getName();
        $allowed = ['portal.password.edit', 'portal.password.update', 'portal.logout'];

        if ($user && $user->must_change_password && ! in_array($route, $allowed, true)) {
            return redirect()->route('portal.password.edit');
        }

        return $next($request);
    }
}
