<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceWorkday;
use App\Support\Workforce\TimeControlNav;
use App\Workforce\CorrectionAction;
use App\Workforce\CorrectionStatus;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class TimeControlUnificationTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Store $store;

    private Employee $employee;

    private Role $adminRole;

    private Role $viewerPunches;

    private Role $viewerValidations;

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
        $this->viewerPunches = Role::create([
            'key' => 'viewer_punches',
            'name' => 'Solo fichajes',
            'level' => 10,
            'permissions' => ['hr.workforce_punches.view' => true],
        ]);
        $this->viewerValidations = Role::create([
            'key' => 'viewer_validations',
            'name' => 'Solo validación',
            'level' => 10,
            'permissions' => ['hr.workforce_validations.view' => true],
        ]);

        $this->company = Company::create(['name' => 'Empresa TC']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda TC', 'slug' => 'tc']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Empleado TC',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $this->employee->stores()->attach($this->store->id);
    }

    public function test_time_control_entry_defaults_to_validation_when_permitted(): void
    {
        $user = $this->makeUser($this->adminRole);

        $this->actingAs($user)
            ->get(route('workforce.time-control', ['store_id' => $this->store->id]))
            ->assertRedirect(route('workforce.validations.index', ['store_id' => $this->store->id]));
    }

    public function test_time_control_entry_falls_back_to_records_without_validation_permission(): void
    {
        $user = $this->makeUser($this->viewerPunches);

        $this->actingAs($user)
            ->get(route('workforce.time-control', ['store_id' => $this->store->id]))
            ->assertRedirect(route('workforce.workdays.index', ['store_id' => $this->store->id]));
    }

    public function test_tabs_respect_permissions_and_do_not_grant_correct_or_validate(): void
    {
        $user = $this->makeUser($this->viewerPunches);
        $tabs = TimeControlNav::mainTabsFor($user);
        $keys = array_column($tabs, 'key');

        $this->assertContains(TimeControlNav::TAB_RECORDS, $keys);
        $this->assertContains(TimeControlNav::TAB_INCIDENTS, $keys);
        $this->assertNotContains(TimeControlNav::TAB_VALIDATION, $keys);
        $this->assertFalse($user->hasPermission('hr.workforce_punches.correct'));
        $this->assertFalse($user->hasPermission('hr.workforce_validations.reconcile'));
    }

    public function test_legacy_routes_remain_compatible_and_show_control_horario_shell(): void
    {
        $user = $this->makeUser($this->adminRole);

        $this->actingAs($user)
            ->get(route('workforce.validations.index', ['store_id' => $this->store->id]))
            ->assertOk()
            ->assertSee('Control horario')
            ->assertSee('Validación')
            ->assertSee('Registros')
            ->assertSee('Incidencias');

        $this->actingAs($user)
            ->get(route('workforce.workdays.index'))
            ->assertOk()
            ->assertSee('Control horario')
            ->assertSee('Registros');

        $this->actingAs($user)
            ->get(route('workforce.corrections.index'))
            ->assertOk()
            ->assertSee('Control horario')
            ->assertSee('Incidencias');
    }

    public function test_tab_urls_preserve_store_and_employee_filters(): void
    {
        $url = TimeControlNav::urlForTab(TimeControlNav::TAB_RECORDS, [
            'store_id' => 7,
            'employee_id' => 3,
            'week' => '2026-11-03',
        ]);

        $this->assertStringContainsString('store_id=7', $url);
        $this->assertStringContainsString('employee_id=3', $url);
        $this->assertStringContainsString('date_from=2026-11-03', $url);
    }

    public function test_validation_to_correction_preserves_return_context_and_returns_after_approve(): void
    {
        $requester = $this->makeUser($this->adminRole, 'req@tc.test');
        $reviewer = $this->makeUser($this->adminRole, 'rev@tc.test');

        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = WorkforceWorkday::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'status' => WorkdayStatus::CLOSED,
            'timezone' => 'Europe/Madrid',
            'opened_at' => $opened,
            'closed_at' => $opened->addHours(8),
        ]);
        $this->makeEvent($workday, PunchType::CLOCK_IN, $opened);
        $eventOut = $this->makeEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));

        $week = '2026-11-03';
        $create = $this->actingAs($requester)->get(route('workforce.corrections.create', [
            'workday' => $workday->id,
            'return_to' => 'validation',
            'return_store_id' => $this->store->id,
            'return_week' => $week,
            'return_employee_id' => $this->employee->id,
            'return_workday_id' => $workday->id,
        ]));
        $create->assertOk()->assertSee('Volver a validación')->assertSee('Contexto conservado');

        $store = $this->actingAs($requester)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::AMEND,
            'punch_event_id' => $eventOut->id,
            'corrected_type' => PunchType::CLOCK_OUT,
            'corrected_at' => $opened->addHours(9)->format('Y-m-d\TH:i'),
            'reason' => 'Ajuste desde validación de jornada',
            'return_to' => 'validation',
            'return_store_id' => $this->store->id,
            'return_week' => $week,
            'return_employee_id' => $this->employee->id,
            'return_workday_id' => $workday->id,
        ]);
        $store->assertRedirect();
        $correction = WorkforcePunchCorrection::query()->latest('id')->first();
        $this->assertNotNull($correction);
        $this->assertSame(CorrectionStatus::PENDING, $correction->status);

        $show = $this->actingAs($reviewer)->get(route('workforce.corrections.show', $correction));
        $show->assertOk()->assertSee('Volver a validación');

        $approve = $this->actingAs($reviewer)->post(route('workforce.corrections.approve', $correction), [
            'resolution_notes' => 'OK',
        ]);
        $approve->assertRedirect(route('workforce.validations.index', [
            'store_id' => $this->store->id,
            'week' => $week,
            'employee_id' => $this->employee->id,
            'focus_workday' => $workday->id,
        ]));

        $this->assertSame(1, WorkforcePunchCorrection::query()->where('workday_id', $workday->id)->count());
    }

    public function test_validation_viewer_cannot_open_records_tab_content_via_permission(): void
    {
        $user = $this->makeUser($this->viewerValidations);

        $this->actingAs($user)
            ->get(route('workforce.workdays.index'))
            ->assertForbidden();

        $response = $this->actingAs($user)
            ->get(route('workforce.validations.index', ['store_id' => $this->store->id]));

        $response->assertOk()->assertSee('Validación');
        $this->assertStringNotContainsString(route('workforce.workdays.index'), $response->getContent());
    }

    private function makeUser(Role $role, string $email = 'admin-tc@test.com'): User
    {
        $user = User::create([
            'company_id' => $this->company->id,
            'username' => 'u_'.Str::lower(Str::random(8)),
            'name' => 'User TC',
            'email' => $email,
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $user->setRelation('role', $role);

        return $user;
    }

    private function makeEvent(WorkforceWorkday $workday, string $type, CarbonImmutable $at): WorkforcePunchEvent
    {
        return WorkforcePunchEvent::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $workday->company_id,
            'store_id' => $workday->store_id,
            'employee_id' => $workday->employee_id,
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
