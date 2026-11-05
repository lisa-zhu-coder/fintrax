<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceWorkday;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\WorkdayStatus;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class WorkdayAdminPanelTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $companyA;

    private Company $companyB;

    private Store $storeA;

    private Store $storeB;

    private Store $storeA2;

    private Employee $employeeA;

    private Employee $employeeB;

    private Role $adminRole;

    private Role $managerRole;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->createWorkforceSchema();

        $this->adminRole = Role::create([
            'key' => 'admin',
            'name' => 'Admin',
            'level' => 90,
            'permissions' => [],
        ]);
        $this->managerRole = Role::create([
            'key' => 'manager',
            'name' => 'Encargado',
            'level' => 40,
            'permissions' => [
                'hr.workforce_punches.view' => true,
            ],
        ]);

        $this->companyA = Company::create(['name' => 'Empresa A']);
        $this->companyB = Company::create(['name' => 'Empresa B']);

        $this->storeA = Store::create([
            'company_id' => $this->companyA->id,
            'name' => 'Tienda A1',
            'slug' => 'tienda-a1',
        ]);
        $this->storeA2 = Store::create([
            'company_id' => $this->companyA->id,
            'name' => 'Tienda A2',
            'slug' => 'tienda-a2',
        ]);
        $this->storeB = Store::create([
            'company_id' => $this->companyB->id,
            'name' => 'Tienda B1',
            'slug' => 'tienda-b1',
        ]);

        $this->employeeA = Employee::create([
            'company_id' => $this->companyA->id,
            'full_name' => 'Empleado A1',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $this->employeeA->stores()->attach($this->storeA->id);

        $employeeA2 = Employee::create([
            'company_id' => $this->companyA->id,
            'full_name' => 'Empleado A2',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $employeeA2->stores()->attach($this->storeA2->id);

        $this->employeeB = Employee::create([
            'company_id' => $this->companyB->id,
            'full_name' => 'Empleado B',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $this->employeeB->stores()->attach($this->storeB->id);

        $this->seedWorkday($this->companyA, $this->storeA, $this->employeeA, '2026-11-05 09:00:00');
        $this->seedWorkday($this->companyA, $this->storeA2, $employeeA2, '2026-11-04 09:00:00');
        $this->seedWorkday($this->companyB, $this->storeB, $this->employeeB, '2026-11-05 09:00:00');
    }

    public function test_guest_is_redirected_from_workdays_index(): void
    {
        $this->get(route('workforce.workdays.index'))->assertRedirect(route('login'));
    }

    public function test_admin_sees_only_current_company_workdays(): void
    {
        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);

        session(['company_id' => $this->companyA->id]);

        $response = $this->actingAs($admin)->get(route('workforce.workdays.index'));

        $response->assertOk();
        $response->assertSee('Empleado A1');
        $response->assertSee('Empleado A2');
        $response->assertDontSee('Empleado B');
        $response->assertSee('Fichajes y jornadas');
    }

    public function test_admin_store_filter_is_applied(): void
    {
        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $response = $this->actingAs($admin)->get(route('workforce.workdays.index', [
            'store_id' => $this->storeA->id,
        ]));

        $response->assertOk();
        $response->assertSee('Empleado A1');
        $response->assertDontSee('Empleado A2');
    }

    public function test_manager_is_restricted_to_assigned_store(): void
    {
        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);

        session(['company_id' => $this->companyA->id]);

        $response = $this->actingAs($manager)->get(route('workforce.workdays.index'));

        $response->assertOk();
        $response->assertSee('Tienda A1');
        $response->assertDontSee('Tienda A2');
    }

    public function test_workday_detail_is_read_only_and_authorized(): void
    {
        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $workday = WorkforceWorkday::query()
            ->where('store_id', $this->storeA->id)
            ->firstOrFail();

        $response = $this->actingAs($admin)->get(route('workforce.workdays.show', $workday));

        $response->assertOk();
        $response->assertSee('Historial de eventos (solo lectura)');
        $response->assertSee('Entrada');
        $response->assertSee('accepted');
    }

    public function test_manager_cannot_open_other_store_workday(): void
    {
        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);
        session(['company_id' => $this->companyA->id]);

        $other = WorkforceWorkday::query()
            ->where('store_id', $this->storeA2->id)
            ->firstOrFail();

        $this->actingAs($manager)
            ->get(route('workforce.workdays.show', $other))
            ->assertForbidden();
    }

    public function test_indicators_respect_company_and_store_scope(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-05 15:00:00', 'Europe/Madrid'));

        $opened = CarbonImmutable::parse('2026-11-05 08:00:00', 'Europe/Madrid');

        WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA->id,
            'employee_id' => $this->employeeA->id,
            'status' => WorkdayStatus::WORKING,
            'opened_at' => $opened,
            'closed_at' => null,
            'timezone' => 'Europe/Madrid',
        ]);

        $onBreak = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA2->id,
            'employee_id' => $this->employeeA->id,
            'status' => WorkdayStatus::ON_BREAK,
            'opened_at' => $opened,
            'closed_at' => null,
            'timezone' => 'Europe/Madrid',
        ]);

        WorkforcePunchEvent::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA2->id,
            'employee_id' => $this->employeeA->id,
            'workday_id' => $onBreak->id,
            'type' => PunchType::CLOCK_IN,
            'source' => 'offline',
            'sync_status' => PunchSyncStatus::PENDING_REVIEW,
            'idempotency_key' => (string) Str::uuid(),
            'origin_recorded_at' => $opened,
            'origin_timezone' => 'Europe/Madrid',
            'server_received_at' => $opened,
            'server_accepted_at' => null,
            'clock_anomaly' => false,
        ]);

        // Empresa B: no debe contaminar indicadores de A
        WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->companyB->id,
            'store_id' => $this->storeB->id,
            'employee_id' => $this->employeeB->id,
            'status' => WorkdayStatus::WORKING,
            'opened_at' => $opened,
            'closed_at' => null,
            'timezone' => 'Europe/Madrid',
        ]);

        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $response = $this->actingAs($admin)->get(route('workforce.workdays.index'));
        $response->assertOk();
        $response->assertSee('Trabajando ahora');
        $response->assertSee('En descanso');
        $response->assertSee('Jornadas completadas');
        $response->assertSee('Incidencias pendientes');
        $response->assertViewHas('indicators', function (array $indicators) {
            return $indicators['working_now'] === 1
                && $indicators['on_break'] === 1
                && $indicators['completed_today'] === 1 // seed storeA closed 2026-11-05
                && $indicators['pending_incidents'] === 1;
        });

        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);

        $managerResponse = $this->actingAs($manager)->get(route('workforce.workdays.index'));
        $managerResponse->assertOk();
        $managerResponse->assertViewHas('indicators', function (array $indicators) {
            // Solo tienda A1: working_now=1, on_break=0, completed_today=1, pending=0
            return $indicators['working_now'] === 1
                && $indicators['on_break'] === 0
                && $indicators['completed_today'] === 1
                && $indicators['pending_incidents'] === 0;
        });

        Carbon::setTestNow();
    }

    public function test_incomplete_break_is_visible_in_list_and_detail(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA->id,
            'employee_id' => $this->employeeA->id,
            'status' => WorkdayStatus::ON_BREAK,
            'opened_at' => $opened,
            'closed_at' => null,
            'timezone' => 'Europe/Madrid',
        ]);

        foreach ([
            [PunchType::CLOCK_IN, $opened],
            [PunchType::BREAK_START, $opened->addHours(2)],
        ] as [$type, $at]) {
            WorkforcePunchEvent::create([
                'uuid' => (string) Str::uuid(),
                'company_id' => $this->companyA->id,
                'store_id' => $this->storeA->id,
                'employee_id' => $this->employeeA->id,
                'workday_id' => $workday->id,
                'type' => $type,
                'source' => 'online',
                'sync_status' => PunchSyncStatus::ACCEPTED,
                'idempotency_key' => (string) Str::uuid(),
                'origin_recorded_at' => $at,
                'origin_timezone' => 'Europe/Madrid',
                'server_received_at' => $at,
                'server_accepted_at' => $at,
                'clock_anomaly' => false,
            ]);
        }

        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $list = $this->actingAs($admin)->get(route('workforce.workdays.index'));
        $list->assertOk();
        $list->assertSee('Descanso sin finalizar');
        $list->assertSee('provisional');
        $list->assertSee('Incidencia');

        $detail = $this->actingAs($admin)->get(route('workforce.workdays.show', $workday));
        $detail->assertOk();
        $detail->assertSee('Descanso sin finalizar');
        $detail->assertSee('Incidencias detectadas');
        $detail->assertSee('Inicio descanso');
        $detail->assertSee('Historial de eventos (solo lectura)');
        $detail->assertSee('Horas provisionales');
    }

    private function makeUser(int $companyId, int $roleId, ?int $storeId = null): User
    {
        return User::create([
            'company_id' => $companyId,
            'username' => 'user_'.Str::random(8),
            'name' => 'Tester',
            'email' => Str::random(8).'@example.test',
            'password' => Hash::make('password'),
            'role_id' => $roleId,
            'store_id' => $storeId,
            'is_active' => true,
        ]);
    }

    private function seedWorkday(Company $company, Store $store, Employee $employee, string $openedAt): void
    {
        $opened = CarbonImmutable::parse($openedAt, 'Europe/Madrid');
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'store_id' => $store->id,
            'employee_id' => $employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => $opened,
            'closed_at' => $opened->addHours(8),
            'timezone' => 'Europe/Madrid',
        ]);

        foreach ([
            [PunchType::CLOCK_IN, $opened],
            [PunchType::CLOCK_OUT, $opened->addHours(8)],
        ] as [$type, $at]) {
            WorkforcePunchEvent::create([
                'uuid' => (string) Str::uuid(),
                'company_id' => $company->id,
                'store_id' => $store->id,
                'employee_id' => $employee->id,
                'workday_id' => $workday->id,
                'type' => $type,
                'source' => 'online',
                'sync_status' => PunchSyncStatus::ACCEPTED,
                'idempotency_key' => (string) Str::uuid(),
                'origin_recorded_at' => $at,
                'origin_timezone' => 'Europe/Madrid',
                'server_received_at' => $at,
                'server_accepted_at' => $at,
                'clock_anomaly' => false,
            ]);
        }
    }
}
