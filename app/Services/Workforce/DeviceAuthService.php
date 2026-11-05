<?php

namespace App\Services\Workforce;

use App\Models\Store;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceDevice;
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

        $plainCode = strtoupper(Str::random(4).'-'.Str::random(4));

        $device = WorkforceDevice::withoutGlobalScopes()->create([
            'company_id' => $store->company_id,
            'store_id' => $store->id,
            'name' => $name,
            'theme' => $theme,
            'status' => 'pending',
            'activation_code_hash' => Hash::make($plainCode),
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
}
