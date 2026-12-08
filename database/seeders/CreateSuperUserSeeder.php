<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Antes creaba o reescribía una cuenta privilegiada con una contraseña fija.
 * Esa vía queda cerrada. La instalación inicial usa el comando de consola,
 * con un usuario y una contraseña elegidos, y nunca modifica una cuenta existente.
 */
class CreateSuperUserSeeder extends Seeder
{
    public function run(): void
    {
        $this->command?->error('Este seeder ya no crea ni modifica cuentas. Usa: php artisan user:create-admin USUARIO --password=... --super');
    }
}
