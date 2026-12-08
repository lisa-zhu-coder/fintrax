<?php

namespace Tests\Feature\Portal;

use App\Mail\PasswordChangedMail;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PortalAccessToken;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Tests\TestCase;

class PasswordChangeTest extends TestCase
{
    private Company $company;

    private Company $otherCompany;

    private Role $adminRole;

    private Role $portalRole;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'http://localhost',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        URL::forceRootUrl('http://localhost');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->schema();

        $this->company = Company::create(['name' => 'Empresa A']);
        $this->otherCompany = Company::create(['name' => 'Empresa B']);
        $this->adminRole = Role::create([
            'key' => 'admin',
            'name' => 'Admin',
            'level' => 1,
            'permissions' => [],
        ]);
        $this->portalRole = Role::create([
            'key' => 'portal_employee',
            'name' => 'Portal',
            'level' => 5,
            'permissions' => [],
        ]);
    }

    public function test_web_user_changes_only_their_password_and_receives_a_notice(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin.prueba', $this->adminRole, $this->company->id);
        $other = $this->makeUser('otra.empresa', $this->adminRole, $this->otherCompany->id, 'clave-ajena-1');
        $previous = $other->password;

        $this->actingAs($admin)
            ->get(route('account.password.edit'))
            ->assertOk()
            ->assertSee('Cambiar mi contraseña')
            ->assertSee('Contraseña actual')
            ->assertSee('Contraseña nueva')
            ->assertSee('Confirmar nueva contraseña')
            ->assertSee('name="_token"', false)
            ->assertDontSee('name="user_id"', false);

        $this->actingAs($admin)->post(route('account.password.update'), [
            'user_id' => $other->id,
            'current_password' => 'clave-actual-1',
            'password' => 'clave-nueva-8',
            'password_confirmation' => 'clave-nueva-8',
        ])->assertRedirect(route('account.password.edit'));

        $this->assertTrue(Hash::check('clave-nueva-8', $admin->fresh()->password));
        $this->assertFalse(Hash::check('clave-actual-1', $admin->fresh()->password));
        $this->assertSame($previous, $other->fresh()->password);
        $this->assertAuthenticatedAs($admin);
        $this->assertDatabaseHas('workforce_audit_logs', [
            'actor_user_id' => $admin->id,
            'action' => 'password_changed',
            'subject_id' => $admin->id,
        ]);
        $this->assertNull(WorkforceAuditLog::query()->where('actor_user_id', $admin->id)->value('before'));

        Mail::assertSent(PasswordChangedMail::class, function (PasswordChangedMail $mail) use ($admin) {
            $html = $mail->render();

            return $mail->hasTo($admin->email)
                && str_contains($html, 'admin.prueba')
                && str_contains($html, '/mi/recuperar')
                && ! str_contains($html, 'clave-nueva-8')
                && ! str_contains($html, 'clave-actual-1')
                && ! str_contains($html, 'signature=');
        });

        auth()->logout();
        $this->post('/login', [
            'username' => 'admin.prueba',
            'password' => 'clave-actual-1',
        ])->assertSessionHasErrors('username');
        $this->post('/login', [
            'username' => 'admin.prueba',
            'password' => 'clave-nueva-8',
        ])->assertRedirect(route('dashboard'));
    }

    public function test_portal_employee_uses_the_same_password_on_web_and_mobile(): void
    {
        Mail::fake();
        $user = $this->makeUser('elena.portal', $this->portalRole, $this->company->id);
        $this->makeEmployee('Elena Portal', $user);

        $this->actingAs($user)->get(route('account.password.edit'))->assertForbidden();
        $this->actingAs($user)
            ->get(route('portal.password.edit'))
            ->assertOk()
            ->assertSee('Cambiar contraseña')
            ->assertSee('Fintrax Web y Workforce Móvil');

        $this->actingAs($user)->post(route('portal.password.update'), [
            'current_password' => 'clave-actual-1',
            'password' => 'clave-movil-8',
            'password_confirmation' => 'clave-movil-8',
        ])->assertRedirect(route('portal.password.edit'));

        auth()->logout();
        $this->post('/login', [
            'username' => 'elena.portal',
            'password' => 'clave-movil-8',
        ])->assertRedirect(route('portal.home'));
        auth()->logout();
        $this->post('/mi/login', [
            'username' => 'elena.portal',
            'password' => 'clave-actual-1',
        ])->assertSessionHasErrors('username');
        $this->post('/mi/login', [
            'username' => 'elena.portal',
            'password' => 'clave-movil-8',
        ])->assertRedirect(route('portal.home'));
    }

    public function test_linked_admin_can_change_the_password_from_either_screen(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin.ficha', $this->adminRole, $this->company->id);
        $this->makeEmployee('Admin Ficha', $admin);
        $companyBefore = session('company_id');

        $this->actingAs($admin)->post(route('portal.password.update'), [
            'current_password' => 'clave-actual-1',
            'password' => 'clave-portal-8',
            'password_confirmation' => 'clave-portal-8',
        ])->assertRedirect(route('portal.password.edit'));
        $this->assertSame($companyBefore, session('company_id'));

        $this->actingAs($admin)->post(route('account.password.update'), [
            'current_password' => 'clave-portal-8',
            'password' => 'clave-web-88',
            'password_confirmation' => 'clave-web-88',
        ])->assertRedirect(route('account.password.edit'));

        auth()->logout();
        $this->post('/login', [
            'username' => 'admin.ficha',
            'password' => 'clave-web-88',
        ])->assertRedirect(route('dashboard'));
        auth()->logout();
        $this->post('/mi/login', [
            'username' => 'admin.ficha',
            'password' => 'clave-web-88',
        ])->assertRedirect(route('portal.home'));
    }

    public function test_password_change_rejects_bad_input_and_limits_attempts(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin.limites', $this->adminRole, $this->company->id);

        $this->actingAs($admin)->from(route('account.password.edit'))->post(route('account.password.update'), [
            'current_password' => 'equivocada-1',
            'password' => 'clave-nueva-8',
            'password_confirmation' => 'clave-nueva-8',
        ])->assertSessionHasErrors([
            'current_password' => 'La contraseña actual no es correcta.',
        ]);

        $this->actingAs($admin)->from(route('account.password.edit'))->post(route('account.password.update'), [
            'current_password' => 'clave-actual-1',
            'password' => 'corta',
            'password_confirmation' => 'corta',
        ])->assertSessionHasErrors('password');

        $this->actingAs($admin)->from(route('account.password.edit'))->post(route('account.password.update'), [
            'current_password' => 'clave-actual-1',
            'password' => '1234',
            'password_confirmation' => '1234',
        ])->assertSessionHasErrors('password');

        $this->actingAs($admin)->from(route('account.password.edit'))->post(route('account.password.update'), [
            'current_password' => 'clave-actual-1',
            'password' => 'clave-nueva-8',
            'password_confirmation' => 'otra-distinta',
        ])->assertSessionHasErrors([
            'password' => 'La confirmación no coincide con la contraseña nueva.',
        ]);
        $this->assertTrue(Hash::check('clave-actual-1', $admin->fresh()->password));

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->actingAs($admin)->post(route('account.password.update'), [
                'current_password' => 'equivocada-'.$attempt,
                'password' => 'clave-nueva-8',
                'password_confirmation' => 'clave-nueva-8',
            ])->assertSessionHasErrors('current_password');
        }

        $this->actingAs($admin)->from(route('account.password.edit'))->post(route('account.password.update'), [
            'current_password' => 'clave-actual-1',
            'password' => 'clave-nueva-8',
            'password_confirmation' => 'clave-nueva-8',
        ])->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check('clave-actual-1', $admin->fresh()->password));

        RateLimiter::clear('account-password:'.$admin->id);
        $this->actingAs($admin)->post(route('account.password.update'), [
            'current_password' => 'clave-actual-1',
            'password' => 'clave-nueva-8',
            'password_confirmation' => 'clave-nueva-8',
        ])->assertRedirect(route('account.password.edit'));
        $this->assertTrue(Hash::check('clave-nueva-8', $admin->fresh()->password));
    }

    public function test_other_sessions_lose_access_and_the_current_one_stays(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin.sesion', $this->adminRole, $this->company->id);
        $admin->setRememberToken('recuerdo-anterior');
        $admin->save();

        $this->actingAs($admin)->get(route('account.password.edit'))->assertOk();
        $previousHash = session('password_hash_web');
        $this->assertSame($admin->password, $previousHash);

        $this->actingAs($admin)->post(route('account.password.update'), [
            'current_password' => 'clave-actual-1',
            'password' => 'clave-sesion-8',
            'password_confirmation' => 'clave-sesion-8',
        ])->assertRedirect(route('account.password.edit'));

        $this->assertAuthenticatedAs($admin);
        $this->assertSame($admin->fresh()->password, session('password_hash_web'));
        $this->assertNotSame('recuerdo-anterior', $admin->fresh()->remember_token);

        session(['password_hash_web' => $previousHash]);
        session()->save();
        $this->get(route('account.password.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_failed_notice_keeps_the_new_password(): void
    {
        $logged = false;
        \Illuminate\Support\Facades\Log::listen(function ($event) use (&$logged) {
            $encoded = json_encode($event->context);
            if ($event->level === 'warning'
                && $event->message === 'password_change_notice_failed'
                && ! str_contains((string) $encoded, 'clave-correo-8')) {
                $logged = true;
            }
        });
        Mail::shouldReceive('to')->once()->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new RuntimeException('smtp'));
        $admin = $this->makeUser('admin.correo', $this->adminRole, $this->company->id);

        $this->actingAs($admin)->post(route('account.password.update'), [
            'current_password' => 'clave-actual-1',
            'password' => 'clave-correo-8',
            'password_confirmation' => 'clave-correo-8',
        ])->assertRedirect(route('account.password.edit'));

        $this->assertTrue(Hash::check('clave-correo-8', $admin->fresh()->password));
        $this->assertTrue($logged);
    }

    public function test_pending_account_cannot_skip_activation_through_recovery(): void
    {
        Mail::fake();
        $pending = $this->makeUser('pendiente.portal', $this->portalRole, $this->company->id);
        $pending->activated_at = null;
        $pending->must_change_password = true;
        $pending->save();
        $employee = $this->makeEmployee('Pendiente Portal', $pending);
        $original = $pending->fresh()->password;

        $this->post(route('portal.recovery.store'), ['email' => $pending->email])
            ->assertSessionHas('status');
        Mail::assertNothingSent();

        $plain = str_repeat('ab', 32);
        PortalAccessToken::create([
            'user_id' => $pending->id,
            'employee_id' => $employee->id,
            'company_id' => $this->company->id,
            'purpose' => 'recovery',
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->addHour(),
        ]);
        $url = URL::temporarySignedRoute('portal.recovery.update', now()->addHour(), ['token' => $plain]);

        $this->post($url, [
            'password' => 'clave-salto-8',
            'password_confirmation' => 'clave-salto-8',
        ])->assertSessionHasErrors('token');

        $pending->refresh();
        $this->assertSame($original, $pending->password);
        $this->assertNull($pending->activated_at);
        $this->assertNotNull(PortalAccessToken::query()->where('user_id', $pending->id)->value('consumed_at'));
    }

    private function makeUser(string $username, Role $role, int $companyId, string $password = 'clave-actual-1'): User
    {
        return User::create([
            'company_id' => $companyId,
            'username' => $username,
            'name' => $username,
            'email' => $username.'@ejemplo.test',
            'password' => $password,
            'role_id' => $role->id,
            'is_active' => true,
            'must_change_password' => false,
            'activated_at' => now(),
        ]);
    }

    private function makeEmployee(string $name, User $user): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'company_id' => $user->company_id,
            'full_name' => $name,
            'first_name' => 'Elena',
            'last_name' => 'Portal',
            'email' => $user->email,
            'position' => 'Dependienta',
            'user_id' => $user->id,
        ]);
    }

    private function schema(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('clients_module_enabled')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->integer('level')->default(0);
            $table->json('permissions')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('username')->unique();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('activated_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('company_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('full_name');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('position')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->date('end_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('portal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('company_id');
            $table->string('purpose', 20);
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('workforce_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->unsignedBigInteger('actor_device_id')->nullable();
            $table->string('action', 64);
            $table->string('subject_type', 64)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });
    }
}
