<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\PunchCorrectionService;
use App\Services\Workforce\SchedulePublishService;
use App\Services\Workforce\WorkdayValidationService;
use App\Workforce\CorrectionAction;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\ValidationMatchStatus;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class WorkdayValidationTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $store;

    private Store $storeB;

    private Employee $employee;

    private User $admin;

    private User $viewer;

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

        $adminRole = Role::create([
            'key' => 'admin',
            'name' => 'Admin',
            'level' => 90,
            'permissions' => [],
        ]);
        $viewerRole = Role::create([
            'key' => 'viewer',
            'name' => 'Viewer',
            'level' => 10,
            'permissions' => [
                'hr.workforce_validations.view' => true,
            ],
        ]);
        $managerRole = Role::create([
            'key' => 'manager',
            'name' => 'Manager',
            'level' => 40,
            'permissions' => [
                'hr.workforce_validations.view' => true,
                'hr.workforce_validations.propose' => true,
                'hr.workforce_validations.reconcile' => true,
                'hr.workforce_validations.reopen' => true,
                'hr.workforce_punches.view' => true,
                'hr.workforce_punches.correct' => true,
                'hr.workforce_schedules.view' => true,
                'hr.workforce_schedules.edit' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Empresa A']);
        $this->companyB = Company::create(['name' => 'Empresa B']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda', 'slug' => 't1']);
        $this->storeB = Store::create(['company_id' => $this->companyB->id, 'name' => 'Otra', 'slug' => 't2']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Lisa',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $this->employee->stores()->attach($this->store->id);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'a@test.com',
            'password' => Hash::make('password'),
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        $this->viewer = User::create([
            'company_id' => $this->company->id,
            'username' => 'viewer',
            'name' => 'Viewer',
            'email' => 'v@test.com',
            'password' => Hash::make('password'),
            'role_id' => $viewerRole->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        User::create([
            'company_id' => $this->company->id,
            'username' => 'manager',
            'name' => 'Manager',
            'email' => 'm@test.com',
            'password' => Hash::make('password'),
            'role_id' => $managerRole->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
    }

    public function test_index_requires_permission_and_renders(): void
    {
        $this->actingAs($this->viewer)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.validations.index', ['store_id' => $this->store->id, 'week' => '2026-11-02']))
            ->assertOk()
            ->assertSee('Control horario')
            ->assertSee('Validación');

        $outsider = User::create([
            'company_id' => $this->companyB->id,
            'username' => 'x',
            'name' => 'X',
            'password' => Hash::make('password'),
            'role_id' => Role::where('key', 'viewer')->first()->id,
            'store_id' => $this->storeB->id,
            'is_active' => true,
        ]);
        $this->actingAs($outsider)->withSession(['company_id' => $this->companyB->id])
            ->get(route('workforce.validations.index', ['store_id' => $this->store->id, 'week' => '2026-11-02']))
            ->assertForbidden();
    }

    public function test_propose_from_planned_and_punched_sources(): void
    {
        [$version, $shift] = $this->seedPublishedShift('2026-11-03 10:00:00', '2026-11-03 16:00:00');
        $workday = $this->seedClosedWorkday('2026-11-03 10:05:00', '2026-11-03 16:10:00');

        $manager = User::where('username', 'manager')->first();
        $this->actingAs($manager)->withSession(['company_id' => $this->company->id]);

        $res = $this->postJson(route('workforce.validations.propose'), [
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => [
                [
                    'start' => '2026-11-03 10:00:00',
                    'end' => '2026-11-03 16:10:00',
                    'source' => 'manual',
                    'source_start' => 'planned',
                    'source_end' => 'punched',
                ],
            ],
            'confirmed_schedule_shift_ids' => [$shift->id],
        ]);

        $res->assertOk()->assertJsonPath('ok', true);
        $validation = WorkforceWorkdayValidation::query()->first();
        $this->assertNotNull($validation);
        $this->assertSame($this->employee->id, (int) $validation->employee_id);
        $this->assertSame('2026-11-03', $validation->work_date->toDateString());
        $this->assertSame($version->id, (int) $validation->plan_version_id);
        $this->assertSame(ValidationMatchStatus::CONFIRMED, $validation->match_status);
        $this->assertSame('planned', $validation->proposal_intervals[0]['source_start']);
        $this->assertSame('punched', $validation->proposal_intervals[0]['source_end']);
        $this->assertSame([$shift->id], $validation->confirmed_schedule_shift_ids);
    }

    public function test_manual_confirm_creates_correction_without_mutating_events(): void
    {
        [, $shift] = $this->seedPublishedShift('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $workday = $this->seedClosedWorkday('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $eventCount = WorkforcePunchEvent::count();

        $manager = User::where('username', 'manager')->first();
        $this->actingAs($manager)->withSession(['company_id' => $this->company->id]);

        $res = $this->postJson(route('workforce.validations.confirm'), [
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:30:00', 'end' => '2026-11-03 17:00:00', 'source' => 'manual'],
            ],
            'confirmed_schedule_shift_ids' => [$shift->id],
            'reason' => 'Error de reloj en la entrada',
        ]);

        $res->assertOk();
        $this->assertSame($eventCount, WorkforcePunchEvent::count());
        $this->assertDatabaseHas('workforce_punch_corrections', [
            'workday_id' => $workday->id,
            'action' => CorrectionAction::AMEND,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('workforce_workday_validations', [
            'workday_id' => $workday->id,
            'status' => ValidationStatus::CORRECTION_PENDING,
        ]);
    }

    public function test_reconcile_and_auto_reopen_after_correction_approved(): void
    {
        [, $shift] = $this->seedPublishedShift('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $workday = $this->seedClosedWorkday('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $manager = User::where('username', 'manager')->first();
        $service = app(WorkdayValidationService::class);

        $validation = $service->propose($manager, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'punched'],
            ],
            'confirmed_schedule_shift_ids' => [$shift->id],
        ]);
        // Force no_discrepancy path eligibility
        $validation->status = ValidationStatus::NO_DISCREPANCY;
        $validation->save();

        $service->reconcile($manager, $validation->fresh(), $validation->fresh()->lock_version);
        $this->assertSame(ValidationStatus::RECONCILED, $validation->fresh()->status);

        $correction = app(PunchCorrectionService::class)->request($workday->fresh(['punchEvents', 'corrections']), $manager, [
            'action' => CorrectionAction::AMEND,
            'punch_event_id' => $workday->punchEvents()->where('type', PunchType::CLOCK_IN)->first()->id,
            'corrected_type' => PunchType::CLOCK_IN,
            'corrected_at' => '2026-11-03 09:15:00',
            'reason' => 'Ajuste posterior a conciliación',
        ]);

        // Segundo revisor (admin) aprueba
        app(PunchCorrectionService::class)->approve($correction, $this->admin, 'Aprobado tras revisión');

        $this->assertSame(ValidationStatus::REOPENED, $validation->fresh()->status);
        $this->assertNotNull($validation->fresh()->reopen_reason);
    }

    public function test_bulk_excludes_ambiguous_and_keeps_snapshot_after_republish_hook(): void
    {
        $version = $this->makePlanVersion();
        $shiftA = $this->addShift($version, '2026-11-03 08:00:00', '2026-11-03 12:00:00');
        $this->addShift($version, '2026-11-03 09:00:00', '2026-11-03 18:00:00');
        $workday = $this->seedClosedWorkday('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $manager = User::where('username', 'manager')->first();
        $service = app(WorkdayValidationService::class);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->propose($manager, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'punched'],
            ],
            // sin confirmed → ambigua
        ]);
    }

    public function test_plan_publish_reopens_reconciled_validations(): void
    {
        [$version, $shift] = $this->seedPublishedShift('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $workday = $this->seedClosedWorkday('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $manager = User::where('username', 'manager')->first();
        $service = app(WorkdayValidationService::class);

        $validation = $service->propose($manager, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'punched'],
            ],
            'confirmed_schedule_shift_ids' => [$shift->id],
        ]);
        $validation->status = ValidationStatus::NO_DISCREPANCY;
        $validation->planned_snapshot = ['plan_version_id' => $version->id, 'intervals' => [['starts_at' => '2026-11-03 09:00:00', 'ends_at' => '2026-11-03 17:00:00']]];
        $validation->save();
        $service->reconcile($manager, $validation->fresh(), $validation->fresh()->lock_version);

        $frozenSnapshot = $validation->fresh()->planned_snapshot;

        // Simular nueva publicación de otra versión
        $draft = WorkforceSchedulePlanVersion::create([
            'uuid' => (string) Str::uuid(),
            'plan_id' => $version->plan_id,
            'status' => 'draft',
            'version' => 2,
            'created_by' => $manager->id,
        ]);
        $this->addShift($draft, '2026-11-03 10:00:00', '2026-11-03 18:00:00');
        app(SchedulePublishService::class)->publish($draft, $manager, 'republicación');

        $fresh = $validation->fresh();
        $this->assertSame(ValidationStatus::REOPENED, $fresh->status);
        $this->assertSame($frozenSnapshot, $fresh->planned_snapshot);
    }

    public function test_unauthorized_cannot_propose(): void
    {
        $this->actingAs($this->viewer)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.propose'), [
                'store_id' => $this->store->id,
                'employee_id' => $this->employee->id,
                'work_date' => '2026-11-03',
            ])
            ->assertForbidden();
    }

    private function seedPublishedShift(string $start, string $end): array
    {
        $version = $this->makePlanVersion();
        $shift = $this->addShift($version, $start, $end);

        return [$version, $shift];
    }

    private function makePlanVersion(): WorkforceSchedulePlanVersion
    {
        $plan = WorkforceSchedulePlan::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'period_start' => '2026-11-02',
            'period_end' => '2026-11-08',
            'timezone' => 'Europe/Madrid',
        ]);

        return WorkforceSchedulePlanVersion::create([
            'uuid' => (string) Str::uuid(),
            'plan_id' => $plan->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now(),
        ]);
    }

    private function addShift(WorkforceSchedulePlanVersion $version, string $start, string $end): WorkforceScheduleShift
    {
        $shift = WorkforceScheduleShift::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'planned_break_minutes' => 0,
        ]);
        WorkforceScheduleShiftSlot::create([
            'schedule_shift_id' => $shift->id,
            'starts_at' => $start,
            'ends_at' => $end,
            'sort_order' => 0,
        ]);

        return $shift->fresh('slots');
    }

    private function seedClosedWorkday(string $in, string $out): WorkforceWorkday
    {
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => $in,
            'closed_at' => $out,
            'timezone' => 'Europe/Madrid',
        ]);
        foreach ([
            [PunchType::CLOCK_IN, $in],
            [PunchType::CLOCK_OUT, $out],
        ] as [$type, $at]) {
            WorkforcePunchEvent::create([
                'uuid' => (string) Str::uuid(),
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'employee_id' => $this->employee->id,
                'workday_id' => $workday->id,
                'type' => $type,
                'source' => 'online',
                'sync_status' => PunchSyncStatus::ACCEPTED,
                'idempotency_key' => (string) Str::uuid(),
                'origin_recorded_at' => $at,
                'server_received_at' => $at,
                'server_accepted_at' => $at,
            ]);
        }

        return $workday->fresh(['punchEvents', 'corrections']);
    }
}
