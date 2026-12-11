<?php

namespace Tests\Feature\Portal;

use App\Mail\PortalAccessLinkMail;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Portal\EmployeeUserLinkCheck;
use App\Portal\PortalIdentity;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Tests\TestCase;

class PortalPhaseOneTest extends TestCase
{
    private Company $company;

    private Company $otherCompany;

    private Store $store;

    private Store $otherStore;

    private Role $portalRole;

    private Role $adminRole;

    private Role $managerRole;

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
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Luz del Tajo', 'slug' => 'luz']);
        $this->otherStore = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda ajena', 'slug' => 'ajena']);
        Store::create(['company_id' => $this->otherCompany->id, 'name' => 'Otra empresa', 'slug' => 'otra']);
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
        $this->managerRole = Role::create([
            'key' => 'manager',
            'name' => 'Manager',
            'level' => 2,
            'permissions' => ['view' => true, 'edit' => true, 'create' => true, 'delete' => true],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_archived_duplicate_in_the_same_company_blocks_the_index_without_changing_rows(): void
    {
        $user = $this->makeUser('compartido', $this->portalRole);
        $first = $this->makeEmployee('Una', $user->id);
        $second = $this->makeEmployee('Otra', $user->id);
        $second->delete();

        $groups = EmployeeUserLinkCheck::duplicateGroups();
        $this->assertCount(1, $groups);
        $this->assertSame($this->company->id, $groups[0]['company_id']);
        $this->assertSame([$first->id, $second->id], $groups[0]['employee_ids']);

        try {
            EmployeeUserLinkCheck::addUniqueIndex();
            $this->fail('El índice no debía crearse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No se ha modificado ningún dato', $e->getMessage());
            $this->assertStringContainsString('empresa '.$this->company->id, $e->getMessage());
            $this->assertStringNotContainsString('Una', $e->getMessage());
        }

        $this->assertFalse(EmployeeUserLinkCheck::uniqueIndexExists());
        $this->assertFalse(EmployeeUserLinkCheck::globalUniqueIndexExists());
        $this->assertSame($user->id, (int) DB::table('employees')->where('id', $first->id)->value('user_id'));
        $this->assertSame($user->id, (int) DB::table('employees')->where('id', $second->id)->value('user_id'));
        $this->assertNotNull(DB::table('employees')->where('id', $second->id)->value('deleted_at'));
    }

    public function test_active_duplicate_in_the_same_company_blocks_the_index(): void
    {
        $user = $this->makeUser('doble', $this->portalRole);
        $this->makeEmployee('Ficha Uno', $user->id);
        $this->makeEmployee('Ficha Dos', $user->id);
        $this->makeEmployee('Otra Empresa', $user->id, null, null, $this->otherCompany);

        $groups = EmployeeUserLinkCheck::duplicateGroups();
        $this->assertCount(1, $groups);
        $this->assertSame($this->company->id, $groups[0]['company_id']);
        $this->assertCount(2, $groups[0]['employee_ids']);

        $this->expectException(RuntimeException::class);
        EmployeeUserLinkCheck::addUniqueIndex();
    }

    public function test_one_account_with_one_file_per_company_gets_the_composite_index(): void
    {
        $user = $this->makeUser('dos.empresas', $this->adminRole, $this->company->id);
        $first = $this->makeEmployee('Ficha Empresa A', $user->id);
        $second = $this->makeEmployee('Ficha Empresa B', $user->id, null, null, $this->otherCompany);
        $this->makeEmployee('Sin usuario');
        $this->makeEmployee('Otra sin usuario');

        $this->assertSame([], EmployeeUserLinkCheck::duplicateGroups());
        $this->assertSame([[
            'user_id' => $user->id,
            'company_ids' => [$this->company->id, $this->otherCompany->id],
            'employee_ids' => [$first->id, $second->id],
        ]], EmployeeUserLinkCheck::crossCompanyGroups());

        EmployeeUserLinkCheck::addUniqueIndex();
        EmployeeUserLinkCheck::addUniqueIndex();
        $this->assertTrue(EmployeeUserLinkCheck::uniqueIndexExists());
        $this->assertFalse(EmployeeUserLinkCheck::globalUniqueIndexExists());

        $this->makeEmployee('Tercera sin usuario');
        $this->assertSame($user->id, (int) DB::table('employees')->where('id', $first->id)->value('user_id'));
        $this->assertSame($user->id, (int) DB::table('employees')->where('id', $second->id)->value('user_id'));

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->makeEmployee('Repetida en A', $user->id);
    }

    public function test_migration_creates_and_drops_only_the_composite_index(): void
    {
        $user = $this->makeUser('migrada', $this->adminRole, $this->company->id);
        $this->makeEmployee('Ficha A', $user->id);
        $this->makeEmployee('Ficha B', $user->id, null, null, $this->otherCompany);
        $migration = include database_path('migrations/2026_11_28_210300_add_unique_employee_user_id_when_safe.php');

        $migration->up();
        $this->assertTrue(EmployeeUserLinkCheck::uniqueIndexExists());
        $this->assertFalse(EmployeeUserLinkCheck::globalUniqueIndexExists());

        $migration->down();
        $this->assertFalse(EmployeeUserLinkCheck::uniqueIndexExists());
        $this->assertSame(2, DB::table('employees')->where('user_id', $user->id)->count());
    }

    public function test_link_check_command_accepts_other_companies_and_rejects_the_same_company(): void
    {
        $user = $this->makeUser('comando', $this->adminRole, $this->company->id);
        $first = $this->makeEmployee('Nombre Privado', $user->id, 'privado@ejemplo.test');
        $second = $this->makeEmployee('Nombre Ajeno', $user->id, null, null, $this->otherCompany);

        $this->artisan('portal:check-employee-links')
            ->expectsOutputToContain('permitido')
            ->expectsOutputToContain('user_id '.$user->id.' → empresas '.$this->company->id.', '.$this->otherCompany->id.' · fichas '.$first->id.', '.$second->id)
            ->expectsOutputToContain('No hay cuentas con dos fichas en la misma empresa.')
            ->doesntExpectOutputToContain('Nombre Privado')
            ->doesntExpectOutputToContain('privado@ejemplo.test')
            ->assertExitCode(0);

        $archived = $this->makeEmployee('Archivada Privada', $user->id);
        $archived->delete();

        $this->artisan('portal:check-employee-links')
            ->expectsOutputToContain('user_id '.$user->id.' · empresa '.$this->company->id.' → fichas '.$first->id.', '.$archived->id)
            ->doesntExpectOutputToContain('Archivada Privada')
            ->assertExitCode(1);

        $this->assertSame(3, DB::table('employees')->where('user_id', $user->id)->count());
    }

    public function test_email_invitation_is_single_use_and_creates_a_portal_only_account(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin', $this->adminRole, $this->company->id);
        $employee = $this->makeEmployee('Ana Portal', null, 'ana@ejemplo.test');
        $employee->stores()->attach($this->store->id);

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $employee))
            ->assertRedirect(route('employees.show', $employee));

        $employee->refresh();
        $user = User::findOrFail($employee->user_id);
        $this->assertTrue($user->isPortalEmployee());
        $this->assertSame(0, DB::table('company_user')->count());
        $this->assertFalse($user->hasPermission('dashboard.main.view'));
        $this->assertFalse($user->hasPermission('hr.employees.view_own'));
        $this->assertFalse($user->hasPermission('hr.payroll.view'));
        $this->assertFalse($user->hasPermission('hr.workforce_schedules.view'));
        $this->assertFalse($user->hasPermission('hr.workforce_portal.view'));
        $this->assertFalse($user->hasPermission('financial.daily_closes.view'));

        $url = null;
        Mail::assertSent(PortalAccessLinkMail::class, function (PortalAccessLinkMail $mail) use (&$url, $user) {
            $url = $mail->url;

            return str_contains($mail->url, '/mi/invitacion/') && $mail->username === $user->username;
        });

        $target = $this->signedPath($url);
        $this->post($target, [
            'password' => '1234',
            'password_confirmation' => '1234',
        ])->assertSessionHasErrors('password');

        $this->assertSame('ana.portal', $user->username);
        $this->post($target, [
            'password' => 'clave-segura-1',
            'password_confirmation' => 'clave-segura-1',
        ])->assertOk()
            ->assertSee('Tu cuenta ya está activada')
            ->assertSee(route('portal.login'), false);

        auth()->logout();
        $this->post(route('portal.login.store'), [
            'username' => 'ana.portal',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('portal.home'));

        $this->post($target, [
            'password' => 'clave-segura-2',
            'password_confirmation' => 'clave-segura-2',
        ])->assertSessionHasErrors('token');

        $this->assertFalse($user->fresh()->must_change_password);
    }

    public function test_invitation_requires_saved_name_and_email_and_never_shows_a_password(): void
    {
        $admin = $this->makeUser('admin2', $this->adminRole, $this->company->id);
        $employee = $this->makeEmployee('Bea Torres');
        $employee->gross_salary = 1800;
        $employee->save();

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $employee))
            ->assertSessionHasErrors('portal');

        $this->assertNull($employee->fresh()->user_id);
        $this->assertNull(session('portal_temporary_access'));

        $employee->email = 'bea@ejemplo.test';
        $employee->last_name = null;
        $employee->save();
        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->from(route('employees.show', $employee))
            ->post(route('employees.portal-access.store', $employee))
            ->assertSessionHasErrors('portal');
        $this->assertNull($employee->fresh()->user_id);
    }

    public function test_portal_account_cannot_open_backoffice_or_other_employee_data(): void
    {
        $user = $this->makeUser('ana.portal', $this->portalRole, $this->company->id, 'clave-segura-1');
        $user->must_change_password = false;
        $user->save();
        $employee = $this->makeEmployee('Ana Portal', $user->id, 'ana@ejemplo.test');
        $employee->stores()->attach($this->store->id);
        $stranger = $this->makeEmployee('Sara Ajena');
        $stranger->dni = '12345678Z';
        $stranger->gross_salary = 2500;
        $stranger->save();

        DB::table('company_user')->insert([
            'user_id' => $user->id,
            'company_id' => $this->company->id,
            'role_id' => $this->adminRole->id,
            'store_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse($user->fresh()->hasPermission('hr.employees.edit'));
        $this->assertFalse($user->fresh()->hasPermission('hr.workforce_schedules.view'));

        $this->actingAs($user);
        foreach ([
            '/dashboard',
            '/',
            route('financial.daily-closes'),
            route('financial.expenses'),
            route('employees.index'),
            route('users.index'),
            route('invoices.index'),
            route('orders.index'),
            route('payroll.pending-send'),
            route('inventory.categories.index'),
            route('module-settings.index'),
            route('workforce.schedules.index'),
            route('workforce.hour-bank.index'),
            route('workforce.time-control'),
            route('settings.workforce.time-control'),
            route('company.select'),
        ] as $url) {
            $this->get($url)->assertForbidden();
        }

        $this->post(route('company.switch'), ['company_id' => $this->otherCompany->id])->assertForbidden();
        $api = $this->getJson('/api/user');
        $this->assertContains($api->status(), [401, 403]);
        $api->assertDontSee('Sara Ajena');

        $this->get(route('portal.perfil', ['employee_id' => $stranger->id]))
            ->assertOk()
            ->assertSee('Ana Portal')
            ->assertDontSee('Sara Ajena')
            ->assertDontSee('12345678Z')
            ->assertDontSee('2500');

        $this->withSession(['company_id' => $this->otherCompany->id])
            ->get(route('portal.perfil'))
            ->assertOk()
            ->assertSee('Empresa A')
            ->assertDontSee('Empresa B');

        $this->get(route('portal.horarios', ['vista' => 'equipo', 'establecimiento' => $this->otherStore->id]))
            ->assertOk()
            ->assertSee('Luz del Tajo')
            ->assertDontSee('Tienda ajena')
            ->assertDontSee('Otra empresa')
            ->assertSee('Sin turno');
    }

    public function test_closed_duplicate_or_unlinked_accounts_cannot_enter(): void
    {
        $ended = $this->makeUser('baja', $this->portalRole, $this->company->id, 'clave-segura-1');
        $this->makeEmployee('Empleada Baja', $ended->id, null, now()->subDay()->toDateString());
        $this->post(route('portal.login.store'), [
            'username' => 'baja',
            'password' => 'clave-segura-1',
        ])->assertSessionHasErrors('username');

        $archivedUser = $this->makeUser('archivada', $this->portalRole, $this->company->id, 'clave-segura-1');
        $archived = $this->makeEmployee('Empleada Archivada', $archivedUser->id);
        $archived->delete();
        $this->post(route('portal.login.store'), [
            'username' => 'archivada',
            'password' => 'clave-segura-1',
        ])->assertSessionHasErrors('username');

        $shared = $this->makeUser('duplicada', $this->portalRole, $this->company->id, 'clave-segura-1');
        $this->makeEmployee('Ficha Uno', $shared->id);
        $this->makeEmployee('Ficha Dos', $shared->id);
        $this->post(route('portal.login.store'), [
            'username' => 'duplicada',
            'password' => 'clave-segura-1',
        ])->assertSessionHasErrors(['username' => 'Esta cuenta no puede usarse porque tiene más de una ficha en la misma empresa.']);
        $this->assertSame(2, DB::table('employees')->where('user_id', $shared->id)->count());
    }

    public function test_account_with_files_in_two_companies_keeps_backoffice_and_portal_stays_closed(): void
    {
        $admin = $this->makeUser('admin.dos', $this->adminRole, $this->company->id, 'clave-segura-1');
        DB::table('company_user')->insert([
            ['user_id' => $admin->id, 'company_id' => $this->company->id, 'role_id' => $this->adminRole->id, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $admin->id, 'company_id' => $this->otherCompany->id, 'role_id' => $this->adminRole->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $first = $this->makeEmployee('Ficha Empresa A', $admin->id);
        $second = $this->makeEmployee('Ficha Empresa B', $admin->id, null, null, $this->otherCompany);
        $first->dni = '11111111H';
        $first->save();
        $second->dni = '22222222J';
        $second->save();

        $this->post('/login', [
            'username' => 'admin.dos',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($admin);

        session(['company_id' => $this->otherCompany->id]);
        $this->assertSame($second->id, $admin->fresh()->employeeForCompany()?->id);
        session(['company_id' => $this->company->id]);
        $this->assertSame($first->id, $admin->fresh()->employeeForCompany()?->id);

        $this->get(route('portal.home'))->assertRedirect(route('portal.company'));
        $this->get(route('portal.perfil', ['employee_id' => $first->id, 'company_id' => $this->company->id]))
            ->assertRedirect(route('portal.company'))
            ->assertDontSee('11111111H')
            ->assertDontSee('22222222J');
        $this->assertSame($this->company->id, (int) session('company_id'));

        $this->post(route('portal.company.store'), ['company_id' => $this->otherCompany->id])
            ->assertRedirect(route('portal.home'));
        $this->assertSame($this->company->id, (int) session('company_id'));
        $this->assertSame($second->id, (int) session(PortalIdentity::SESSION_EMPLOYEE));
        $this->get(route('portal.perfil.personal', ['employee_id' => $first->id, 'company_id' => $this->company->id]))
            ->assertOk()
            ->assertSee('22222222J')
            ->assertDontSee('11111111H');

        auth()->logout();
        session()->flush();
        $this->post(route('portal.login.store'), [
            'username' => 'admin.dos',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('portal.company'));
        $this->assertAuthenticatedAs($admin);
        $this->get(route('portal.company'))
            ->assertOk()
            ->assertSee('Empresa A')
            ->assertSee('Empresa B')
            ->assertDontSee('11111111H')
            ->assertDontSee('22222222J');

        $this->assertSame(1, User::query()->count());
        $this->assertSame($admin->id, (int) $first->fresh()->user_id);
        $this->assertSame($admin->id, (int) $second->fresh()->user_id);
    }

    public function test_portal_only_account_with_files_in_two_companies_chooses_one_company(): void
    {
        $user = $this->makeUser('portal.dos', $this->portalRole, $this->company->id, 'clave-segura-1');
        $first = $this->makeEmployee('Ficha A Portal', $user->id);
        $first->dni = '44444444A';
        $first->save();
        $other = $this->makeEmployee('Ficha B Portal', $user->id, null, null, $this->otherCompany);
        $other->dni = '33333333P';
        $other->save();
        $archived = $this->makeEmployee('Ficha Archivada', $user->id, null, null, Company::create(['name' => 'Empresa C']));
        $archived->dni = '55555555C';
        $archived->delete();
        $endedCompany = Company::create(['name' => 'Empresa D']);
        $ended = $this->makeEmployee('Ficha Baja', $user->id, null, now()->subDay()->toDateString(), $endedCompany);
        $ended->dni = '66666666D';
        $ended->save();
        $foreign = Company::create(['name' => 'Empresa Ajena']);

        $this->post(route('portal.login.store'), [
            'username' => 'portal.dos',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('portal.company'));
        $this->assertAuthenticatedAs($user);

        $chooser = $this->get(route('portal.company'))->assertOk();
        $chooser->assertSee('Empresa A')->assertSee('Empresa B');
        $chooser->assertDontSee('Empresa C')->assertDontSee('Empresa D')->assertDontSee('Empresa Ajena');
        $chooser->assertDontSee('44444444A')->assertDontSee('33333333P')->assertDontSee('55555555C')->assertDontSee('66666666D');

        $this->from(route('portal.company'))
            ->post(route('portal.company.store'), ['company_id' => $foreign->id])
            ->assertRedirect(route('portal.company'))
            ->assertSessionHasErrors('company_id');
        $this->assertNull(session(PortalIdentity::SESSION_EMPLOYEE));
        $this->get(route('portal.perfil.personal', ['employee_id' => $other->id, 'company_id' => $this->otherCompany->id]))
            ->assertRedirect(route('portal.company'))
            ->assertDontSee('33333333P')
            ->assertDontSee('44444444A');

        $this->post(route('portal.company.store'), ['company_id' => $this->company->id])
            ->assertRedirect(route('portal.home'));
        $this->assertSame($this->company->id, (int) session('company_id'));
        $this->assertSame($first->id, (int) session(PortalIdentity::SESSION_EMPLOYEE));
        $this->get(route('portal.perfil'))
            ->assertOk()
            ->assertSee('Cambiar de empresa')
            ->assertSee('Empresa A')
            ->assertDontSee('Empresa B');
        $this->get(route('portal.perfil.personal', ['employee_id' => $other->id, 'company_id' => $this->otherCompany->id]))
            ->assertOk()
            ->assertSee('44444444A')
            ->assertDontSee('33333333P');
        $this->get(route('portal.perfil.laboral'))
            ->assertOk()
            ->assertSee('Empresa A')
            ->assertDontSee('Empresa B');

        $this->post(route('portal.company.store'), ['company_id' => $this->otherCompany->id])
            ->assertRedirect(route('portal.home'));
        $this->assertSame($this->otherCompany->id, (int) session('company_id'));
        $this->get(route('portal.perfil.personal'))
            ->assertOk()
            ->assertSee('33333333P')
            ->assertDontSee('44444444A');

        auth()->logout();
        session()->flush();
        $this->post('/login', [
            'username' => 'portal.dos',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('portal.company'));
        $this->get('/dashboard')->assertForbidden();
        $this->assertAuthenticatedAs($user);
        auth()->logout();
        session()->flush();

        $this->post(route('portal.login.store'), [
            'username' => 'portal.dos',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('portal.company'));
        $this->post(route('portal.company.store'), ['company_id' => $this->otherCompany->id]);
        $other->delete();
        $this->get(route('portal.perfil.personal'))
            ->assertOk()
            ->assertSee('44444444A')
            ->assertDontSee('33333333P');
        $this->assertSame($first->id, (int) session(PortalIdentity::SESSION_EMPLOYEE));
        $this->get(route('portal.perfil'))->assertDontSee('Cambiar de empresa');
    }

    public function test_duplicate_in_one_company_still_allows_the_other_company(): void
    {
        $user = $this->makeUser('mixta', $this->portalRole, $this->company->id);
        $this->makeEmployee('Ficha Uno', $user->id);
        $this->makeEmployee('Ficha Dos', $user->id);
        $valid = $this->makeEmployee('Ficha Valida', $user->id, null, null, $this->otherCompany);
        $valid->dni = '77777777G';
        $valid->save();

        $this->post(route('portal.login.store'), [
            'username' => 'mixta',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('portal.home'));
        $this->assertAuthenticatedAs($user);
        $this->get(route('portal.perfil.personal'))
            ->assertOk()
            ->assertSee('77777777G')
            ->assertDontSee('Ficha Uno')
            ->assertDontSee('Ficha Dos');
        $this->from(route('portal.perfil'))
            ->post(route('portal.company.store'), ['company_id' => $this->company->id])
            ->assertRedirect(route('portal.perfil'))
            ->assertSessionHasErrors('company_id');
        $this->assertSame($valid->id, (int) session(PortalIdentity::SESSION_EMPLOYEE));
    }

    public function test_invitations_link_files_of_other_companies_without_new_accounts(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin.invita', $this->adminRole, $this->company->id);

        $boss = $this->makeUser('jefa.dos', $this->adminRole, $this->otherCompany->id);
        $this->makeEmployee('Jefa Empresa B', $boss->id, 'jefa.dos@ejemplo.test', null, $this->otherCompany);
        $bossInA = $this->makeEmployee('Jefa Empresa A', $boss->id, 'jefa.dos@ejemplo.test');

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $bossInA))
            ->assertRedirect(route('employees.show', $bossInA))
            ->assertSessionHas('status');
        $this->assertSame($boss->id, (int) $bossInA->fresh()->user_id);
        $this->assertSame($this->adminRole->id, (int) $boss->fresh()->role_id);

        $pending = User::create([
            'company_id' => $this->otherCompany->id,
            'username' => 'pendiente.dos',
            'name' => 'Pendiente',
            'email' => 'pendiente@ejemplo.test',
            'password' => 'clave-temporal-1',
            'role_id' => $this->portalRole->id,
            'is_active' => true,
            'must_change_password' => true,
            'activated_at' => null,
        ]);
        $this->makeEmployee('Pendiente B', $pending->id, 'pendiente@ejemplo.test', null, $this->otherCompany);
        $pendingInA = $this->makeEmployee('Pendiente A', $pending->id, 'pendiente@ejemplo.test');
        $hash = $pending->fresh()->password;

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $pendingInA))
            ->assertSessionHasErrors('portal');

        $pending->refresh();
        $this->assertSame($this->otherCompany->id, (int) $pending->company_id);
        $this->assertSame($hash, $pending->password);
        $this->assertSame(0, DB::table('portal_access_tokens')->where('user_id', $pending->id)->count());
        Mail::assertNothingSent();
        $this->assertSame(3, User::query()->count());
    }

    public function test_invitation_refuses_a_second_file_of_the_same_company(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin.mismo', $this->adminRole, $this->company->id);
        $pending = User::create([
            'company_id' => $this->company->id,
            'username' => 'pendiente.mismo',
            'name' => 'Pendiente',
            'email' => 'pendiente.mismo@ejemplo.test',
            'password' => 'clave-temporal-1',
            'role_id' => $this->portalRole->id,
            'is_active' => true,
            'must_change_password' => true,
            'activated_at' => null,
        ]);
        $archived = $this->makeEmployee('Antigua Mismo', $pending->id);
        $archived->delete();
        $current = $this->makeEmployee('Actual Mismo', $pending->id, 'pendiente.mismo@ejemplo.test');

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $current))
            ->assertSessionHasErrors(['portal' => 'Ese usuario ya está vinculado a otra ficha de esta empresa. No se ha modificado el vínculo.']);
        Mail::assertNothingSent();
        $this->assertSame(2, User::query()->count());
    }

    public function test_linked_admin_keeps_the_same_account_and_opens_only_her_portal_data(): void
    {
        $admin = $this->makeUser('jefa', $this->adminRole, $this->company->id, 'clave-segura-1');
        $employee = $this->makeEmployee('Jefa Ficha', $admin->id, 'jefa@ejemplo.test');
        $employee->gross_salary = 2200;
        $employee->stores()->attach($this->store->id);
        $employee->save();
        $stranger = $this->makeEmployee('Sara Ajena', null, null, null, $this->otherCompany);
        $stranger->dni = '12345678Z';
        $stranger->gross_salary = 2500;
        $stranger->save();

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $employee))
            ->assertRedirect(route('employees.show', $employee))
            ->assertSessionHas('status');

        $admin->refresh();
        $this->assertSame($this->adminRole->id, (int) $admin->role_id);
        $this->assertTrue(Hash::check('clave-segura-1', $admin->password));
        $this->assertSame(1, User::query()->count());
        $this->assertFalse($admin->must_change_password);

        auth()->logout();
        $this->post('/login', [
            'username' => 'jefa',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('dashboard'));

        auth()->logout();
        session()->flush();
        $this->post(route('portal.login.store'), [
            'username' => 'jefa',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('portal.home'));
        $this->assertNull(session('company_id'));

        $this->withSession(['company_id' => $this->otherCompany->id])
            ->get(route('portal.perfil', ['employee_id' => $stranger->id]))
            ->assertOk()
            ->assertSee('Jefa Ficha')
            ->assertSee('Empresa A')
            ->assertDontSee('Sara Ajena')
            ->assertDontSee('12345678Z')
            ->assertDontSee('2500')
            ->assertDontSee('2200')
            ->assertDontSee('Empresa B');
        $this->withSession(['company_id' => $this->otherCompany->id])
            ->get(route('portal.perfil.laboral'))
            ->assertOk()
            ->assertSee('Luz del Tajo')
            ->assertDontSee('Sara Ajena');
        $this->assertSame($this->otherCompany->id, session('company_id'));
    }

    public function test_manager_uses_web_and_portal_without_switching_the_active_company(): void
    {
        $manager = $this->makeUser('encargada', $this->managerRole, $this->company->id, 'clave-segura-1');
        $manager->store_id = $this->store->id;
        $manager->save();
        $employee = $this->makeEmployee('Encargada Ficha', $manager->id);
        $employee->stores()->attach($this->store->id);
        DB::table('company_user')->insert([
            'user_id' => $manager->id,
            'company_id' => $this->otherCompany->id,
            'role_id' => $this->managerRole->id,
            'store_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($manager)->withSession(['company_id' => $this->otherCompany->id])
            ->get(route('portal.horarios', ['vista' => 'equipo', 'establecimiento' => $this->otherStore->id]))
            ->assertOk()
            ->assertDontSee('Encargada Ficha')
            ->assertSee('Luz del Tajo')
            ->assertDontSee('Tienda ajena')
            ->assertDontSee('Otra empresa')
            ->assertSee('Sin turno');
        $this->assertSame($this->otherCompany->id, session('company_id'));

        auth()->logout();
        $this->post('/login', [
            'username' => 'encargada',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('dashboard'));
    }

    public function test_account_without_employee_record_cannot_open_the_portal(): void
    {
        $admin = $this->makeUser('sinficha', $this->adminRole, $this->company->id, 'clave-segura-1');

        $this->post(route('portal.login.store'), [
            'username' => 'sinficha',
            'password' => 'clave-segura-1',
        ])->assertSessionHasErrors('username');
        $this->assertGuest();

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->get(route('portal.horarios'))
            ->assertForbidden();
        $this->assertAuthenticatedAs($admin);

        auth()->logout();
        $this->post('/login', [
            'username' => 'sinficha',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('dashboard'));
    }

    public function test_multi_company_user_only_sees_the_authorized_employee_record(): void
    {
        $manager = $this->makeUser('multiempresa', $this->managerRole, $this->company->id, 'clave-segura-1');
        $foreign = $this->makeEmployee('Ficha Ajena', $manager->id, null, null, $this->otherCompany);

        $this->post(route('portal.login.store'), [
            'username' => 'multiempresa',
            'password' => 'clave-segura-1',
        ])->assertSessionHasErrors('username');
        $this->assertGuest();
        $this->assertSame($manager->id, (int) $foreign->fresh()->user_id);

        DB::table('company_user')->insert([
            'user_id' => $manager->id,
            'company_id' => $this->otherCompany->id,
            'role_id' => $this->managerRole->id,
            'store_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $foreign->stores()->attach(Store::query()->where('company_id', $this->otherCompany->id)->value('id'));

        $this->post(route('portal.login.store'), [
            'username' => 'multiempresa',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('portal.home'));

        $this->withSession(['company_id' => $this->company->id])
            ->get(route('portal.perfil'))
            ->assertOk()
            ->assertSee('Ficha Ajena')
            ->assertSee('Empresa B')
            ->assertDontSee('Empresa A')
            ->assertDontSee('Luz del Tajo');
        $this->get(route('portal.perfil.laboral'))
            ->assertOk()
            ->assertSee('Otra empresa')
            ->assertDontSee('Luz del Tajo');
        $this->assertSame($this->company->id, session('company_id'));
    }

    public function test_archiving_a_ficha_does_not_disable_an_account_authorized_elsewhere(): void
    {
        $admin = $this->makeUser('archivo', $this->adminRole, $this->company->id, 'clave-segura-1');
        $adminEmployee = $this->makeEmployee('Admin Ficha', $admin->id);
        $admin->is_active = false;
        $admin->save();

        $this->actingAs($this->makeUser('gestora', $this->adminRole, $this->company->id))
            ->withSession(['company_id' => $this->company->id])
            ->delete(route('employees.destroy', $adminEmployee))
            ->assertRedirect(route('employees.index'));

        $this->assertTrue($adminEmployee->fresh()->trashed());
        $this->assertFalse($admin->fresh()->is_active);

        $this->actingAs($this->makeUser('gestora2', $this->adminRole, $this->company->id))
            ->withSession(['company_id' => $this->company->id])
            ->post(route('employees.restore', $adminEmployee->id))
            ->assertRedirect();
        $this->assertFalse($admin->fresh()->is_active);

        $portal = $this->makeUser('portal.baja', $this->portalRole, $this->company->id, 'clave-segura-1');
        $portalEmployee = $this->makeEmployee('Portal Baja', $portal->id);
        $this->actingAs($admin->fresh()->forceFill(['is_active' => true]))
            ->withSession(['company_id' => $this->company->id])
            ->delete(route('employees.destroy', $portalEmployee));
        $this->assertFalse($portal->fresh()->is_active);

        $this->post(route('employees.restore', $portalEmployee->id))->assertRedirect();
        $this->assertTrue($portal->fresh()->is_active);

        $manager = $this->makeUser('misma.tienda', $this->managerRole, $this->company->id, 'clave-segura-1');
        $manager->store_id = $this->store->id;
        $manager->save();
        $sameStore = $this->makeEmployee('Misma Tienda', $manager->id);
        $sameStore->stores()->attach($this->store->id);
        $this->delete(route('employees.destroy', $sameStore));
        $this->assertFalse($manager->fresh()->is_active);

        $otherStoreManager = $this->makeUser('otra.tienda', $this->managerRole, $this->company->id, 'clave-segura-1');
        $otherStoreManager->store_id = $this->otherStore->id;
        $otherStoreManager->save();
        $other = $this->makeEmployee('Otra Tienda', $otherStoreManager->id);
        $other->stores()->attach($this->store->id);
        $this->delete(route('employees.destroy', $other))
            ->assertSessionHas('success');
        $this->assertTrue($otherStoreManager->fresh()->is_active);
        $this->post(route('portal.login.store'), [
            'username' => 'otra.tienda',
            'password' => 'clave-segura-1',
        ])->assertSessionHasErrors('username');
    }

    public function test_permanent_delete_deactivates_only_the_exclusive_portal_account(): void
    {
        Schema::create('employee_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('file_path')->nullable();
            $table->timestamps();
        });
        Schema::create('payrolls', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('file_path')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $portal = $this->makeUser('borrar.portal', $this->portalRole, $this->company->id, 'clave-segura-1');
        $portalEmployee = $this->makeEmployee('Borrar Portal', $portal->id);
        $portalEmployee->delete();

        $admin = $this->makeUser('borrar.admin', $this->adminRole, $this->company->id, 'clave-segura-1');
        $adminEmployee = $this->makeEmployee('Borrar Admin', $admin->id);
        $adminEmployee->delete();

        $actor = $this->makeUser('quien.borra', $this->adminRole, $this->company->id);
        $usersBefore = User::query()->count();
        $this->actingAs($actor)->withSession(['company_id' => $this->company->id])
            ->delete(route('employees.force-destroy', $portalEmployee->id))
            ->assertRedirect();

        $this->assertNull(Employee::withTrashed()->find($portalEmployee->id));
        $portal->refresh();
        $this->assertFalse($portal->is_active);
        $this->assertSame($this->portalRole->id, (int) $portal->role_id);
        $this->assertTrue(Hash::check('clave-segura-1', $portal->password));

        $this->delete(route('employees.force-destroy', $adminEmployee->id))->assertRedirect();
        $admin->refresh();
        $this->assertTrue($admin->is_active);
        $this->assertSame($this->adminRole->id, (int) $admin->role_id);
        $this->assertTrue(Hash::check('clave-segura-1', $admin->password));
        $this->assertSame($usersBefore, User::query()->count());
    }

    public function test_end_date_closes_the_portal_and_leaves_the_web_account_active(): void
    {
        $admin = $this->makeUser('baja.admin', $this->adminRole, $this->company->id, 'clave-segura-1');
        $this->makeEmployee('Admin De Baja', $admin->id, null, now()->subDay()->toDateString());

        $this->post(route('portal.login.store'), [
            'username' => 'baja.admin',
            'password' => 'clave-segura-1',
        ])->assertSessionHasErrors('username');
        $this->assertTrue($admin->fresh()->is_active);

        $this->post('/login', [
            'username' => 'baja.admin',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('dashboard'));
    }

    public function test_super_admin_sees_only_her_linked_record_without_changing_company(): void
    {
        $role = Role::create([
            'key' => 'super_admin',
            'name' => 'Super',
            'level' => 0,
            'permissions' => [],
        ]);
        $super = $this->makeUser('super', $role, null, 'clave-segura-1');
        $employee = $this->makeEmployee('Super Ficha', $super->id);
        $employee->stores()->attach($this->store->id);
        $this->makeEmployee('Ajena Super', null, null, null, $this->otherCompany);

        $this->actingAs($super)->withSession(['company_id' => $this->otherCompany->id])
            ->get(route('portal.perfil', ['employee_id' => 999]))
            ->assertOk()
            ->assertSee('Super Ficha')
            ->assertSee('Empresa A')
            ->assertDontSee('Ajena Super')
            ->assertDontSee('Empresa B');
        $this->withSession(['company_id' => $this->otherCompany->id])
            ->get(route('portal.perfil.laboral'))
            ->assertOk()
            ->assertSee('Luz del Tajo')
            ->assertDontSee('Ajena Super');
        $this->assertSame($this->otherCompany->id, session('company_id'));
    }

    public function test_password_recovery_updates_the_same_web_password(): void
    {
        Mail::fake();
        $manager = $this->makeUser('recupera.jefa', $this->managerRole, $this->company->id, 'clave-segura-1');
        $manager->email = 'jefa@ejemplo.test';
        $manager->save();
        $this->makeEmployee('Jefa Recupera', $manager->id, 'jefa@ejemplo.test');

        $this->post(route('portal.recovery.store'), ['email' => 'jefa@ejemplo.test'])
            ->assertSessionHas('status');

        $url = null;
        Mail::assertSent(PortalAccessLinkMail::class, function (PortalAccessLinkMail $mail) use (&$url) {
            $url = $mail->url;

            return str_contains($mail->url, '/mi/recuperar/');
        });

        $this->post($this->signedPath($url), [
            'password' => 'clave-nueva-8',
            'password_confirmation' => 'clave-nueva-8',
        ])->assertRedirect(route('portal.home'));
        $this->assertNull(session('company_id'));

        auth()->logout();
        $this->post('/login', [
            'username' => 'recupera.jefa',
            'password' => 'clave-segura-1',
        ])->assertSessionHasErrors('username');
        $this->post('/login', [
            'username' => 'recupera.jefa',
            'password' => 'clave-nueva-8',
        ])->assertRedirect(route('dashboard'));
    }

    public function test_terminal_stays_independent_from_the_portal_session(): void
    {
        $this->get(route('workforce.terminal'))->assertOk();
        $this->postJson('/api/workforce/devices/activate', [])->assertStatus(422);

        $user = $this->makeUser('terminal.portal', $this->portalRole, $this->company->id, 'clave-segura-1');
        $user->must_change_password = false;
        $user->save();
        $this->makeEmployee('Terminal Portal', $user->id);

        $this->actingAs($user)->get(route('workforce.terminal'))->assertOk();
        $this->actingAs($user)->get(route('workforce.schedules.index'))->assertForbidden();
        $this->actingAs($user)->get(route('workforce.time-control'))->assertForbidden();
    }

    public function test_password_recovery_link_is_single_use_and_does_not_reveal_unknown_emails(): void
    {
        Mail::fake();
        $user = $this->makeUser('recupera', $this->portalRole, $this->company->id);
        $user->email = 'ana@ejemplo.test';
        $user->must_change_password = false;
        $user->save();
        $this->makeEmployee('Ana Portal', $user->id, 'ana@ejemplo.test');

        $this->post(route('portal.recovery.store'), ['email' => 'nadie@ejemplo.test'])
            ->assertSessionHas('status');
        Mail::assertNothingSent();

        $this->post(route('portal.recovery.store'), ['email' => 'Ana@ejemplo.test'])
            ->assertSessionHas('status');

        $url = null;
        Mail::assertSent(PortalAccessLinkMail::class, function (PortalAccessLinkMail $mail) use (&$url) {
            $url = $mail->url;

            return str_contains($mail->url, '/mi/recuperar/');
        });

        $this->post($this->signedPath($url), [
            'password' => 'clave-nueva-8',
            'password_confirmation' => 'clave-nueva-8',
        ])->assertRedirect(route('portal.home'));

        $this->post($this->signedPath($url), [
            'password' => 'clave-nueva-9',
            'password_confirmation' => 'clave-nueva-9',
        ])->assertSessionHasErrors('token');
    }

    public function test_username_uses_first_name_and_first_surname_and_avoids_duplicates(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin.nombres', $this->adminRole, $this->company->id);
        $this->makeUser('elena.fernandez', $this->portalRole, $this->company->id);
        $employee = $this->makeEmployee('Elena Fernández Sánchez', null, 'elena@ejemplo.test');
        $employee->last_name = 'Fernández Sánchez';
        $employee->save();

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $employee))
            ->assertRedirect();

        $this->assertSame('elena.fernandez2', $employee->fresh()->user->username);
        Mail::assertSent(PortalAccessLinkMail::class, function (PortalAccessLinkMail $mail) {
            return $mail->username === 'elena.fernandez2'
                && ! str_contains($mail->url, 'clave')
                && ! str_contains($mail->render(), 'Contraseña:');
        });
    }

    public function test_pending_portal_account_cannot_login_until_activation_and_admins_can(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin.pendiente', $this->adminRole, $this->company->id);
        $admin->activated_at = null;
        $admin->save();
        $employee = $this->makeEmployee('Nora Pendiente', null, 'nora@ejemplo.test');

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $employee));

        $user = $employee->fresh()->user;
        $user->password = 'clave-segura-1';
        $user->save();

        auth()->logout();
        $this->post(route('portal.login.store'), [
            'username' => $user->username,
            'password' => 'clave-segura-1',
        ])->assertSessionHasErrors('username');
        $this->post('/login', [
            'username' => $user->username,
            'password' => 'clave-segura-1',
        ])->assertSessionHasErrors('username');

        $this->post('/login', [
            'username' => 'admin.pendiente',
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('dashboard'));
    }

    public function test_invitation_link_follows_the_configured_https_url_and_expires(): void
    {
        Mail::fake();
        config(['app.url' => 'https://workforce.ejemplo.test']);
        $admin = $this->makeUser('admin.https', $this->adminRole, $this->company->id);
        $employee = $this->makeEmployee('Lia Torres', null, 'lia@ejemplo.test');
        $url = null;

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $employee));

        Mail::assertSent(PortalAccessLinkMail::class, function (PortalAccessLinkMail $mail) use (&$url) {
            $url = $mail->url;

            return str_starts_with($mail->url, 'https://workforce.ejemplo.test/mi/invitacion/');
        });

        Carbon::setTestNow(now()->addHours(73));
        $this->post($this->signedPath($url), [
            'password' => 'clave-segura-1',
            'password_confirmation' => 'clave-segura-1',
        ])->assertForbidden();
        Carbon::setTestNow();
    }

    public function test_failed_mail_leaves_the_account_pending_and_resend_is_limited(): void
    {
        $admin = $this->makeUser('admin.correo', $this->adminRole, $this->company->id);
        $employee = $this->makeEmployee('Iris Molina', null, 'iris@ejemplo.test');
        RateLimiter::clear('portal-invite:'.$employee->id);

        Mail::shouldReceive('to')->once()->andReturn(new class
        {
            public function send($mail): void
            {
                throw new RuntimeException('smtp');
            }
        });

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->from(route('employees.show', $employee))
            ->post(route('employees.portal-access.store', $employee))
            ->assertSessionHasErrors('portal');

        $user = $employee->fresh()->user;
        $this->assertNotNull($user);
        $this->assertTrue($user->isPortalEmployee());
        $this->assertNull($user->activated_at);
        $this->post(route('portal.login.store'), [
            'username' => $user->username,
            'password' => 'clave-segura-1',
        ])->assertSessionHasErrors('username');

        Mail::fake();
        $this->actingAs($admin)->withSession(['company_id' => $this->company->id]);
        $this->post(route('employees.portal-access.store', $employee))->assertRedirect();
        $this->post(route('employees.portal-access.store', $employee))->assertRedirect();
        $this->post(route('employees.portal-access.store', $employee))
            ->assertSessionHasErrors('portal');
    }

    public function test_activated_account_is_not_reset_and_another_company_stays_closed(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin.activa', $this->adminRole, $this->company->id);
        $employee = $this->makeEmployee('Ana Portal', null, 'ana.activa@ejemplo.test');
        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $employee));
        $user = $employee->fresh()->user;
        $user->password = 'clave-segura-1';
        $user->must_change_password = false;
        $user->activated_at = now();
        $user->save();
        $hash = $user->password;

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $employee))
            ->assertRedirect()
            ->assertSessionHas('status');
        $this->assertSame($hash, $user->fresh()->password);

        $foreign = $this->makeEmployee('Ajena Cerrada', null, 'ajena@ejemplo.test', null, $this->otherCompany);
        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $foreign))
            ->assertNotFound();
        $this->assertNull($foreign->fresh()->user_id);
    }

    public function test_employee_form_cannot_assign_an_administrative_role(): void
    {
        $admin = $this->makeUser('admin.rol', $this->adminRole, $this->company->id);
        $super = Role::create([
            'key' => 'super_admin',
            'name' => 'Super',
            'level' => 0,
            'permissions' => [],
        ]);

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('employees.quick-user'), [
                'username' => 'elevada',
                'name' => 'Elevada',
                'email' => 'elevada@ejemplo.test',
                'password' => 'clave-segura-1',
                'role_id' => $super->id,
            ])->assertStatus(422);

        $this->assertNull(User::query()->where('username', 'elevada')->first());
    }

    public function test_guest_schedule_page_redirects_to_portal_login_without_cache(): void
    {
        $this->get(route('portal.horarios'))
            ->assertRedirect(route('portal.login'))
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_shell_cache_keeps_only_static_files(): void
    {
        $this->assertFalse(is_dir(public_path('mi')));
        $this->get('/mi')->assertRedirect(route('portal.login'));
        $this->get('/mi/css/portal.css')->assertOk();
        $this->get('/mi/sw.js')->assertOk()->assertHeader('Service-Worker-Allowed', '/mi/');

        $worker = file_get_contents(public_path('portal-assets/sw.js'));
        $manifest = json_decode(file_get_contents(public_path('portal-assets/manifest.webmanifest')), true);

        $this->assertStringContainsString('/mi/offline.html', $worker);
        $this->assertStringContainsString('/mi/css/portal.css', $worker);
        $this->assertStringNotContainsString("'/mi/horarios'", $worker);
        $this->assertStringNotContainsString("'/mi/horas'", $worker);
        $this->assertStringNotContainsString("'/mi/perfil'", $worker);
        $this->assertStringNotContainsString('indexedDB', $worker);
        $this->assertSame('/mi/', $manifest['scope']);
        $this->assertSame('/mi/horarios', $manifest['start_url']);
        $this->assertSame('portrait', $manifest['orientation']);
    }

    public function test_install_icons_are_the_opaque_workforce_logo_and_stay_separate(): void
    {
        $login = $this->get(route('portal.login'))->assertOk();
        $login->assertSee('<link rel="manifest" href="/mi/manifest.webmanifest" crossorigin="use-credentials">', false);
        $login->assertSee('<link rel="apple-touch-icon" href="/mi/icons/apple-touch-icon.png" sizes="180x180">', false);
        $this->assertSame(1, substr_count($login->getContent(), 'rel="manifest"'));

        foreach ([
            'resources/views/portal/layout.blade.php',
            'resources/views/portal/guest.blade.php',
            'public/portal-assets/offline.html',
        ] as $view) {
            $html = file_get_contents(base_path($view));
            $this->assertSame(1, substr_count($html, 'rel="manifest"'));
            $this->assertStringContainsString('href="/mi/manifest.webmanifest" crossorigin="use-credentials"', $html);
            $this->assertStringContainsString('href="/mi/icons/apple-touch-icon.png"', $html);
            $this->assertSame(1, substr_count($html, 'rel="apple-touch-icon"'));
        }

        $terminalHtml = file_get_contents(base_path('resources/views/workforce/terminal.blade.php'));
        $backofficeHtml = file_get_contents(base_path('resources/views/partials/web-icons.blade.php'));
        $this->assertStringNotContainsString('crossorigin="use-credentials"', $terminalHtml);
        $this->assertStringNotContainsString('/mi/manifest.webmanifest', $terminalHtml);
        $this->assertStringNotContainsString('crossorigin="use-credentials"', $backofficeHtml);
        $this->assertStringNotContainsString('/mi/manifest.webmanifest', $backofficeHtml);

        $served = $this->get('/mi/manifest.webmanifest')->assertOk();
        $served->assertHeader('Content-Type', 'application/manifest+json');
        $this->assertSame(
            public_path('portal-assets/manifest.webmanifest'),
            $served->baseResponse->getFile()->getPathname()
        );
        $manifest = json_decode(file_get_contents(public_path('portal-assets/manifest.webmanifest')), true);
        $this->assertSame('Fintrax Workforce', $manifest['name']);
        $this->assertSame('Workforce', $manifest['short_name']);
        $this->assertSame('/mi/horarios', $manifest['start_url']);
        $this->assertSame('/mi/', $manifest['scope']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame([
            ['/mi/icons/apple-touch-icon.png', '180x180', 'any'],
            ['/mi/icons/icon-192.png', '192x192', 'any'],
            ['/mi/icons/icon-512.png', '512x512', 'any'],
            ['/mi/icons/icon-maskable-512.png', '512x512', 'maskable'],
        ], array_map(
            fn (array $icon) => [$icon['src'], $icon['sizes'], $icon['purpose']],
            $manifest['icons']
        ));
        foreach ($manifest['icons'] as $icon) {
            $this->assertSame('image/png', $icon['type']);
            $this->assertStringStartsWith('/mi/', $icon['src']);
        }

        $files = [
            '/mi/icons/apple-touch-icon.png' => ['apple-touch-icon.png', 180, 180],
            '/mi/apple-touch-icon.png' => ['apple-touch-icon.png', 180, 180],
            '/mi/icons/icon-192.png' => ['icons/icon-192.png', 192, 192],
            '/mi/icons/icon-512.png' => ['icons/icon-512.png', 512, 512],
            '/mi/icons/icon-maskable-512.png' => ['icons/icon-maskable-512.png', 512, 512],
        ];
        foreach ($files as $url => [$relative, $width, $height]) {
            $response = $this->get($url)->assertOk();
            $response->assertHeader('Content-Type', 'image/png');
            $response->assertHeader('Cache-Control', 'max-age=86400, public');
            $path = public_path('portal-assets/'.$relative);
            $this->assertSame($path, $response->baseResponse->getFile()->getPathname());
            $this->assertSame([$width, $height, 2], $this->pngHeader($path));
        }

        $portalRgb = $this->pngPixel('portal-assets/icons/icon-192.png', 96, 96);
        $faviconRgb = $this->pngPixel('portal-assets/icons/favicon-32.png', 16, 16);
        $this->assertLessThan(40, $portalRgb['red']);
        $this->assertLessThan(40, $faviconRgb['red']);
        $this->assertGreaterThan(60, $portalRgb['blue']);
        $this->assertGreaterThan(60, $faviconRgb['blue']);
        $corner = $this->pngPixel('portal-assets/icons/icon-512.png', 0, 0);
        $this->assertSame([255, 255, 255], [$corner['red'], $corner['green'], $corner['blue']]);

        $this->assertNotSame(md5_file(public_path('apple-touch-icon.png')), md5_file(public_path('portal-assets/apple-touch-icon.png')));
        $this->assertNotSame(md5_file(public_path('workforce/apple-touch-icon.png')), md5_file(public_path('portal-assets/apple-touch-icon.png')));
        $this->assertNotSame(md5_file(public_path('icons/icon-192.png')), md5_file(public_path('portal-assets/icons/icon-192.png')));
        $this->assertNotSame(md5_file(public_path('workforce/icons/icon-192.png')), md5_file(public_path('portal-assets/icons/icon-192.png')));

        $terminal = json_decode(file_get_contents(public_path('workforce/manifest.webmanifest')), true);
        $backoffice = json_decode(file_get_contents(public_path('manifest.webmanifest')), true);
        $this->assertSame('/workforce/', $terminal['scope']);
        $this->assertStringStartsWith('/workforce/', $terminal['icons'][0]['src']);
        $this->assertSame('/', $backoffice['scope']);
        $this->assertStringStartsWith('/icons/', $backoffice['icons'][0]['src']);

        $worker = file_get_contents(public_path('portal-assets/sw.js'));
        $this->assertStringContainsString("const CACHE = 'fintrax-portal-shell-v31';", $worker);
        $this->assertStringContainsString("'/mi/icons/apple-touch-icon.png'", $worker);
        $this->assertStringContainsString("'/mi/apple-touch-icon.png'", $worker);
        $this->assertStringContainsString("'/mi/icons/icon-192.png'", $worker);
        $this->assertStringContainsString("'/mi/icons/icon-512.png'", $worker);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function pngHeader(string $path): array
    {
        $handle = fopen($path, 'rb');
        $this->assertSame("\x89PNG\r\n\x1a\n", fread($handle, 8));
        fread($handle, 8);
        $ihdr = fread($handle, 13);
        fclose($handle);

        return [
            unpack('N', substr($ihdr, 0, 4))[1],
            unpack('N', substr($ihdr, 4, 4))[1],
            ord($ihdr[9]),
        ];
    }

    /**
     * @return array{red: int, green: int, blue: int}
     */
    private function pngPixel(string $relative, int $x, int $y): array
    {
        $image = imagecreatefrompng(public_path($relative));
        $color = imagecolorsforindex($image, imagecolorat($image, $x, $y));

        return ['red' => $color['red'], 'green' => $color['green'], 'blue' => $color['blue']];
    }

    private function signedPath(string $url): string
    {
        return $url;
    }

    private function makeUser(string $username, Role $role, ?int $companyId = null, string $password = 'clave-segura-1'): User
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

    private function makeEmployee(string $name, ?int $userId = null, ?string $email = null, ?string $endDate = null, ?Company $company = null): Employee
    {
        $parts = preg_split('/\s+/', trim($name), 2) ?: [$name];

        return Employee::withoutGlobalScopes()->create([
            'company_id' => ($company ?? $this->company)->id,
            'full_name' => $name,
            'first_name' => $parts[0] ?? null,
            'last_name' => $parts[1] ?? null,
            'email' => $email,
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => now()->toDateString(),
            'end_date' => $endDate,
            'user_id' => $userId,
        ]);
    }

    private function schema(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id');
            $table->string('name');
            $table->string('slug')->unique();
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
        Schema::create('company_role_permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('role_id');
            $table->json('permissions')->nullable();
            $table->timestamps();
        });
        Schema::create('company_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id');
            $table->string('full_name');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('dni')->nullable();
            $table->string('position')->nullable();
            $table->decimal('hours', 8, 2)->nullable();
            $table->decimal('gross_salary', 10, 2)->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('employee_store', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id');
            $table->foreignId('store_id');
            $table->timestamps();
        });
        Schema::create('workforce_schedule_plans', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('store_id');
            $table->date('period_start');
            $table->date('period_end');
            $table->string('timezone')->default('Europe/Madrid');
            $table->timestamps();
        });
        Schema::create('workforce_schedule_plan_versions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('plan_id');
            $table->string('status', 32)->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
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
    }
}
