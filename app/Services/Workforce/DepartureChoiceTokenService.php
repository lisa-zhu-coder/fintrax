<?php

namespace App\Services\Workforce;

use App\Models\WorkforceDevice;
use App\Workforce\PunchIntent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Autorización efímera tras verificar PIN en SALIDA cuando hace falta elegir descanso/fin.
 * No sustituye al PIN en almacenamiento persistente del cliente.
 */
final class DepartureChoiceTokenService
{
    private const TTL_SECONDS = 90;

    public function issue(WorkforceDevice $device, int $employeeId): string
    {
        $token = Str::random(48);
        Cache::put($this->key($token), [
            'device_id' => (int) $device->id,
            'employee_id' => $employeeId,
            'allowed_intents' => [PunchIntent::DEPARTURE_BREAK, PunchIntent::DEPARTURE_END],
            'issued_at' => now()->toIso8601String(),
        ], now()->addSeconds(self::TTL_SECONDS));

        return $token;
    }

    /**
     * @return array{device_id: int, employee_id: int, allowed_intents: list<string>}|null
     */
    public function consume(string $token, WorkforceDevice $device, string $intent): ?array
    {
        $payload = Cache::pull($this->key($token));
        if (! is_array($payload)) {
            return null;
        }
        if ((int) ($payload['device_id'] ?? 0) !== (int) $device->id) {
            return null;
        }
        $allowed = $payload['allowed_intents'] ?? [];
        if (! in_array($intent, $allowed, true)) {
            return null;
        }

        return [
            'device_id' => (int) $payload['device_id'],
            'employee_id' => (int) $payload['employee_id'],
            'allowed_intents' => $allowed,
        ];
    }

    private function key(string $token): string
    {
        return 'workforce:departure_choice:'.hash('sha256', $token);
    }
}
