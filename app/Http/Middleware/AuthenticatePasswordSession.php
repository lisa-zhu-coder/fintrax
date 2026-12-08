<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Compara la contraseña guardada en la sesión web.
 * Si cambia en otro dispositivo, esa sesión se cierra.
 * La petición que acaba de cambiarla vuelve a guardar el hash nuevo.
 */
class AuthenticatePasswordSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $this->check($request);

        $response = $next($request);

        $this->store($request);

        return $response;
    }

    public static function storeCurrent(Request $request): void
    {
        $user = Auth::guard('web')->user();
        if (! $request->hasSession() || ! $user) {
            return;
        }

        $request->session()->put('password_hash_web', $user->getAuthPassword());
    }

    private function check(Request $request): void
    {
        $user = Auth::guard('web')->user();
        if (! $request->hasSession() || ! $user || ! $user->getAuthPassword()) {
            return;
        }

        $stored = $request->session()->get('password_hash_web');
        if (! is_string($stored) || $stored === '') {
            $request->session()->put('password_hash_web', $user->getAuthPassword());

            return;
        }

        if (hash_equals($stored, $user->getAuthPassword())) {
            return;
        }

        Auth::guard('web')->logout();
        $request->session()->flush();

        $login = $request->is('mi') || $request->is('mi/*')
            ? route('portal.login')
            : route('login');

        throw new AuthenticationException('Unauthenticated.', ['web'], $login);
    }

    private function store(Request $request): void
    {
        self::storeCurrent($request);
    }
}
