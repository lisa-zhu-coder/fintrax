<?php

namespace App\Services\Workforce;

use App\Models\Store;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceDevice;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DeviceAuthService
{
    /**
     * @return array{device: WorkforceDevice, activation_code: string}
     */
    public function createPendingDevice(
        Store $store,
        string $name,
        string $theme = 'system',
        ?int $actorUserId = null,
    ): array {
        if (! in_array($theme, ['light', 'dark', 'system'], true)) {
            throw ValidationException::withMessages(['theme' => 'Tema no válido.']);
        }

        $plainCode = $this->generateActivationCode();

        $device = WorkforceDevice::withoutGlobalScopes()->create([
            'company_id' => $store->company_id,
            'store_id' => $store->id,
            'name' => $name,
            'theme' => $theme,
            'status' => 'pending',
            'activation_code_hash' => Hash::make($plainCode),
            'activation_code_encrypted' => Crypt::encryptString($plainCode),
            'activation_expires_at' => now()->addMinutes((int) config('workforce.activation_code_ttl_minutes', 60)),
            'created_by' => $actorUserId,
        ]);

        WorkforceAuditLog::create([
            'company_id' => $store->company_id,
            'store_id' => $store->id,
            'actor_user_id' => $actorUserId,
            'action' => 'device.created',
            'subject_type' => WorkforceDevice::class,
            'subject_id' => $device->id,
            'after' => ['name' => $name, 'theme' => $theme, 'status' => 'pending'],
        ]);

        return ['device' => $device, 'activation_code' => $plainCode];
    }

    /**
     * Muestra de nuevo el código de un terminal pendiente.
     * Si caducó o no hay copia cifrada (terminal antiguo), regenera uno nuevo y amplía la caducidad.
     *
     * @return array{device: WorkforceDevice, activation_code: string, regenerated: bool}
     */
    public function revealActivationCode(WorkforceDevice $device, ?int $actorUserId = null): array
    {
        if ($device->status !== 'pending' || $device->revoked_at !== null) {
            throw ValidationException::withMessages([
                'device' => 'Solo se puede ver el código de terminales pendientes de activar.',
            ]);
        }

        $expired = $device->activation_expires_at !== null && $device->activation_expires_at->isPast();
        $plain = null;
        $regenerated = false;

        if (! $expired && filled($device->activation_code_encrypted)) {
            try {
                $plain = Crypt::decryptString($device->activation_code_encrypted);
            } catch (\Throwable) {
                $plain = null;
            }
        }

        if ($plain === null || $plain === '' || $expired) {
            $plain = $this->generateActivationCode();
            $regenerated = true;
            $device->activation_code_hash = Hash::make($plain);
            $device->activation_code_encrypted = Crypt::encryptString($plain);
            $device->activation_expires_at = now()->addMinutes((int) config('workforce.activation_code_ttl_minutes', 60));
            $device->save();
        }

        WorkforceAuditLog::create([
            'company_id' => $device->company_id,
            'store_id' => $device->store_id,
            'actor_user_id' => $actorUserId,
            'action' => $regenerated ? 'device.activation_code_regenerated' : 'device.activation_code_revealed',
            'subject_type' => WorkforceDevice::class,
            'subject_id' => $device->id,
            'after' => [
                'regenerated' => $regenerated,
                'expires_at' => optional($device->activation_expires_at)?->toIso8601String(),
            ],
        ]);

        return [
            'device' => $device->fresh(),
            'activation_code' => strtoupper($plain),
            'regenerated' => $regenerated,
        ];
    }

    /**
     * @return array{device: WorkforceDevice, token: string}
     */
    public function activate(string $activationCode, ?string $deviceUid = null): array
    {
        $activationCode = strtoupper(trim($activationCode));
        $candidates = WorkforceDevice::withoutGlobalScopes()
            ->where('status', 'pending')
            ->whereNull('revoked_at')
            ->where(function ($q) {
                $q->whereNull('activation_expires_at')
                    ->orWhere('activation_expires_at', '>', now());
            })
            ->get();

        $device = null;
        foreach ($candidates as $candidate) {
            if ($candidate->activation_code_hash && Hash::check($activationCode, $candidate->activation_code_hash)) {
                $device = $candidate;
                break;
            }
        }

        if (! $device) {
            throw ValidationException::withMessages([
                'activation_code' => 'Código de activación inválido o caducado.',
            ]);
        }

        $plainToken = bin2hex(random_bytes((int) config('workforce.device_token_bytes', 32)));

        $device->update([
            'status' => 'active',
            'device_uid' => $deviceUid,
            'token_hash' => hash('sha256', $plainToken),
            'token_hint' => substr($plainToken, -4),
            'activated_at' => now(),
            'activation_used_at' => now(),
            'activation_code_hash' => null,
            'activation_code_encrypted' => null,
            'last_seen_at' => now(),
        ]);

        WorkforceAuditLog::create([
            'company_id' => $device->company_id,
            'store_id' => $device->store_id,
            'actor_device_id' => $device->id,
            'action' => 'device.activated',
            'subject_type' => WorkforceDevice::class,
            'subject_id' => $device->id,
            'after' => ['status' => 'active', 'device_uid' => $deviceUid],
        ]);

        return ['device' => $device->fresh(), 'token' => $plainToken];
    }

    public function findActiveByToken(?string $plainToken): ?WorkforceDevice
    {
        if ($plainToken === null || $plainToken === '') {
            return null;
        }

        $hash = hash('sha256', $plainToken);

        $device = WorkforceDevice::withoutGlobalScopes()
            ->where('token_hash', $hash)
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->first();

        if ($device) {
            $device->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $device;
    }

    public function revoke(WorkforceDevice $device, ?int $actorUserId = null): void
    {
        $device->update([
            'status' => 'revoked',
            'revoked_at' => now(),
            'revoked_by' => $actorUserId,
            'token_hash' => null,
            'activation_code_hash' => null,
            'activation_code_encrypted' => null,
        ]);

        WorkforceAuditLog::create([
            'company_id' => $device->company_id,
            'store_id' => $device->store_id,
            'actor_user_id' => $actorUserId,
            'action' => 'device.revoked',
            'subject_type' => WorkforceDevice::class,
            'subject_id' => $device->id,
            'after' => ['status' => 'revoked'],
        ]);
    }

    /**
     * Elimina del listado un terminal ya revocado (soft delete).
     * No vuelve a mostrarse; los fichajes históricos no se borran.
     */
    public function removeFromList(WorkforceDevice $device, ?int $actorUserId = null): void
    {
        if ($device->status !== 'revoked') {
            throw ValidationException::withMessages([
                'device' => 'Solo se pueden eliminar terminales revocados.',
            ]);
        }

        $before = $device->only(['id', 'uuid', 'name', 'status', 'store_id']);

        $device->token_hash = null;
        $device->activation_code_hash = null;
        $device->activation_code_encrypted = null;
        $device->save();
        $device->delete();

        WorkforceAuditLog::create([
            'company_id' => $device->company_id,
            'store_id' => $device->store_id,
            'actor_user_id' => $actorUserId,
            'action' => 'device.removed',
            'subject_type' => WorkforceDevice::class,
            'subject_id' => $device->id,
            'before' => $before,
            'after' => ['soft_deleted' => true],
        ]);
    }

    private function generateActivationCode(): string
    {
        return strtoupper(Str::random(4).'-'.Str::random(4));
    }
}
