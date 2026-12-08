<?php

namespace App\Portal;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Recuerdo del dispositivo del portal. No usa remember_token ni la sesión del backoffice.
 * La cookie solo lleva el id, la caducidad y una firma de la contraseña actual.
 */
class PortalDeviceSession
{
    public const COOKIE = 'fintrax_portal_keep';

    public function minutes(): int
    {
        return max(1, (int) config('portal.device_session_minutes', 30 * 24 * 60));
    }

    public function queue(Request $request, User $user): void
    {
        Cookie::queue(cookie(
            self::COOKIE,
            $this->pack($user),
            $this->minutes(),
            '/mi',
            null,
            $request->isSecure(),
            true,
            false,
            'lax'
        ));
    }

    public function forget(): void
    {
        Cookie::queue(Cookie::forget(self::COOKIE, '/mi'));
    }

    public function restore(Request $request): ?User
    {
        $raw = $request->cookie(self::COOKIE);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $user = $this->userFrom($raw);
        if (! $user) {
            $this->forget();

            return null;
        }

        return $user;
    }

    private function userFrom(string $raw): ?User
    {
        $parts = explode('|', $raw, 3);
        if (count($parts) !== 3 || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1])) {
            return null;
        }

        if ((int) $parts[1] < now()->getTimestamp()) {
            return null;
        }

        $user = User::query()->find((int) $parts[0]);
        if (! $user || ! $user->isPortalEmployee() || ! $user->isActiveAccount() || ! $user->portalAccessIsActive()) {
            return null;
        }

        $password = $user->getAuthPassword();
        if (! is_string($password) || $password === '' || ! hash_equals($this->signature($user, $parts[1]), $parts[2])) {
            return null;
        }

        try {
            app(PortalIdentity::class)->resolve($user);
        } catch (PortalIdentityException) {
            return null;
        }

        return $user;
    }

    private function pack(User $user): string
    {
        $expiry = (string) now()->addMinutes($this->minutes())->getTimestamp();

        return $user->getKey().'|'.$expiry.'|'.$this->signature($user, $expiry);
    }

    private function signature(User $user, string $expiry): string
    {
        return hash_hmac(
            'sha256',
            $user->getKey().'|'.$expiry.'|'.$user->getAuthPassword().'|'.(string) $user->getRememberToken(),
            (string) config('app.key')
        );
    }
}
