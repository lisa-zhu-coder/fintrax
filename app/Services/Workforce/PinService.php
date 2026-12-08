<?php

namespace App\Services\Workforce;

use App\Mail\PinRegeneratedMail;
use App\Models\Employee;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceDevice;
use App\Models\WorkforceEmployeePin;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class PinService
{
    public function __construct(
        private readonly PinCrypto $crypto,
    ) {}

    public function normalize(string $pin): string
    {
        $pin = trim($pin);
        if (! preg_match('/^\d{4}$/', $pin)) {
            throw ValidationException::withMessages([
                'pin' => 'El PIN debe tener exactamente 4 dígitos numéricos (se admiten ceros a la izquierda).',
            ]);
        }

        return $pin;
    }

    public function recoveryReady(): bool
    {
        return Schema::hasTable('workforce_employee_pins')
            && Schema::hasColumn('workforce_employee_pins', 'pin_encrypted')
            && Schema::hasColumn('workforce_employee_pins', 'pin_lookup')
            && Schema::hasColumn('workforce_employee_pins', 'pin_key_version');
    }

    /**
     * @return 'none'|'consultable'|'legacy'|'divergent'|'unavailable'
     */
    public function status(Employee $employee): string
    {
        if (! $this->recoveryReady()) {
            return 'unavailable';
        }

        $rows = $this->activeRows($employee);
        if ($rows->isEmpty()) {
            return 'none';
        }

        $hashes = $rows->pluck('pin_hash')->unique();
        if ($hashes->count() !== 1) {
            return 'divergent';
        }

        if ($rows->contains(fn (WorkforceEmployeePin $row) => $row->pin_encrypted === null || $row->pin_key_version === null)) {
            return 'legacy';
        }

        try {
            $pin = $this->crypto->decrypt((string) $rows->first()->pin_encrypted, (int) $rows->first()->pin_key_version);
            if (! Hash::check($pin, (string) $rows->first()->pin_hash)) {
                return 'unavailable';
            }
        } catch (PinCryptoException) {
            return 'unavailable';
        }

        return 'consultable';
    }

    /**
     * @return array{title: string, text: string, state: string, can_reveal: bool, can_regenerate: bool}
     */
    public function portalCard(Employee $employee): array
    {
        $state = $this->status($employee);
        $text = match ($state) {
            'consultable' => 'Puedes mostrarlo durante unos segundos después de escribir tu contraseña.',
            'legacy' => 'Tu PIN actual no se puede consultar. Sigue valiendo en el terminal. Si lo regeneras, podrás ver el nuevo.',
            'divergent' => 'Tienes PIN distintos según el establecimiento y siguen valiendo en cada terminal. Para consultar uno solo hay que regenerarlo.',
            'unavailable' => 'Ahora mismo no se puede consultar ni generar un PIN. El fichaje con el PIN ya guardado sigue activo.',
            default => 'Todavía no tienes un PIN de fichaje.',
        };

        if ($state === 'unavailable' && ! $this->crypto->canIssue() && $this->recoveryReady() && $this->activeRows($employee)->isEmpty()) {
            $text = 'Todavía no tienes un PIN de fichaje. La generación está bloqueada hasta que se configuren las claves.';
        }

        return [
            'title' => 'Mi PIN de fichaje',
            'text' => $text,
            'state' => $state,
            'can_reveal' => $state === 'consultable',
            'can_regenerate' => $this->crypto->canIssue() && $this->recoveryReady() && $employee->stores()->exists(),
        ];
    }

    /**
     * @return array{state: string, label: string, can_regenerate: bool}
     */
    public function adminCard(Employee $employee): array
    {
        $state = $this->status($employee);
        $label = match ($state) {
            'consultable' => 'Hay un PIN único para todos los establecimientos. El empleado puede consultarlo en Workforce Móvil.',
            'legacy' => 'Hay un PIN anterior. Vale para fichar y no se puede consultar. Regenerarlo crea uno nuevo.',
            'divergent' => 'Hay PIN distintos según el establecimiento. Siguen valiendo hasta que se regenere uno solo.',
            'unavailable' => 'No se puede generar un PIN consultable mientras falten las claves o no se pueda leer el cifrado.',
            default => 'Este empleado todavía no tiene PIN de fichaje.',
        };

        return [
            'state' => $state,
            'label' => $label,
            'can_regenerate' => $this->crypto->canIssue() && $this->recoveryReady() && $employee->stores()->exists(),
        ];
    }

    public function assign(Employee $employee, int $storeId, string $pin, ?int $actorUserId = null): WorkforceEmployeePin
    {
        $pin = $this->normalize($pin);
        $this->assertCanIssue();
        $storeIds = $this->assignedStoreIds($employee);
        if (! in_array($storeId, $storeIds, true)) {
            throw ValidationException::withMessages([
                'store_id' => 'El empleado no está asignado a este establecimiento.',
            ]);
        }

        $this->withStores($storeIds, function () use ($employee, $storeIds, $pin, $actorUserId) {
            if ($this->takenInStores($storeIds, $pin, (int) $employee->id)) {
                throw ValidationException::withMessages([
                    'pin' => 'Ese PIN ya está en uso por otro empleado activo de este establecimiento.',
                ]);
            }
            $this->persist($employee, $storeIds, $pin, $actorUserId);
        });

        return $this->rowFor($employee, $storeId);
    }

    public function regenerate(Employee $employee, ?int $actorUserId = null): string
    {
        $this->assertCanIssue();
        $storeIds = $this->assignedStoreIds($employee);
        if ($storeIds === []) {
            throw ValidationException::withMessages([
                'pin' => 'El empleado no tiene establecimientos donde fichar.',
            ]);
        }

        return $this->withStores($storeIds, function () use ($employee, $storeIds, $actorUserId) {
            return $this->issue($employee, $storeIds, $actorUserId, 'pin_regenerated');
        });
    }

    public function reveal(Employee $employee): string
    {
        if ($this->status($employee) !== 'consultable') {
            throw ValidationException::withMessages([
                'pin' => 'Tu PIN actual no se puede consultar. Si lo necesitas, regenera uno nuevo.',
            ]);
        }

        $row = $this->activeRows($employee)->first();
        try {
            return $this->crypto->decrypt((string) $row->pin_encrypted, (int) $row->pin_key_version);
        } catch (PinCryptoException) {
            throw ValidationException::withMessages([
                'pin' => 'Tu PIN actual no se puede consultar. Si lo necesitas, regenera uno nuevo.',
            ]);
        }
    }

    /**
     * @param  array<int, int|string>  $storeIds
     */
    public function syncAssignments(Employee $employee, array $storeIds, bool $confirmRegeneration, ?int $actorUserId = null): void
    {
        $desired = $this->normalizeIds($storeIds);
        if (! $this->recoveryReady()) {
            $employee->stores()->sync($desired);

            return;
        }

        $involved = array_values(array_unique(array_merge($desired, $this->assignedStoreIds($employee))));
        $this->withStores($involved, function () use ($employee, $desired, $confirmRegeneration, $actorUserId) {
            $current = $this->assignedStoreIds($employee);
            $added = array_values(array_diff($desired, $current));
            $removed = array_values(array_diff($current, $desired));
            $rows = $this->activeRows($employee);

            try {
                if ($added !== [] && $rows->isNotEmpty()) {
                    $this->projectOntoStores($employee, $rows, $desired, $confirmRegeneration, $actorUserId);
                }

                $employee->stores()->sync($desired);
                $this->deactivate($employee, $removed);
            } catch (QueryException $e) {
                if (! $this->isUniqueConflict($e)) {
                    throw $e;
                }
                throw ValidationException::withMessages([
                    'pin_regeneration' => 'No se ha guardado el cambio de establecimientos. Hay un conflicto de PIN. Marca la confirmación para generar un PIN nuevo en todas las tiendas.',
                ]);
            }
        });
    }

    /**
     * @return array{ok: bool, employee_id: ?int, code: ?string, message: ?string, pin: ?WorkforceEmployeePin}
     */
    public function verifyForDevice(WorkforceDevice $device, string $pin): array
    {
        try {
            $pin = $this->normalize($pin);
        } catch (ValidationException) {
            return $this->fail($device, 'invalid_pin_format', 'PIN incorrecto.');
        }

        if ($device->isPinLocked()) {
            return [
                'ok' => false,
                'employee_id' => null,
                'code' => 'device_locked',
                'message' => 'Terminal bloqueado temporalmente por intentos fallidos.',
                'pin' => null,
            ];
        }

        $candidates = WorkforceEmployeePin::withoutGlobalScopes()
            ->where('company_id', $device->company_id)
            ->where('store_id', $device->store_id)
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->with(['employee' => fn ($q) => $q->withoutGlobalScopes()])
            ->get();

        $matched = null;
        foreach ($candidates as $candidate) {
            if ($candidate->isLocked()) {
                continue;
            }
            if (! Hash::check($pin, $candidate->pin_hash)) {
                continue;
            }
            $employee = $candidate->employee;
            if (! $employee || $employee->trashed()) {
                continue;
            }
            if (! $employee->stores()->where('stores.id', $device->store_id)->exists()) {
                continue;
            }
            $matched = $candidate;
            break;
        }

        if (! $matched) {
            return $this->fail($device, 'invalid_pin', 'PIN incorrecto.');
        }

        return [
            'ok' => true,
            'employee_id' => (int) $matched->employee_id,
            'code' => null,
            'message' => null,
            'pin' => $matched,
        ];
    }

    /**
     * @return array{seen: int, updated: int, unreadable: int}
     */
    public function rekeyStoredPins(): array
    {
        if (! $this->recoveryReady() || ! $this->crypto->canIssue()) {
            throw new PinCryptoException('Faltan las claves vigentes para volver a cifrar los PIN.');
        }

        $storeIds = WorkforceEmployeePin::withoutGlobalScopes()
            ->whereNotNull('pin_encrypted')
            ->orderBy('store_id')
            ->pluck('store_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $seen = 0;
        $updated = 0;
        $unreadable = 0;
        $this->withStores($storeIds, function () use (&$seen, &$updated, &$unreadable) {
            $rows = WorkforceEmployeePin::withoutGlobalScopes()
                ->whereNotNull('pin_encrypted')
                ->orderBy('store_id')
                ->orderBy('id')
                ->get();
            foreach ($rows as $row) {
                $seen++;
                try {
                    $plain = $this->crypto->decrypt((string) $row->pin_encrypted, (int) $row->pin_key_version);
                } catch (PinCryptoException) {
                    $unreadable++;

                    continue;
                }
                $lookup = $this->crypto->lookup($plain);
                $version = $this->crypto->currentVersion();
                if ((int) $row->pin_key_version === $version && is_string($row->pin_lookup) && hash_equals($row->pin_lookup, $lookup)) {
                    continue;
                }
                $encrypted = $this->crypto->encrypt($plain);
                $row->forceFill([
                    'pin_encrypted' => $encrypted['ciphertext'],
                    'pin_lookup' => $lookup,
                    'pin_key_version' => $encrypted['version'],
                ])->save();
                $updated++;
            }
        });

        return ['seen' => $seen, 'updated' => $updated, 'unreadable' => $unreadable];
    }

    public function revoke(WorkforceEmployeePin $pin): void
    {
        $this->withStores([(int) $pin->store_id], function () use ($pin) {
            $pin->update([
                'is_active' => false,
                'revoked_at' => now(),
                'pin_lookup' => null,
                'pin_encrypted' => null,
                'pin_hash' => Hash::make('revoked-'.bin2hex(random_bytes(8))),
            ]);
        });
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    private function projectOntoStores(Employee $employee, Collection $rows, array $storeIds, bool $confirmRegeneration, ?int $actorUserId): void
    {
        $state = $this->status($employee);
        if (in_array($state, ['legacy', 'divergent', 'unavailable'], true)) {
            if (! $confirmRegeneration) {
                throw ValidationException::withMessages([
                    'pin_regeneration' => $this->confirmationMessage($state),
                ]);
            }
            $this->issue($employee, $storeIds, $actorUserId, 'pin_regenerated');

            return;
        }

        if ($state !== 'consultable') {
            return;
        }

        $plain = $this->reveal($employee);
        $covered = $rows->pluck('store_id')->map(fn ($id) => (int) $id)->all();
        $missing = array_values(array_diff($storeIds, $covered));
        if ($missing !== [] && $this->takenInStores($missing, $plain, (int) $employee->id)) {
            if (! $confirmRegeneration) {
                throw ValidationException::withMessages([
                    'pin_regeneration' => 'No se ha guardado el cambio de establecimientos. El PIN actual ya está en uso en el establecimiento nuevo. Marca la confirmación para generar un PIN nuevo en todas las tiendas. No se indica qué persona lo usa.',
                ]);
            }
            $this->issue($employee, $storeIds, $actorUserId, 'pin_regenerated');

            return;
        }

        $this->copyCredential($employee, $rows->first(), $missing, $actorUserId);
    }

    private function confirmationMessage(string $state): string
    {
        return match ($state) {
            'divergent' => 'No se ha guardado el cambio de establecimientos. Este empleado tiene PIN distintos según la tienda. Marca la confirmación para sustituirlos por un único PIN en todas las tiendas.',
            'unavailable' => 'No se ha guardado el cambio de establecimientos. El PIN guardado no se puede leer. Marca la confirmación para generar un PIN nuevo en todas las tiendas.',
            default => 'No se ha guardado el cambio de establecimientos. El PIN actual es anterior y no se puede comprobar en la tienda nueva. Marca la confirmación para generar un PIN nuevo en todas las tiendas.',
        };
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    private function issue(Employee $employee, array $storeIds, ?int $actorUserId, string $action): string
    {
        $this->assertCanIssue();
        $pin = '';
        $attempts = 0;
        while ($attempts < 5) {
            $attempts++;
            try {
                $pin = $this->reserve($storeIds, (int) $employee->id);
                $this->persist($employee, $storeIds, $pin, $actorUserId);
                break;
            } catch (QueryException $e) {
                if (! $this->isUniqueConflict($e) || $attempts === 5) {
                    Log::warning('pin_reserve_failed', [
                        'employee_id' => $employee->id,
                        'store_ids' => $storeIds,
                    ]);
                    throw ValidationException::withMessages([
                        'pin' => 'No se ha podido reservar un PIN único. No se ha cambiado nada. Vuelve a intentarlo.',
                    ]);
                }
            }
        }

        $notified = false;
        DB::afterCommit(function () use ($employee, $actorUserId, $action, $storeIds, &$notified) {
            $notified = $this->notify($employee);
            $this->audit($employee, $actorUserId, $action, $storeIds, $notified);
        });

        return $pin;
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    private function reserve(array $storeIds, int $employeeId): string
    {
        for ($i = 0; $i < 30; $i++) {
            $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            if (! $this->takenInStores($storeIds, $pin, $employeeId)) {
                return $pin;
            }
        }

        throw ValidationException::withMessages([
            'pin' => 'No hay un PIN libre en estos establecimientos. Vuelve a intentarlo.',
        ]);
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    private function takenInStores(array $storeIds, string $pin, int $exceptEmployeeId): bool
    {
        $lookup = $this->crypto->canIssue() ? $this->crypto->lookup($pin) : null;
        $rows = WorkforceEmployeePin::withoutGlobalScopes()
            ->whereIn('store_id', $storeIds)
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->where('employee_id', '!=', $exceptEmployeeId)
            ->get(['pin_hash', 'pin_lookup']);

        foreach ($rows as $row) {
            if ($lookup !== null && is_string($row->pin_lookup) && $row->pin_lookup !== '' && hash_equals($row->pin_lookup, $lookup)) {
                return true;
            }
            if (Hash::check($pin, (string) $row->pin_hash)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    private function persist(Employee $employee, array $storeIds, string $pin, ?int $actorUserId): void
    {
        $encrypted = $this->crypto->encrypt($pin);
        $payload = [
            'company_id' => (int) $employee->company_id,
            'employee_id' => (int) $employee->id,
            'pin_hash' => Hash::make($pin),
            'pin_encrypted' => $encrypted['ciphertext'],
            'pin_lookup' => $this->crypto->lookup($pin),
            'pin_key_version' => $encrypted['version'],
            'is_active' => true,
            'failed_attempts' => 0,
            'locked_until' => null,
            'rotated_at' => now(),
            'revoked_at' => null,
            'created_by' => $actorUserId,
        ];

        foreach ($storeIds as $storeId) {
            $record = WorkforceEmployeePin::withoutGlobalScopes()
                ->where('employee_id', $employee->id)
                ->where('store_id', $storeId)
                ->first();
            $payload['store_id'] = $storeId;
            if ($record) {
                $record->fill($payload)->save();
            } else {
                WorkforceEmployeePin::withoutGlobalScopes()->create($payload);
            }
        }
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    private function copyCredential(Employee $employee, WorkforceEmployeePin $source, array $storeIds, ?int $actorUserId): void
    {
        foreach ($storeIds as $storeId) {
            $payload = [
                'company_id' => (int) $employee->company_id,
                'employee_id' => (int) $employee->id,
                'store_id' => $storeId,
                'pin_hash' => $source->pin_hash,
                'pin_encrypted' => $source->pin_encrypted,
                'pin_lookup' => $source->pin_lookup,
                'pin_key_version' => $source->pin_key_version,
                'is_active' => true,
                'failed_attempts' => 0,
                'locked_until' => null,
                'rotated_at' => $source->rotated_at ?? now(),
                'revoked_at' => null,
                'created_by' => $actorUserId ?? $source->created_by,
            ];
            $record = WorkforceEmployeePin::withoutGlobalScopes()
                ->where('employee_id', $employee->id)
                ->where('store_id', $storeId)
                ->first();
            if ($record) {
                $record->fill($payload)->save();
            } else {
                WorkforceEmployeePin::withoutGlobalScopes()->create($payload);
            }
        }
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    private function deactivate(Employee $employee, array $storeIds): void
    {
        if ($storeIds === [] || ! $this->recoveryReady()) {
            return;
        }

        WorkforceEmployeePin::withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->whereIn('store_id', $storeIds)
            ->update([
                'is_active' => false,
                'revoked_at' => now(),
                'pin_lookup' => null,
                'pin_encrypted' => null,
                'updated_at' => now(),
            ]);
    }

    /**
     * El orden ascendente de id es el mismo en todas las rutas de escritura.
     *
     * @param  array<int, int>  $storeIds
     */
    private function withStores(array $storeIds, callable $callback): mixed
    {
        $ids = $this->normalizeIds($storeIds);

        return DB::transaction(function () use ($ids, $callback) {
            if (DB::getDriverName() === 'sqlite') {
                DB::statement('PRAGMA busy_timeout = 5000');
            }
            foreach ($ids as $id) {
                DB::table('stores')->where('id', $id)->orderBy('id')->lockForUpdate()->first(['id']);
            }

            return $callback();
        });
    }

    /**
     * Un PIN incorrecto no identifica a nadie: solo cuenta para el terminal.
     *
     * @return array{ok: bool, employee_id: ?int, code: ?string, message: ?string, pin: ?WorkforceEmployeePin}
     */
    private function fail(WorkforceDevice $device, string $code, string $message): array
    {
        $deviceAttempts = (int) $device->failed_pin_attempts + 1;
        $deviceUpdates = ['failed_pin_attempts' => $deviceAttempts];
        if ($deviceAttempts >= (int) config('workforce.device_pin_max_attempts', 20)) {
            $deviceUpdates['pin_locked_until'] = now()->addMinutes((int) config('workforce.device_pin_lock_minutes', 30));
            $deviceUpdates['failed_pin_attempts'] = 0;
        }
        $device->update($deviceUpdates);

        return [
            'ok' => false,
            'employee_id' => null,
            'code' => $code,
            'message' => $message,
            'pin' => null,
        ];
    }

    private function assertCanIssue(): void
    {
        if (! $this->recoveryReady() || ! $this->crypto->canIssue()) {
            throw ValidationException::withMessages([
                'pin' => 'No se puede generar un PIN porque faltan las claves de cifrado o la estructura de almacenamiento.',
            ]);
        }
    }

    /**
     * @return Collection<int, WorkforceEmployeePin>
     */
    private function activeRows(Employee $employee): Collection
    {
        return WorkforceEmployeePin::withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->orderBy('store_id')
            ->get();
    }

    /**
     * @return array<int, int>
     */
    private function assignedStoreIds(Employee $employee): array
    {
        return $this->normalizeIds(
            $employee->stores()->pluck('stores.id')->all()
        );
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<int, int>
     */
    private function normalizeIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);

        return array_values(array_filter($ids, fn (int $id) => $id > 0));
    }

    private function rowFor(Employee $employee, int $storeId): WorkforceEmployeePin
    {
        return WorkforceEmployeePin::withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->where('store_id', $storeId)
            ->firstOrFail();
    }

    private function isUniqueConflict(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? '';

        return $sqlState === '23000' || str_contains(strtolower($e->getMessage()), 'unique');
    }

    private function notify(Employee $employee): bool
    {
        $employee->unsetRelation('user');
        $user = $employee->user;
        $email = $user?->email ?: ($employee->email ?? null);
        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        try {
            Mail::to($email)->send(new PinRegeneratedMail(
                accountName: $employee->full_name ?: ($user->name ?? $email),
                portalUrl: rtrim((string) config('app.url'), '/').'/mi/perfil/seguridad',
            ));

            return true;
        } catch (\Throwable) {
            Log::warning('pin_regeneration_notice_failed', [
                'employee_id' => $employee->id,
            ]);

            return false;
        }
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    private function audit(Employee $employee, ?int $actorUserId, string $action, array $storeIds, bool $notified): void
    {
        Log::info($action, [
            'employee_id' => $employee->id,
            'actor_user_id' => $actorUserId,
            'store_ids' => $storeIds,
            'notified' => $notified,
        ]);

        if (! Schema::hasTable('workforce_audit_logs')) {
            return;
        }

        WorkforceAuditLog::create([
            'company_id' => $employee->company_id,
            'actor_user_id' => $actorUserId,
            'action' => $action,
            'subject_type' => 'employee',
            'subject_id' => $employee->id,
            'after' => [
                'store_ids' => $storeIds,
                'notified' => $notified,
                'key_version' => $this->crypto->currentVersion(),
            ],
            'ip_address' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 500),
        ]);
    }
}
