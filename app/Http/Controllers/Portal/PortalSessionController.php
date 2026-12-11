<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Portal\PortalCompanyChoiceRequired;
use App\Portal\PortalIdentity;
use App\Portal\PortalIdentityException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PortalSessionController extends Controller
{
    public function __construct(private PortalIdentity $identity) {}

    public function create()
    {
        if (Auth::check()) {
            return $this->redirectAuthenticated(Auth::user());
        }

        return view('portal.login');
    }

    public function store(Request $request)
    {
        $credentials = $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        $user = User::query()->where('username', $credentials['username'])->first();
        $hash = $user?->getOriginal('password') ?? $user?->password;

        if (! $user || ! is_string($hash) || ! Hash::check($credentials['password'], $hash)) {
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

        try {
            $employee = $this->identity->resolve($user);
        } catch (PortalCompanyChoiceRequired) {
            $employee = null;
        } catch (PortalIdentityException $e) {
            throw ValidationException::withMessages([
                'username' => [$e->getMessage()],
            ]);
        }

        Auth::login($user, false);
        $request->session()->regenerate();
        \App\Http\Middleware\AuthenticatePasswordSession::storeCurrent($request);
        if ($employee instanceof \App\Models\Employee) {
            $this->identity->remember($user, $employee);
        }

        if ($employee === null) {
            return redirect()->route('portal.company');
        }

        if ($user->must_change_password) {
            return redirect()->route('portal.password.edit');
        }

        return redirect()->intended(route('portal.home'));
    }

    public function destroy(Request $request)
    {
        $user = Auth::user();
        if ($user) {
            $user->setRememberToken(\Illuminate\Support\Str::random(60));
            $user->save();
        }
        app(\App\Portal\PortalDeviceSession::class)->forget();
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('portal.login');
    }

    private function redirectAuthenticated(User $user)
    {
        if ($user->must_change_password && $user->isPortalEmployee()) {
            return redirect()->route('portal.password.edit');
        }

        try {
            $this->identity->resolve($user);
        } catch (PortalCompanyChoiceRequired) {
            return redirect()->route('portal.company');
        } catch (PortalIdentityException) {
            if ($user->isPortalEmployee()) {
                Auth::logout();

                return redirect()->route('portal.login');
            }

            return redirect()->route('dashboard');
        }

        if ($user->must_change_password) {
            return redirect()->route('portal.password.edit');
        }

        return redirect()->route('portal.home');
    }
}
