<?php

namespace App\Http\Middleware;

use App\Portal\PortalCompanyChoiceRequired;
use App\Portal\PortalIdentity;
use App\Portal\PortalIdentityException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsurePortalEmployee
{
    public function __construct(private PortalIdentity $identity) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            abort(403);
        }

        try {
            $employee = $this->identity->resolve($user);
        } catch (PortalCompanyChoiceRequired) {
            if ($request->routeIs('portal.logout')) {
                return $next($request);
            }

            return redirect()->route('portal.company');
        } catch (PortalIdentityException $e) {
            if ($user->isPortalEmployee()) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()
                    ->route('portal.login')
                    ->withErrors(['username' => $e->getMessage()]);
            }

            abort(403, 'Esta cuenta no tiene una ficha vinculada en el portal.');
        }

        $this->identity->remember($user, $employee);
        $request->attributes->set('portal_employee', $employee);
        view()->share('portalEmployee', $employee);
        view()->share('portalCanSwitchCompany', $this->identity->accessible($user)->count() > 1);

        return $next($request);
    }
}
