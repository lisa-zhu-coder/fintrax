<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthenticatePasswordSession;
use App\Models\User;
use App\Portal\PortalCompanyChoiceRequired;
use App\Portal\PortalIdentity;
use App\Portal\PortalIdentityException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function showLoginForm()
    {
        if (Auth::check()) {
            $user = Auth::user();

            // Si es super_admin sin empresa seleccionada, ir a selección
            if ($user->isPortalEmployee()) {
                return redirect()->route($user->must_change_password ? 'portal.password.edit' : 'portal.home');
            }

            if ($user->isSuperAdmin() && ! session()->has('company_id')) {
                return redirect()->route('company.select');
            }

            return redirect()->route('dashboard');
        }

        return view('auth.login');
    }

    public function login(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        $user = User::where('username', $request->username)->first();

        if (! $user) {
            throw ValidationException::withMessages([
                'username' => ['Las credenciales proporcionadas son incorrectas.'],
            ]);
        }

        // Obtener el password hash directamente de la base de datos
        $passwordHash = $user->getOriginal('password') ?? $user->password;

        if (! Hash::check($request->password, $passwordHash)) {
            throw ValidationException::withMessages([
                'username' => ['Las credenciales proporcionadas son incorrectas.'],
            ]);
        }

        if (! $user->isActiveAccount()) {
            throw ValidationException::withMessages([
                'username' => ['Esta cuenta está desactivada. Contacta con un administrador.'],
            ]);
        }

        if (! $user->portalAccessIsActive()) {
            throw ValidationException::withMessages([
                'username' => ['Tu cuenta todavía no está activada. Abre el enlace del correo de invitación.'],
            ]);
        }

        Auth::login($user, $request->boolean('remember'));
        AuthenticatePasswordSession::storeCurrent($request);

        if ($user->isPortalEmployee()) {
            $identity = app(PortalIdentity::class);
            try {
                $employee = $identity->resolve($user);
            } catch (PortalCompanyChoiceRequired) {
                return redirect()->route('portal.company');
            } catch (PortalIdentityException $e) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                throw ValidationException::withMessages([
                    'username' => [$e->getMessage()],
                ]);
            }

            $identity->remember($user, $employee);

            return redirect()->to($user->must_change_password
                ? route('portal.password.edit')
                : route('portal.home'));
        }

        // Si es super_admin, redirigir a selección de empresa
        if ($user->isSuperAdmin()) {
            return redirect()->route('company.select');
        }

        // Para usuarios normales, establecer company_id en sesión
        if ($user->company_id) {
            session(['company_id' => $user->company_id]);
        }

        // Redirigir según permisos: si no tiene acceso al dashboard, ir a cierres de caja
        if ($user->hasPermission('dashboard.main.view')) {
            return redirect()->intended(route('dashboard'));
        } else {
            return redirect()->intended(route('financial.daily-closes'));
        }
    }

    public function logout(Request $request)
    {
        $toPortal = $request->user()?->isPortalEmployee() === true;
        if ($toPortal) {
            $request->user()->setRememberToken(\Illuminate\Support\Str::random(60));
            $request->user()->save();
            app(\App\Portal\PortalDeviceSession::class)->forget();
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route($toPortal ? 'portal.login' : 'login');
    }
}
