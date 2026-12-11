<?php

namespace App\Portal;

use App\Mail\PasswordChangedMail;
use App\Mail\PortalAccessLinkMail;
use App\Models\Employee;
use App\Models\PortalAccessToken;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PortalAccessService
{
    public const PASSWORD_UPDATED = 'Tu contraseña ya está actualizada. Sirve para Fintrax Web y para Workforce Móvil.';

    public function activate(Employee $employee, User $actor): PortalActivationResult
    {
        $this->assertCanManage($actor);
        $this->assertEmployeeCanBeActivated($employee, $actor);

        if ($employee->user_id) {
            $linked = $this->existingAccount($employee);
            if (! $linked->isPortalEmployee()) {
                return new PortalActivationResult('existing', $linked->username);
            }
            if ($linked->portalAccessIsActive()) {
                return new PortalActivationResult('active', $linked->username);
            }
        }

        $email = $this->normalizedEmail($employee->email);
        if ($email === null) {
            throw ValidationException::withMessages([
                'portal' => 'La ficha necesita un correo válido en Información personal antes de crear la cuenta.',
            ]);
        }
        if ($this->proposedUsername($employee) === null) {
            throw ValidationException::withMessages([
                'portal' => 'Indica el nombre y los apellidos en la ficha antes de crear la cuenta.',
            ]);
        }

        $limitKey = 'portal-invite:'.$employee->id;
        if (RateLimiter::tooManyAttempts($limitKey, 3)) {
            throw ValidationException::withMessages([
                'portal' => 'Ya se han enviado varias invitaciones. Espera un poco antes de reenviar.',
            ]);
        }

        $result = DB::transaction(function () use ($employee, $actor, $email) {
            $user = $this->portalUserFor($employee, $email);
            $employee->user_id = $user->id;
            $employee->save();
            $link = $this->issueLink($user, $employee, $actor, PortalAccessToken::PURPOSE_INVITE);

            return [
                'username' => $user->username,
                'email' => $email,
                'url' => $link['url'],
                'expires' => $link['expires'],
            ];
        });

        RateLimiter::hit($limitKey, 3600);

        try {
            Mail::to($result['email'])->send(new PortalAccessLinkMail(
                employeeName: $employee->full_name,
                username: $result['username'],
                url: $result['url'],
                expiresAtLabel: $result['expires']->locale('es')->isoFormat('D MMM YYYY HH:mm'),
                purpose: PortalAccessToken::PURPOSE_INVITE,
            ));
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'portal' => 'No se pudo enviar el correo. La cuenta queda pendiente de activación y puedes reenviar la invitación.',
            ]);
        }

        return new PortalActivationResult('email', $result['username'], null, $this->maskEmail($result['email']));
    }

    public function proposedUsername(Employee $employee): ?string
    {
        $first = $this->usernameToken($employee->getAttribute('first_name'));
        $last = $this->usernameToken($this->firstSurname($employee->getAttribute('last_name')));
        if ($first === null || $last === null) {
            return null;
        }

        return Str::limit($first.'.'.$last, 40, '');
    }

    public function sendRecovery(string $email): void
    {
        $normalized = $this->normalizedEmail($email);
        if ($normalized === null) {
            return;
        }

        $users = User::query()
            ->whereRaw('LOWER(email) = ?', [$normalized])
            ->get()
            ->filter(fn (User $user) => $user->isActiveAccount())
            ->values();

        if ($users->count() !== 1) {
            return;
        }

        /** @var User $user */
        $user = $users->first();

        $employee = app(PortalIdentity::class)->accessible($user)->first();
        if ($employee === null) {
            return;
        }

        if (! $user->portalAccessIsActive()) {
            return;
        }

        $link = $this->issueLink($user, $employee, null, PortalAccessToken::PURPOSE_RECOVERY);

        Mail::to($normalized)->send(new PortalAccessLinkMail(
            employeeName: $employee->full_name,
            username: $user->username,
            url: $link['url'],
            expiresAtLabel: $link['expires']->locale('es')->isoFormat('D MMM YYYY HH:mm'),
            purpose: PortalAccessToken::PURPOSE_RECOVERY,
        ));
    }

    public function acceptLink(string $plainToken, string $purpose, string $password): User
    {
        $this->assertPasswordIsNotPin($password);
        $token = $this->findUsableToken($plainToken, $purpose);
        $user = $token->user;
        $employee = $token->employee;

        if (! $user || ! $employee) {
            throw ValidationException::withMessages([
                'token' => 'Este enlace ya no es válido.',
            ]);
        }

        if ((int) $token->employee_id !== (int) $employee->id || (int) $employee->user_id !== (int) $user->id) {
            throw ValidationException::withMessages([
                'token' => 'Este enlace ya no es válido.',
            ]);
        }

        if ((int) $token->company_id !== (int) $employee->company_id) {
            throw ValidationException::withMessages([
                'token' => 'Este enlace ya no es válido.',
            ]);
        }

        $identity = app(PortalIdentity::class);
        $accessible = $identity->accessible($user);
        if ($accessible->isEmpty()) {
            throw ValidationException::withMessages([
                'token' => $identity->unavailableMessage($user),
            ]);
        }
        if ($accessible->first(fn ($item) => (int) $item->id === (int) $employee->id) === null) {
            throw ValidationException::withMessages([
                'token' => 'Este enlace ya no es válido.',
            ]);
        }

        if ($purpose === PortalAccessToken::PURPOSE_RECOVERY && ! $user->portalAccessIsActive()) {
            $token->consumed_at = now();
            $token->save();

            throw ValidationException::withMessages([
                'token' => 'Esta cuenta todavía no está activada. Abre el enlace del correo de invitación.',
            ]);
        }

        DB::transaction(function () use ($token, $user, $password, $purpose) {
            $locked = PortalAccessToken::query()->whereKey($token->id)->lockForUpdate()->first();
            if (! $locked || $locked->consumed_at !== null || $locked->expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'token' => 'Este enlace ya no es válido.',
                ]);
            }

            $user->password = $password;
            $user->must_change_password = false;
            if ($purpose === PortalAccessToken::PURPOSE_INVITE && Schema::hasColumn('users', 'activated_at')) {
                $user->activated_at = now();
            }
            $user->setRememberToken(Str::random(60));
            $user->save();
            $locked->consumed_at = now();
            $locked->save();
        });

        return $user->fresh();
    }

    public function changePassword(User $user, string $current, string $password): void
    {
        $this->assertPasswordIsNotPin($password);
        $limitKey = 'account-password:'.$user->id;
        $maxAttempts = max(1, (int) config('portal.password_attempt_limit', 5));
        if (RateLimiter::tooManyAttempts($limitKey, $maxAttempts)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($limitKey) / 60));

            throw ValidationException::withMessages([
                'current_password' => 'Demasiados intentos. Espera '.$minutes.' min y vuelve a probar.',
            ]);
        }

        $hash = $user->getOriginal('password') ?? $user->password;
        if (! Hash::check($current, $hash)) {
            RateLimiter::hit($limitKey, (int) config('portal.password_attempt_decay_seconds', 900));

            throw ValidationException::withMessages([
                'current_password' => 'La contraseña actual no es correcta.',
            ]);
        }

        if (Hash::check($password, $hash)) {
            throw ValidationException::withMessages([
                'password' => 'La contraseña nueva tiene que ser distinta de la actual.',
            ]);
        }

        $user->password = $password;
        $user->must_change_password = false;
        $user->setRememberToken(Str::random(60));
        $user->save();
        RateLimiter::clear($limitKey);
        $this->recordPasswordChange($user);
    }

    public function confirmCurrentPassword(User $user, string $current): void
    {
        $limitKey = 'account-reauth:'.$user->id;
        $maxAttempts = max(1, (int) config('workforce.pin_reveal_attempt_limit', 5));
        if (RateLimiter::tooManyAttempts($limitKey, $maxAttempts)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($limitKey) / 60));

            throw ValidationException::withMessages([
                'current_password' => 'Demasiados intentos. Espera '.$minutes.' min y vuelve a probar.',
            ]);
        }

        $hash = $user->getOriginal('password') ?? $user->password;
        if (! Hash::check($current, $hash)) {
            RateLimiter::hit($limitKey, (int) config('workforce.pin_reveal_attempt_decay_seconds', 900));

            throw ValidationException::withMessages([
                'current_password' => 'La contraseña actual no es correcta.',
            ]);
        }

        RateLimiter::clear($limitKey);
    }

    /**
     * @return array<string, mixed>
     */
    public static function passwordChangeRules(): array
    {
        return [
            'current_password' => ['required', 'string'],
            'password' => self::passwordRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function passwordChangeMessages(): array
    {
        return [
            'current_password.required' => 'Escribe tu contraseña actual.',
            'password.required' => 'Escribe la contraseña nueva.',
            'password.min' => 'La contraseña nueva debe tener al menos 8 caracteres.',
            'password.confirmed' => 'La confirmación no coincide con la contraseña nueva.',
        ];
    }

    /**
     * La sesión actual conserva el acceso: el middleware de sesión guarda el hash nuevo.
     * El token de recuerdo cambia, así que el resto de dispositivos tiene que entrar de nuevo.
     */
    private function recordPasswordChange(User $user): void
    {
        $email = is_string($user->email) ? trim($user->email) : '';
        $notified = false;

        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            try {
                Mail::to($email)->send(new PasswordChangedMail(
                    accountName: $user->name,
                    username: $user->username,
                    recoveryUrl: rtrim((string) config('app.url'), '/').'/mi/recuperar',
                ));
                $notified = true;
            } catch (\Throwable $e) {
                Log::warning('password_change_notice_failed', [
                    'user_id' => $user->id,
                ]);
            }
        }

        Log::info('password_changed', [
            'user_id' => $user->id,
            'notified' => $notified,
        ]);

        if (! Schema::hasTable('workforce_audit_logs')) {
            return;
        }

        WorkforceAuditLog::create([
            'company_id' => $user->company_id,
            'actor_user_id' => $user->id,
            'action' => 'password_changed',
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'after' => ['notified' => $notified],
            'ip_address' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 500),
        ]);
    }

    /**
     * @return array<int, string|\Closure>
     */
    public static function passwordRules(bool $confirmed = true): array
    {
        $rules = ['required', 'string', 'min:8'];
        if ($confirmed) {
            $rules[] = 'confirmed';
        }
        $rules[] = function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && preg_match('/^\d{4}$/', $value)) {
                $fail('La contraseña no puede ser un PIN de cuatro dígitos.');
            }
        };

        return $rules;
    }

    private function portalUserFor(Employee $employee, string $email): User
    {
        $role = Role::where('key', 'portal_employee')->first();
        if (! $role) {
            throw ValidationException::withMessages([
                'portal' => 'Falta el rol de portal. Ejecuta las migraciones antes de activar cuentas.',
            ]);
        }

        if ($employee->user_id) {
            $linked = $this->existingAccount($employee);

            if ($this->userIsTakenByAnotherEmployee($linked->id, $employee)) {
                throw ValidationException::withMessages([
                    'portal' => 'Ese usuario ya está vinculado a otra ficha de esta empresa. No se ha modificado el vínculo.',
                ]);
            }

            if (! $linked->isPortalEmployee() || $linked->portalAccessIsActive()) {
                return $linked;
            }

            if ($this->userHasEmployeeInAnotherCompany($linked->id, $employee)) {
                throw ValidationException::withMessages([
                    'portal' => 'Esta cuenta tiene fichas en varias empresas y todavía no está activada. No se ha enviado la invitación ni se ha modificado la cuenta.',
                ]);
            }

            $linked->email = $email;
            $linked->company_id = $employee->company_id;
            $linked->is_active = true;
            $linked->role_id = $role->id;
            $linked->password = Str::random(40);
            $linked->must_change_password = true;
            if (Schema::hasColumn('users', 'activated_at')) {
                $linked->activated_at = null;
            }
            $linked->save();

            return $linked;
        }

        $username = $this->uniqueUsername($employee);
        try {
            $user = User::create($this->pendingAccountAttributes($employee, $email, $role->id, $username));
        } catch (UniqueConstraintViolationException) {
            $user = User::create($this->pendingAccountAttributes(
                $employee,
                $email,
                $role->id,
                $this->uniqueUsername($employee)
            ));
        }

        if ($this->userIsTakenByAnotherEmployee($user->id, $employee)) {
            throw ValidationException::withMessages([
                'portal' => 'Ese usuario ya está vinculado a otra ficha de esta empresa. No se ha modificado el vínculo.',
            ]);
        }

        return $user;
    }

    /**
     * @return array{url: string, expires: CarbonImmutable}
     */
    private function issueLink(User $user, Employee $employee, ?User $actor, string $purpose): array
    {
        $minutes = $purpose === PortalAccessToken::PURPOSE_RECOVERY
            ? (int) config('portal.recovery_expire_minutes')
            : (int) config('portal.invitation_expire_minutes');
        $expires = CarbonImmutable::now()->addMinutes($minutes);
        $plain = hash_hmac('sha256', Str::random(40), (string) config('app.key'));

        $this->consumeOpenTokens($user, $purpose);

        PortalAccessToken::create([
            'user_id' => $user->id,
            'employee_id' => $employee->id,
            'company_id' => $employee->company_id,
            'purpose' => $purpose,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => $expires,
            'created_by' => $actor?->id,
        ]);

        $route = $purpose === PortalAccessToken::PURPOSE_RECOVERY
            ? 'portal.recovery.show'
            : 'portal.invitation.show';

        return [
            'url' => $this->signedPortalUrl($route, $expires, ['token' => $plain]),
            'expires' => $expires,
        ];
    }

    /**
     * El enlace sale con la URL pública configurada en el entorno.
     * Si APP_URL es https, el correo también lo es.
     */
    private function signedPortalUrl(string $route, CarbonImmutable $expires, array $parameters): string
    {
        $root = rtrim((string) config('app.url'), '/');
        $scheme = parse_url($root, PHP_URL_SCHEME);
        URL::forceRootUrl($root);
        if (is_string($scheme) && $scheme !== '') {
            URL::forceScheme($scheme);
        }

        try {
            return URL::temporarySignedRoute($route, $expires, $parameters);
        } finally {
            URL::forceRootUrl(null);
            URL::forceScheme(null);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function pendingAccountAttributes(Employee $employee, string $email, int $roleId, string $username): array
    {
        $attributes = [
            'company_id' => $employee->company_id,
            'username' => $username,
            'name' => $employee->full_name,
            'email' => $email,
            'password' => Str::random(40),
            'role_id' => $roleId,
            'store_id' => null,
            'is_active' => true,
            'must_change_password' => true,
        ];
        if (Schema::hasColumn('users', 'activated_at')) {
            $attributes['activated_at'] = null;
        }

        return $attributes;
    }

    private function findUsableToken(string $plainToken, string $purpose): PortalAccessToken
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $plainToken)) {
            throw ValidationException::withMessages([
                'token' => 'Este enlace ya no es válido.',
            ]);
        }

        $token = PortalAccessToken::query()
            ->where('token_hash', hash('sha256', $plainToken))
            ->where('purpose', $purpose)
            ->first();

        if (! $token || $token->consumed_at !== null || $token->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'token' => 'Este enlace ya no es válido.',
            ]);
        }

        if (! hash_equals($token->token_hash, hash('sha256', $plainToken))) {
            throw ValidationException::withMessages([
                'token' => 'Este enlace ya no es válido.',
            ]);
        }

        return $token;
    }

    private function consumeOpenTokens(User $user, ?string $purpose = null): void
    {
        $query = PortalAccessToken::query()
            ->where('user_id', $user->id)
            ->whereNull('consumed_at');

        if ($purpose !== null) {
            $query->where('purpose', $purpose);
        }

        $query->update(['consumed_at' => now()]);
    }

    private function assertCanManage(User $actor): void
    {
        if (! $actor->hasAnyPermission(['hr.employees.edit', 'hr.employees.configure', 'hr.employees.create'])) {
            throw ValidationException::withMessages([
                'portal' => 'No tienes permiso para activar el portal.',
            ]);
        }
    }

    private function assertEmployeeCanBeActivated(Employee $employee, User $actor): void
    {
        if ($employee->trashed()) {
            throw ValidationException::withMessages([
                'portal' => 'No se puede activar el portal de una ficha archivada.',
            ]);
        }

        $sessionCompany = (int) session('company_id');
        if (! $actor->isSuperAdmin() && $sessionCompany !== (int) $employee->company_id) {
            throw ValidationException::withMessages([
                'portal' => 'Esta ficha no pertenece a la empresa seleccionada.',
            ]);
        }

        if ($employee->end_date !== null) {
            $today = CarbonImmutable::now('Europe/Madrid')->startOfDay();
            $end = CarbonImmutable::parse($employee->end_date->toDateString(), 'Europe/Madrid');
            if ($end->lt($today)) {
                throw ValidationException::withMessages([
                    'portal' => 'La ficha ya tiene fecha de baja. No se activa el portal.',
                ]);
            }
        }
    }

    private function existingAccount(Employee $employee): User
    {
        $linked = User::query()->find($employee->user_id);
        if (! $linked) {
            throw ValidationException::withMessages([
                'portal' => 'El vínculo no corresponde a una cuenta existente. No se ha creado otra cuenta ni se ha modificado el vínculo.',
            ]);
        }

        return $linked;
    }

    /**
     * Otra ficha de la misma empresa con esta cuenta, también archivada.
     * Una ficha de otra empresa no ocupa la cuenta.
     */
    private function userIsTakenByAnotherEmployee(int $userId, Employee $employee): bool
    {
        return DB::table('employees')
            ->where('user_id', $userId)
            ->where('id', '!=', $employee->id)
            ->where('company_id', $employee->company_id)
            ->exists();
    }

    private function userHasEmployeeInAnotherCompany(int $userId, Employee $employee): bool
    {
        return DB::table('employees')
            ->where('user_id', $userId)
            ->where('id', '!=', $employee->id)
            ->where('company_id', '!=', $employee->company_id)
            ->exists();
    }

    private function uniqueUsername(Employee $employee): string
    {
        $base = $this->proposedUsername($employee);
        if ($base === null) {
            throw ValidationException::withMessages([
                'portal' => 'Indica el nombre y los apellidos en la ficha antes de crear la cuenta.',
            ]);
        }

        $username = $base;
        $suffix = 2;
        while (User::query()->where('username', $username)->exists()) {
            $username = $base.$suffix;
            $suffix++;
        }

        return $username;
    }

    private function firstSurname(mixed $lastName): ?string
    {
        if (! is_string($lastName)) {
            return null;
        }
        $parts = preg_split('/\s+/u', trim($lastName)) ?: [];
        $first = $parts[0] ?? '';

        return $first === '' ? null : $first;
    }

    private function usernameToken(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        $token = Str::lower(Str::ascii(trim($value)));
        $token = preg_replace('/[^a-z0-9]+/', '', $token) ?? '';

        return $token === '' ? null : $token;
    }

    private function normalizedEmail(mixed $email): ?string
    {
        if (! is_string($email)) {
            return null;
        }
        $email = Str::lower(trim($email));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $email;
    }

    private function maskEmail(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2);

        return substr($local, 0, 1).'***@'.$domain;
    }

    private function assertPasswordIsNotPin(string $password): void
    {
        if (preg_match('/^\d{4}$/', $password)) {
            throw ValidationException::withMessages([
                'password' => 'La contraseña no puede ser un PIN de cuatro dígitos.',
            ]);
        }
    }
}
