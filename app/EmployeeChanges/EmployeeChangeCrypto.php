<?php

namespace App\EmployeeChanges;

use Illuminate\Encryption\Encrypter;

/**
 * Cifrado de propuestas y motivos. Las claves no sirven para el PIN ni salen de APP_KEY.
 */
final class EmployeeChangeCrypto
{
    public const VALUE = 'value';

    public const BASELINE = 'baseline';

    public const REASON = 'reason';

    public function __construct(private readonly EmployeeChangeFields $fields) {}

    public function canUseCurrent(): bool
    {
        return $this->material($this->currentVersion()) !== null;
    }

    public function currentVersion(): int
    {
        return max(1, (int) config('employee_changes.version', 1));
    }

    public function encrypt(string $kind, string $field, mixed $value): array
    {
        $version = $this->currentVersion();

        return [
            'ciphertext' => $this->encryptForVersion($kind, $field, $value, $version),
            'version' => $version,
        ];
    }

    public function encryptForVersion(string $kind, string $field, mixed $value, int $version): string
    {
        $material = $this->material($version);
        if ($material === null) {
            throw new EmployeeChangeException(EmployeeChangeException::KEYS, 'Faltan las claves para guardar la solicitud.');
        }

        return $material['encrypter']->encryptString($this->fields->pack($field, ['kind' => $kind, 'value' => $value]));
    }

    public function decrypt(string $kind, string $ciphertext, int $version, string $field): mixed
    {
        $material = $this->material($version);
        if ($material === null) {
            throw new EmployeeChangeException(EmployeeChangeException::KEYS, 'No hay clave para leer esta solicitud.');
        }

        try {
            $packed = $material['encrypter']->decryptString($ciphertext);
            $outer = json_decode($packed, true, 8, JSON_THROW_ON_ERROR);
            $inner = is_array($outer['value'] ?? null) ? $outer['value'] : null;
        } catch (\Throwable) {
            throw new EmployeeChangeException(EmployeeChangeException::KEYS, 'No se puede leer la solicitud con la clave disponible.');
        }

        if (($outer['field'] ?? null) !== $field || ($inner['kind'] ?? null) !== $kind || ! array_key_exists('value', $inner)) {
            throw new EmployeeChangeException(EmployeeChangeException::KEYS, 'No se puede leer la solicitud con la clave disponible.');
        }

        return $inner['value'];
    }

    public function hmac(string $field, mixed $canonical, int $version): string
    {
        $material = $this->material($version);
        if ($material === null) {
            throw new EmployeeChangeException(EmployeeChangeException::KEYS, 'Falta la clave para comprobar si la ficha ha cambiado.');
        }

        return hash_hmac('sha256', $this->fields->pack($field, $canonical), $material['lookup']);
    }

    /**
     * @return array{encrypter: Encrypter, lookup: string}|null
     */
    private function material(int $version): ?array
    {
        if ($version === $this->currentVersion()) {
            return $this->pair(config('employee_changes.cipher_key'), config('employee_changes.lookup_key'));
        }

        $previous = config('employee_changes.previous_version');
        if ($previous !== null && $previous !== '' && (int) $previous === $version) {
            return $this->pair(
                config('employee_changes.previous_cipher_key'),
                config('employee_changes.previous_lookup_key'),
            );
        }

        return null;
    }

    /**
     * @return array{encrypter: Encrypter, lookup: string}|null
     */
    private function pair(mixed $cipherKey, mixed $lookupKey): ?array
    {
        $cipher = $this->rawKey(is_string($cipherKey) ? $cipherKey : null);
        $lookup = $this->rawKey(is_string($lookupKey) ? $lookupKey : null);
        if ($cipher === null || $lookup === null) {
            return null;
        }

        return [
            'encrypter' => new Encrypter($cipher, 'aes-256-gcm'),
            'lookup' => $lookup,
        ];
    }

    private function rawKey(?string $configured): ?string
    {
        if ($configured === null || $configured === '') {
            return null;
        }
        $encoded = str_starts_with($configured, 'base64:') ? substr($configured, 7) : $configured;
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) !== 32) {
            return null;
        }

        return $raw;
    }
}
