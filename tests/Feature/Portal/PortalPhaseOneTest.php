<?php

namespace Tests\Feature\Portal;

use App\Mail\PortalAccessLinkMail;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Portal\EmployeeUserLinkCheck;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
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

    public function test_duplicate_user_links_block_the_unique_index_without_changing_rows(): void
    {
        $user = $this->makeUser('compartido', $this->portalRole);
        $first = $this->makeEmployee('Una', $user->id);
        $second = $this->makeEmployee('Otra', $user->id);
        $second->delete();

        $groups = EmployeeUserLinkCheck::duplicateGroups();
        $this->assertCount(1, $groups);
        $this->assertSame([$first->id, $second->id], $groups[0]['employee_ids']);

        try {
            EmployeeUserLinkCheck::addUniqueIndex();
            $this->fail('El índice no debía crearse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No se ha modificado ningún dato', $e->getMessage());
        }

        $this->assertFalse(EmployeeUserLinkCheck::uniqueIndexExists());
        $this->assertSame($user->id, (int) DB::table('employees')->where('id', $first->id)->value('user_id'));
        $this->assertSame($user->id, (int) DB::table('employees')->where('id', $second->id)->value('user_id'));
    }

    public function test_unique_index_is_added_when_there_are_no_duplicates(): void
    {
        $this->makeEmployee('Sin usuario');
        $this->makeEmployee('Otra sin usuario');
        $this->assertSame([], EmployeeUserLinkCheck::duplicateGroups());

        EmployeeUserLinkCheck::addUniqueIndex();
        $this->assertTrue(EmployeeUserLinkCheck::uniqueIndexExists());

        $user = $this->makeUser('unica', $this->portalRole);
        $this->makeEmployee('Vinculada', $user->id);
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->makeEmployee('Repetida', $user->id);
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

        $this->post($target, [
            'password' => 'clave-segura-1',
            'password_confirmation' => 'clave-segura-1',
        ])->assertRedirect(route('portal.home'));

        $this->post($target, [
            'password' => 'clave-segura-2',
            'password_confirmation' => 'clave-segura-2',
        ])->assertSessionHasErrors('token');

        $this->assertFalse($user->fresh()->must_change_password);
    }

    public function test_temporary_password_must_be_changed_before_opening_the_portal(): void
    {
        $admin = $this->makeUser('admin2', $this->adminRole, $this->company->id);
        $employee = $this->makeEmployee('Bea Torres');
        $employee->gross_salary = 1800;
        $employee->save();

        $response = $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->post(route('employees.portal-access.store', $employee));

        $response->assertSessionHas('portal_temporary_access');
        $access = $response->getSession()->get('portal_temporary_access');

        auth()->logout();
        $this->post(route('portal.login.store'), [
            'username' => $access['username'],
            'password' => '1234',
        ])->assertSessionHasErrors('username');

        $this->post(route('portal.login.store'), [
            'username' => $access['username'],
            'password' => $access['password'],
        ])->assertRedirect(route('portal.password.edit'));

        $this->get(route('portal.horarios'))->assertRedirect(route('portal.password.edit'));
        $this->post(route('portal.password.update'), [
            'current_password' => $access['password'],
            'password' => 'clave-segura-9',
            'password_confirmation' => 'clave-segura-9',
        ])->assertRedirect(route('portal.home'));

        $this->get(route('portal.perfil'))
            ->assertOk()
            ->assertSee('Bea Torres')
            ->assertSee('Empresa A')
            ->assertDontSee('1800')
            ->assertHeader('Cache-Control', 'no-store, private');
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
            ->assertSee('Ausente')
            ->assertSee('Descanso');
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
        ])->assertSessionHasErrors('username');
        $this->assertSame(2, DB::table('employees')->where('user_id', $shared->id)->count());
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
            ->assertSee('Luz del Tajo')
            ->assertDontSee('Sara Ajena')
            ->assertDontSee('12345678Z')
            ->assertDontSee('2500')
            ->assertDontSee('2200')
            ->assertDontSee('Empresa B');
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
            ->assertSee('Encargada Ficha')
            ->assertSee('Luz del Tajo')
            ->assertDontSee('Tienda ajena')
            ->assertDontSee('Otra empresa')
            ->assertSee('Ausente')
            ->assertSee('Descanso');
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
            ->assertSee('Otra empresa')
            ->assertDontSee('Empresa A')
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
            ->assertSee('Luz del Tajo')
            ->assertDontSee('Ajena Super')
            ->assertDontSee('Empresa B');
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

    public function test_guest_schedule_page_redirects_to_portal_login_without_cache(): void
    {
        $this->get(route('portal.horarios'))
            ->assertRedirect(route('portal.login'))
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_shell_cache_keeps_only_static_files(): void
    {
        $worker = file_get_contents(public_path('mi/sw.js'));
        $manifest = json_decode(file_get_contents(public_path('mi/manifest.webmanifest')), true);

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

    private function signedPath(string $url): string
    {
        $parts = parse_url($url);

        return $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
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
        ]);
    }

    private function makeEmployee(string $name, ?int $userId = null, ?string $email = null, ?string $endDate = null, ?Company $company = null): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'company_id' => ($company ?? $this->company)->id,
            'full_name' => $name,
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
