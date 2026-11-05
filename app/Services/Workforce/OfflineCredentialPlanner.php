<?php

namespace App\Services\Workforce;

/**
 * Planificador de material offline para PIN.
 *
 * IMPORTANTE: la verificación offline definitiva está DESACTIVADA
 * (config workforce.offline_pin.enabled = false) hasta aprobar
 * docs/workforce/offline-pin-security.md.
 *
 * Este servicio solo define la forma del paquete y rechaza la generación
 * mientras el flag esté en false.
 */
final class OfflineCredentialPlanner
{
    public function isEnabled(): bool
    {
        return (bool) config('workforce.offline_pin.enabled', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function describeStrategy(): array
    {
        return [
            'enabled' => $this->isEnabled(),
            'document' => 'docs/workforce/offline-pin-security.md',
            'summary' => 'No se descargan hashes bcrypt a IndexedDB. El residual de un PIN de 4 dígitos es inevitable si el verificador vive en el cliente; se mitiga con TTL corto, KDF costoso, rate-limit local y revisión server-side.',
            'algo' => config('workforce.offline_pin.algo'),
            'iterations' => config('workforce.offline_pin.iterations'),
            'bundle_ttl_hours' => config('workforce.offline_credential_ttl_hours'),
        ];
    }

    /**
     * @throws \RuntimeException
     */
    public function buildBundleForDevice(int $deviceId): array
    {
        if (! $this->isEnabled()) {
            throw new \RuntimeException(
                'La generación de credenciales PIN offline está desactivada hasta aprobación de seguridad.'
            );
        }

        // Placeholder: implementación real tras aprobación del informe de seguridad.
        return [
            'version' => (int) config('workforce.offline_pin.bundle_version', 1),
            'device_id' => $deviceId,
            'entries' => [],
            'expires_at' => now()->addHours((int) config('workforce.offline_credential_ttl_hours', 12))->toIso8601String(),
        ];
    }
}
