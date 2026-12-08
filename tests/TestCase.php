<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Cada cambio de usuario deja en la sesión el hash de esa contraseña.
     * El middleware de sesión sigue activo: un hash antiguo cierra la sesión.
     */
    public function actingAs($user, $guard = null)
    {
        $result = parent::actingAs($user, $guard);

        $password = $user?->getAuthPassword();
        if (is_string($password) && $password !== '') {
            $this->replaceSavedPasswordHash($password);
        }

        return $result;
    }

    /**
     * Sustituye el hash guardado sin envejecer los datos flash de la sesión.
     * Así, cambiar de usuario no cierra la sesión y un error de validación sigue rellenando el formulario.
     */
    private function replaceSavedPasswordHash(string $password): void
    {
        $session = $this->app['session'];
        // La petición siguiente puede no reenviar la cookie y conservar estos atributos.
        $session->put('password_hash_web', $password);

        $handler = $session->getHandler();
        $id = $session->getId();
        $raw = $handler->read($id);
        $stored = [];
        if (is_string($raw) && $raw !== '') {
            $decoded = @unserialize($raw);
            if (! is_array($decoded)) {
                $decoded = json_decode($raw, true);
            }
            if (is_array($decoded)) {
                $stored = $decoded;
            }
        }
        $stored['password_hash_web'] = $password;
        $payload = is_string($raw) && $raw !== '' && ! is_array(@unserialize($raw))
            ? json_encode($stored)
            : serialize($stored);
        $handler->write($id, $payload);
    }
}
