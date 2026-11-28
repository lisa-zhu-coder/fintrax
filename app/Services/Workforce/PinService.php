<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\WorkforceDevice;
use App\Models\WorkforceEmployeePin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class PinService
{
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

    public function assign(
        Employee $employee,
        int $storeId,
        string $pin,
        ?int $actorUserId = null,
    ): WorkforceEmployeePin {
        $pin = $this->normalize($pin);
        $companyId = (int) $employee->company_id;

        if (! $employee->stores()->where('stores.id', $storeId)->exists()) {
            throw ValidationException::withMessages([
                'store_id' => 'El empleado no está asignado a este establecimiento.',
            ]);
        }

        if ($this->pinTakenInStore($companyId, $storeId, $pin, $employee->id)) {
            throw ValidationException::withMessages([
                'pin' => 'Ese PIN ya está en uso por otro empleado activo de este establecimiento.',
            ]);
        }

        return DB::transaction(function () use ($employee, $storeId, $pin, $actorUserId, $companyId) {
            $record = WorkforceEmployeePin::withoutGlobalScopes()
                ->where('employee_id', $employee->id)
                ->where('store_id', $storeId)
                ->first();

            $payload = [
                'company_id' => $companyId,
                'employee_id' => $employee->id,
                'store_id' => $storeId,
                'pin_hash' => Hash::make($pin),
                'is_active' => true,
                'failed_attempts' => 0,
                'locked_until' => null,
                'rotated_at' => now(),
                'revoked_at' => null,
                'created_by' => $actorUserId,
            ];

            if ($record) {
                $record->fill($payload)->save();

                return $record->fresh();
            }

            return WorkforceEmployeePin::withoutGlobalScopes()->create($payload);
        });
    }

    public function revoke(WorkforceEmployeePin $pin): void
    {
        $pin->update([
            'is_active' => false,
            'revoked_at' => now(),
            'pin_hash' => Hash::make('revoked-'.bin2hex(random_bytes(8))),
        ]);
    }

    /**
     * @return array{ok: bool, employee_id: ?int, code: ?string, message: ?string, pin: ?WorkforceEmployeePin}
     */
    public function verifyForDevice(WorkforceDevice $device, string $pin): array
    {
        try {
            $pin = $this->normalize($pin);
        } catch (ValidationException $e) {
            return $this->fail($device, null, 'invalid_pin_format', 'PIN incorrecto.');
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
            return $this->fail($device, null, 'invalid_pin', 'PIN incorrecto.');
        }

        $matched->update(['failed_attempts' => 0, 'locked_until' => null]);
        $device->update(['failed_pin_attempts' => 0, 'pin_locked_until' => null]);

        return [
            'ok' => true,
            'employee_id' => (int) $matched->employee_id,
            'code' => null,
            'message' => null,
            'pin' => $matched,
        ];
    }

    private function pinTakenInStore(int $companyId, int $storeId, string $pin, ?int $exceptEmployeeId): bool
    {
        $query = WorkforceEmployeePin::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('is_active', true)
            ->whereNull('revoked_at');

        if ($exceptEmployeeId) {
            $query->where('employee_id', '!=', $exceptEmployeeId);
        }

        foreach ($query->get() as $existing) {
            if (Hash::check($pin, $existing->pin_hash)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{ok: bool, employee_id: ?int, code: ?string, message: ?string, pin: ?WorkforceEmployeePin}
     */
    private function fail(WorkforceDevice $device, ?WorkforceEmployeePin $pin, string $code, string $message): array
    {
        $deviceAttempts = (int) $device->failed_pin_attempts + 1;
        $deviceUpdates = ['failed_pin_attempts' => $deviceAttempts];
        if ($deviceAttempts >= (int) config('workforce.device_pin_max_attempts', 20)) {
            $deviceUpdates['pin_locked_until'] = now()->addMinutes((int) config('workforce.device_pin_lock_minutes', 30));
            $deviceUpdates['failed_pin_attempts'] = 0;
        }
        $device->update($deviceUpdates);

        if ($pin) {
            $attempts = (int) $pin->failed_attempts + 1;
            $pinUpdates = ['failed_attempts' => $attempts];
            if ($attempts >= (int) config('workforce.pin_max_attempts', 5)) {
                $pinUpdates['locked_until'] = now()->addMinutes((int) config('workforce.pin_lock_minutes', 15));
                $pinUpdates['failed_attempts'] = 0;
            }
            $pin->update($pinUpdates);
        }

        return [
            'ok' => false,
            'employee_id' => null,
            'code' => $code,
            'message' => $message,
            'pin' => null,
        ];
    }
}
