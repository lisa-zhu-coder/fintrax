<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;

class CreateAdminUser extends Command
{
    protected $signature = 'user:create-admin
        {username : Nombre de usuario nuevo}
        {--password= : Contraseña elegida, de al menos 8 caracteres}
        {--name= : Nombre visible}
        {--super : Crea el primer superadministrador. Solo si la base no tiene usuarios}';

    protected $description = 'Crea una cuenta nueva con una contraseña indicada. No modifica cuentas existentes.';

    public function handle(): int
    {
        $username = trim((string) $this->argument('username'));
        $password = (string) $this->option('password');

        if ($username === '' || strlen($password) < 8) {
            $this->error('Indica un usuario y una contraseña de al menos 8 caracteres. No se ha creado ninguna cuenta.');

            return 1;
        }

        if (User::query()->where('username', $username)->exists()) {
            $this->error('Ese usuario ya existe. No se ha modificado ninguna cuenta.');

            return 1;
        }

        $super = (bool) $this->option('super');
        $hasUsers = User::query()->exists();
        if ($super && $hasUsers) {
            $this->error('La base ya tiene usuarios. No se crea un superadministrador y no se ha modificado ninguna cuenta.');

            return 1;
        }

        $role = Role::query()->where('key', $super ? 'super_admin' : 'admin')->first();
        if (! $role) {
            $this->error('No existe el rol necesario. No se ha creado ninguna cuenta.');

            return 1;
        }

        User::create([
            'username' => $username,
            'name' => trim((string) $this->option('name')) ?: $username,
            'password' => $password,
            'role_id' => $role->id,
            'company_id' => null,
            'store_id' => null,
        ]);

        $this->info('Cuenta creada. La contraseña no se vuelve a mostrar.');

        return 0;
    }
}
