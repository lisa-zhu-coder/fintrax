<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateAdminUserCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_creates_only_a_new_account_and_never_rewrites_one(): void
    {
        $adminRole = Role::create([
            'key' => 'admin',
            'name' => 'Admin',
            'level' => 1,
            'permissions' => [],
        ]);
        Role::create([
            'key' => 'super_admin',
            'name' => 'Super',
            'level' => 0,
            'permissions' => [],
        ]);

        $existing = User::create([
            'username' => 'ya-existe',
            'name' => 'Existente',
            'password' => 'clave-anterior-8',
            'role_id' => $adminRole->id,
        ]);
        $previous = $existing->fresh()->password;

        $this->artisan('user:create-admin', [
            'username' => 'ya-existe',
            '--password' => 'clave-nueva-99',
        ])->assertFailed();
        $this->assertTrue(Hash::check('clave-anterior-8', $existing->fresh()->password));
        $this->assertSame($previous, $existing->fresh()->password);

        $this->artisan('user:create-admin', [
            'username' => 'nuevo-super',
            '--password' => 'clave-super-8',
            '--super' => true,
        ])->assertFailed();
        $this->assertNull(User::query()->where('username', 'nuevo-super')->first());

        $this->artisan('user:create-admin', [
            'username' => 'nueva-admin',
            '--password' => 'clave-admin-8',
            '--name' => 'Nueva',
        ])->assertSuccessful();

        $created = User::query()->where('username', 'nueva-admin')->first();
        $this->assertNotNull($created);
        $this->assertSame($adminRole->id, $created->role_id);
        $this->assertTrue(Hash::check('clave-admin-8', $created->password));
        $this->assertSame($previous, $existing->fresh()->password);
    }

    public function test_first_superadmin_requires_an_empty_database_and_an_explicit_password(): void
    {
        Role::create([
            'key' => 'super_admin',
            'name' => 'Super',
            'level' => 0,
            'permissions' => [],
        ]);

        $this->artisan('user:create-admin', [
            'username' => 'primera',
            '--password' => 'corta',
            '--super' => true,
        ])->assertFailed();
        $this->assertSame(0, User::count());

        $this->artisan('user:create-admin', [
            'username' => 'primera',
            '--password' => 'clave-primera-8',
            '--super' => true,
        ])->assertSuccessful();

        $user = User::query()->where('username', 'primera')->first();
        $this->assertNotNull($user);
        $this->assertSame('super_admin', $user->role->key);
        $this->assertTrue(Hash::check('clave-primera-8', $user->password));
    }
}
