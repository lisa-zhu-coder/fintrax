<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\CompanyRolePermission;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Services\Workforce\HourSettlementService;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\SchedulePublishService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class WorkforceRolePermissionFormTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $otherCompany;

    private Store $store;

    private Store $otherStore;

    private Employee $employee;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.timezone' => 'Europe/Madrid',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        date_default_timezone_set('Europe/Madrid');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->createWorkforceSchema();

        $this->adminRole = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $this->company = Company::create(['name' => 'Empresa Permisos']);
        $this->otherCompany = Company::create(['name' => 'Otra Empresa']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Centro', 'slug' => 'centro-perm']);
        $this->otherStore = Store::create(['company_id' => $this->otherCompany->id, 'name' => 'Ajena', 'slug' => 'ajena-perm']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $this->employee->stores()->attach($this->store->id);
    }

    public function test_settings_form_groups_workforce_and_hides_the_unused_portal(): void
    {
        $admin = $this->makeUser($this->adminRole, $this->company, $this->store);

        $html = $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->get(route('roles.edit', $this->adminRole))
            ->assertOk()
            ->assertSee('Workforce')
            ->assertSee('Horarios y turnos')
            ->assertSee('Control horario')
            ->assertSee('Bolsa de horas')
            ->assertSee('Terminal de fichaje')
            ->assertSee('Configuración laboral')
            ->assertSee('Consultar horarios')
            ->assertSee('Crear y modificar horarios')
            ->assertSee('Eliminar turnos y ausencias')
            ->assertSee('Publicar horarios')
            ->assertSee('Consultar fichajes')
            ->assertSee('Consultar jornadas')
            ->assertSee('Corregir incidencias')
            ->assertSee('Validar jornadas')
            ->assertSee('Conciliar y cerrar el mes')
            ->assertSee('Reabrir períodos')
            ->assertSee('Exportar registros horarios')
            ->assertSee('Consultar saldos')
            ->assertSee('Reconocer o rechazar horas')
            ->assertSee('Acreditar horas')
            ->assertSee('Reservar compensaciones')
            ->assertSee('Pagar horas adicionales')
            ->assertSee('Consultar y administrar tablets')
            ->assertSee('Gestionar puestos de planificación')
            ->assertDontSee('Portal empleado')
            ->assertDontSee('settings.workforce_devices.manage')
            ->assertDontSee('hr.workforce_portal.view')
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/name="permissions\[hr\.workforce_schedules\.view\]"[^>]*data-action="view"/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/name="permissions\[hr\.workforce_schedules\.publish\]"[^>]*data-action="publish"/',
            $html
        );
        $this->assertStringContainsString("cb.dataset.action === 'view'", $html);
    }

    public function test_form_save_keeps_hidden_keys_and_applies_only_to_the_current_company(): void
    {
        $role = Role::create([
            'key' => 'encargada',
            'name' => 'Encargada',
            'level' => 40,
            'permissions' => [
                'hr.employees.edit' => true,
                'hr.workforce_schedules.edit' => true,
                'hr.workforce_portal.view' => true,
                'settings.workforce_devices.manage' => true,
                'custom.legacy.flag' => true,
            ],
        ]);
        $admin = $this->makeUser($this->adminRole, $this->company, $this->store);
        $manager = $this->makeUser($role, $this->company, $this->store);
        $otherManager = $this->makeUser($role, $this->otherCompany, $this->otherStore);

        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->put(route('roles.update', $role), [
                'name' => 'Encargada',
                'description' => 'Planifica',
                'permissions' => [
                    'hr.employees.edit' => '1',
                    'hr.workforce_schedules.view' => '1',
                ],
            ])
            ->assertRedirect(route('roles.index'));

        $saved = CompanyRolePermission::query()
            ->where('company_id', $this->company->id)
            ->where('role_id', $role->id)
            ->first();
        $this->assertNotNull($saved);
        $this->assertTrue($saved->permissions['hr.workforce_schedules.view']);
        $this->assertFalse($saved->permissions['hr.workforce_schedules.edit']);
        $this->assertFalse($saved->permissions['hr.workforce_schedules.delete']);
        $this->assertFalse($saved->permissions['hr.workforce_schedules.publish']);
        $this->assertTrue($saved->permissions['hr.employees.edit']);
        $this->assertTrue($saved->permissions['hr.workforce_portal.view']);
        $this->assertTrue($saved->permissions['settings.workforce_devices.manage']);
        $this->assertTrue($saved->permissions['custom.legacy.flag']);
        $this->assertTrue($role->fresh()->permissions['hr.workforce_schedules.edit']);

        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.schedules.index', ['store_id' => $this->store->id]))
            ->assertOk()
            ->assertDontSee('Publicar horarios');

        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.schedules.shifts.store'), [])
            ->assertForbidden();

        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.schedules.delete-batch'), [])
            ->assertForbidden();

        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.schedules.publish'), [])
            ->assertForbidden();

        $this->actingAs($otherManager)->withSession(['company_id' => $this->otherCompany->id])
            ->post(route('workforce.schedules.shifts.store'), [])
            ->assertRedirect()
            ->assertSessionHasErrors();
    }

    public function test_edit_delete_and_publish_are_independent_and_scoped_to_the_store(): void
    {
        $editor = $this->makeUser(Role::create([
            'key' => 'editor_horario',
            'name' => 'Editor',
            'level' => 30,
            'permissions' => [
                'hr.workforce_schedules.view' => true,
                'hr.workforce_schedules.edit' => true,
            ],
        ]), $this->company, $this->store);

        $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.schedules.shifts.store'), [])
            ->assertRedirect()
            ->assertSessionHasErrors();
        $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.schedules.delete-batch'), [])
            ->assertForbidden();
        $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.schedules.publish'), [])
            ->assertForbidden();
        $this->actingAs($editor)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.schedules.index', ['store_id' => $this->store->id]))
            ->assertOk()
            ->assertSee('+ Añadir')
            ->assertDontSee('Publicar horarios');

        $publisher = $this->makeUser(Role::create([
            'key' => 'publicador',
            'name' => 'Publicador',
            'level' => 30,
            'permissions' => [
                'hr.workforce_schedules.view' => true,
                'hr.workforce_schedules.publish' => true,
            ],
        ]), $this->company, $this->store);
        $foreign = Store::create(['company_id' => $this->company->id, 'name' => 'Otra tienda', 'slug' => 'otra-perm']);

        $this->actingAs($publisher)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.schedules.shifts.store'), [])
            ->assertForbidden();
        $this->actingAs($publisher)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.schedules.publish-preview', [
                'store_id' => $this->store->id,
                'month' => '2026-11-01',
            ]))
            ->assertOk();
        $this->actingAs($publisher)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.schedules.publish-preview', [
                'store_id' => $foreign->id,
                'month' => '2026-11-01',
            ]))
            ->assertForbidden();

        $week = \Carbon\CarbonImmutable::parse('2026-11-16', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $editor)['draft'];
        try {
            app(SchedulePublishService::class)->publish($draft, $editor);
            $this->fail('La publicación sin permiso debía denegarse en el servicio.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_validation_does_not_open_devices_and_hour_bank_view_cannot_pay(): void
    {
        $validator = $this->makeUser(Role::create([
            'key' => 'validadora',
            'name' => 'Validadora',
            'level' => 30,
            'permissions' => [
                'hr.workforce_validations.view' => true,
                'hr.workforce_validations.propose' => true,
                'view' => true,
                'edit' => true,
            ],
        ]), $this->company, $this->store);

        $this->actingAs($validator)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.validations.confirm'), [])
            ->assertRedirect()
            ->assertSessionHasErrors();
        $this->actingAs($validator)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.admin.devices'))
            ->assertForbidden();
        $this->actingAs($validator)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.schedule-roles.index'))
            ->assertForbidden();

        $reader = $this->makeUser(Role::create([
            'key' => 'consulta_bolsa',
            'name' => 'Consulta bolsa',
            'level' => 20,
            'permissions' => [
                'hr.workforce_hour_bank.view' => true,
                'edit' => true,
                'view' => true,
            ],
        ]), $this->company, $this->store);

        $this->actingAs($reader)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.hour-bank.index', ['store_id' => $this->store->id]))
            ->assertOk();
        $this->actingAs($reader)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.hour-bank.pay', $this->employee), [])
            ->assertForbidden();

        try {
            app(HourSettlementService::class)->settle($reader, $this->employee, [
                'hourly_rate' => '10.00',
                'payment_method' => 'cash',
                'paid_on' => '2026-11-28',
                'idempotency_key' => 'test',
                'lock_version' => 1,
            ]);
            $this->fail('El pago sin permiso debía denegarse en el servicio.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $admin = $this->makeUser($this->adminRole, $this->company, $this->store);
        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.schedules.index', ['store_id' => $this->store->id]))
            ->assertOk()
            ->assertSee('Publicar horarios');
        $this->actingAs($admin)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.admin.devices'))
            ->assertOk();
    }

    private function makeUser(Role $role, Company $company, Store $store): User
    {
        $user = User::create([
            'company_id' => $company->id,
            'username' => 'u_'.Str::random(8),
            'name' => $role->name,
            'email' => Str::random(8).'@test.local',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'store_id' => $store->id,
            'is_active' => true,
        ]);
        $user->stores()->attach($store->id);

        return $user;
    }
}
