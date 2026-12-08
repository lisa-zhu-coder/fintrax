<?php

namespace App\Services\Workforce;

use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Cifrado autenticado del PIN (AES-256-GCM) y huella HMAC.
 * Las claves son independientes de APP_KEY.
 */
final class PinCrypto
{
    public function canIssue(): bool
    {
        return $this->keyMaterial($this->currentVersion()) !== null;
    }

    public function currentVersion(): int
    {
        return max(1, (int) config('workforce.pin_crypto.version', 1));
    }

    /**
     * @return array{ciphertext: string, version: int}
     */
    public function encrypt(string $pin): array
    {
        $version = $this->currentVersion();
        $material = $this->keyMaterial($version);
        if ($material === null) {
            throw new PinCryptoException('Faltan las claves para guardar un PIN de forma recuperable.');
        }

        return [
            'ciphertext' => $material['encrypter']->encryptString($pin),
            'version' => $version,
        ];
    }

    public function decrypt(string $ciphertext, int $version): string
    {
        $material = $this->keyMaterial($version);
        if ($material === null) {
            throw new PinCryptoException('No hay clave para esta versión del PIN.');
        }

        try {
            $pin = $material['encrypter']->decryptString($ciphertext);
        } catch (\Throwable $e) {
            throw new PinCryptoException('El PIN cifrado no se puede leer con la clave disponible.');
        }

        if (! is_string($pin) || preg_match('/^\d{4}$/', $pin) !== 1) {
            throw new PinCryptoException('El PIN cifrado no se puede leer con la clave disponible.');
        }

        return $pin;
    }

    public function lookup(string $pin, ?int $version = null): string
    {
        $material = $this->keyMaterial($version ?? $this->currentVersion());
        if ($material === null) {
            throw new PinCryptoException('Falta la clave de comprobación del PIN.');
        }

        return hash_hmac('sha256', $pin, $material['lookup']);
    }

    /**
     * @return array{encrypter: Encrypter, lookup: string}|null
     */
    private function keyMaterial(int $version): ?array
    {
        $current = $this->currentVersion();
        if ($version === $current) {
            return $this->pair(
                config('workforce.pin_crypto.cipher_key'),
                config('workforce.pin_crypto.lookup_key'),
            );
        }

        $previous = config('workforce.pin_crypto.previous_version');
        if ($previous !== null && $previous !== '' && (int) $previous === $version) {
            return $this->pair(
                config('workforce.pin_crypto.previous_cipher_key'),
                config('workforce.pin_crypto.previous_lookup_key'),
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

        $encoded = str_starts_with($configured, 'base64:')
            ? substr($configured, 7)
            : $configured;
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) !== 32) {
            return null;
        }

        return $raw;
    }
}

final class PinCryptoException extends RuntimeException {}
