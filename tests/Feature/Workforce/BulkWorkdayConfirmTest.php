<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceLaborPeriod;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\BulkWorkdayConfirmService;
use App\Services\Workforce\LaborPeriodCloseService;
use App\Services\Workforce\MonthlyLaborBalanceService;
use App\Services\Workforce\WorkdayValidationAssembler;
use App\Services\Workforce\WorkdayValidationService;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\LaborPeriodStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class BulkWorkdayConfirmTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $store;

    private Employee $employeeA;

    private Employee $employeeB;

    private User $admin;

    private User $viewer;

    private WorkforceSchedulePlanVersion $planVersion;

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

        $adminRole = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $viewerRole = Role::create([
            'key' => 'viewer',
            'name' => 'Viewer',
            'level' => 10,
            'permissions' => ['hr.workforce_validations.view' => true],
        ]);
        $managerRole = Role::create([
            'key' => 'manager',
            'name' => 'Manager',
            'level' => 40,
            'permissions' => [
                'hr.workforce_validations.view' => true,
                'hr.workforce_validations.propose' => true,
                'hr.workforce_validations.reconcile' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Empresa Bulk']);
        $this->companyB = Company::create(['name' => 'Otra Corp']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda Bulk', 'slug' => 'bulk']);

        $this->employeeA = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Bulk',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $this->employeeB = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Bruno Bulk',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $this->employeeA->stores()->attach($this->store->id);
        $this->employeeB->stores()->attach($this->store->id);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin-bulk',
            'name' => 'Admin',
            'email' => 'admin-bulk@test.local',
            'password' => Hash::make('password'),
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        $this->viewer = User::create([
            'company_id' => $this->company->id,
            'username' => 'viewer-bulk',
            'name' => 'Viewer',
            'email' => 'viewer-bulk@test.local',
            'password' => Hash::make('password'),
            'role_id' => $viewerRole->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        User::create([
            'company_id' => $this->company->id,
            'username' => 'manager-bulk',
            'name' => 'Manager',
            'email' => 'manager-bulk@test.local',
            'password' => Hash::make('password'),
            'role_id' => $managerRole->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);

        $this->planVersion = $this->publishWeek();
    }

    public function test_bulk_review_categorizes_ready_manual_skip_and_done(): void
    {
        $this->addShift($this->employeeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $this->addShift($this->employeeA, '2026-11-04 09:00:00', '2026-11-04 17:00:00');
        $this->addShift($this->employeeB, '2026-11-03 09:00:00', '2026-11-03 17:00:00');

        $wd = $this->seedClosedWorkday($this->employeeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $svc = app(WorkdayValidationService::class);
        $shift = $this->shiftOn($this->employeeA, '2026-11-03');
        $validation = $svc->propose($this->admin, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employeeA->id,
            'work_date' => '2026-11-03',
            'workday_id' => $wd->id,
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'punched'],
            ],
            'confirmed_schedule_shift_ids' => [$shift->id],
        ]);
        $validation->status = ValidationStatus::NO_DISCREPANCY;
        $validation->save();

        // Bruno ya confirmado
        app(WorkdayValidationService::class)->confirmManualWithoutPunches($this->admin, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employeeB->id,
            'work_date' => '2026-11-03',
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'planned'],
            ],
            'confirmed_schedule_shift_ids' => [$this->shiftOn($this->employeeB, '2026-11-03')->id],
            'reason' => 'Confirmación previa',
        ]);

        $type = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'rest',
            'name' => 'Descanso',
            'is_absence_block' => true,
            'is_active' => true,
        ]);
        WorkforceScheduleAbsence::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $this->planVersion->id,
            'employee_id' => $this->employeeA->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-05',
            'ends_on' => '2026-11-05',
            'coverage_mode' => 'day',
            'approval_status' => 'approved',
        ]);

        $review = app(BulkWorkdayConfirmService::class)->review((int) $this->company->id, [
            ['store_id' => $this->store->id, 'employee_id' => $this->employeeA->id, 'work_date' => '2026-11-03'],
            ['store_id' => $this->store->id, 'employee_id' => $this->employeeA->id, 'work_date' => '2026-11-04'],
            ['store_id' => $this->store->id, 'employee_id' => $this->employeeB->id, 'work_date' => '2026-11-03'],
            ['store_id' => $this->store->id, 'employee_id' => $this->employeeA->id, 'work_date' => '2026-11-05'],
        ]);

        $this->assertGreaterThanOrEqual(1, $review['counts']['ready']);
        $this->assertGreaterThanOrEqual(1, $review['counts']['needs_manual']);
        $this->assertGreaterThanOrEqual(1, $review['counts']['done']);
        $this->assertGreaterThanOrEqual(1, $review['counts']['skip']);
        $this->assertStringContainsString('Ana', $review['needs_manual'][0]['employee_name'] ?? $review['ready'][0]['employee_name']);
        $this->assertStringNotContainsString('empleado #', mb_strtolower(json_encode($review)));
    }

    public function test_bulk_confirm_ready_and_manual_with_reason_audited(): void
    {
        $this->addShift($this->employeeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $this->addShift($this->employeeA, '2026-11-04 09:00:00', '2026-11-04 17:00:00');
        $wd = $this->seedClosedWorkday($this->employeeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $shift = $this->shiftOn($this->employeeA, '2026-11-03');
        $svc = app(WorkdayValidationService::class);
        $v = $svc->propose($this->admin, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employeeA->id,
            'work_date' => '2026-11-03',
            'workday_id' => $wd->id,
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'punched'],
            ],
            'confirmed_schedule_shift_ids' => [$shift->id],
        ]);
        $v->status = ValidationStatus::NO_DISCREPANCY;
        $v->save();

        $manager = User::where('username', 'manager-bulk')->first();
        $punchesBefore = WorkforcePunchEvent::count();

        $res = $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_ready' => [
                    [
                        'employee_id' => $this->employeeA->id,
                        'work_date' => '2026-11-03',
                        'lock_version' => $v->fresh()->lock_version,
                        'validation_id' => $v->id,
                    ],
                ],
                'items_manual' => [
                    [
                        'employee_id' => $this->employeeA->id,
                        'work_date' => '2026-11-04',
                        'include' => true,
                        'proposal_intervals' => [
                            ['start' => '2026-11-04 09:00:00', 'end' => '2026-11-04 17:00:00', 'source' => 'planned'],
                        ],
                        'confirmed_schedule_shift_ids' => [$this->shiftOn($this->employeeA, '2026-11-04')->id],
                    ],
                ],
                'manual_reason' => 'Olvido de fichaje en lote',
                'confirm_only_valid' => false,
            ])
            ->assertOk()
            ->json();

        $this->assertCount(2, $res['confirmed']);
        $this->assertSame($punchesBefore, WorkforcePunchEvent::count());

        $this->assertSame(
            ValidationStatus::RECONCILED,
            WorkforceWorkdayValidation::query()->whereDate('work_date', '2026-11-03')->value('status')
        );
        $this->assertSame(
            ValidationStatus::RECONCILED,
            WorkforceWorkdayValidation::query()->whereDate('work_date', '2026-11-04')->value('status')
        );

        $this->assertTrue(
            WorkforceAuditLog::query()->where('action', 'validation.reconciled')->exists()
            || WorkforceAuditLog::query()->where('action', 'validation.manual_confirmed_without_punches')->exists()
        );

        $daily = WorkforceDailyLaborResult::query()
            ->where('employee_id', $this->employeeA->id)
            ->whereDate('work_date', '2026-11-04')
            ->where('is_current', true)
            ->first();
        $this->assertNotNull($daily);
        $this->assertSame(DailyLaborResultStatus::READY, $daily->status);
    }

    public function test_bulk_manual_requires_reason_and_viewer_forbidden(): void
    {
        $this->addShift($this->employeeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $manager = User::where('username', 'manager-bulk')->first();

        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_manual' => [[
                    'employee_id' => $this->employeeA->id,
                    'work_date' => '2026-11-03',
                    'include' => true,
                    'proposal_intervals' => [
                        ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'planned'],
                    ],
                ]],
                'manual_reason' => 'abc',
            ])
            ->assertStatus(422);

        $this->actingAs($this->viewer)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_manual' => [[
                    'employee_id' => $this->employeeA->id,
                    'work_date' => '2026-11-03',
                    'include' => true,
                ]],
                'manual_reason' => 'Motivo válido largo',
            ])
            ->assertForbidden();
    }

    public function test_bulk_rejects_closed_period_and_already_reconciled(): void
    {
        $this->addShift($this->employeeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');
        app(WorkdayValidationService::class)->confirmManualWithoutPunches($this->admin, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employeeA->id,
            'work_date' => '2026-11-03',
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'planned'],
            ],
            'reason' => 'Primera confirmación',
        ]);

        $balance = app(MonthlyLaborBalanceService::class)->calculate($this->employeeA, '2026-11-01', $this->admin);
        $balance->update([
            'status' => MonthlyLaborBalanceStatus::READY_TO_CLOSE,
            'pending_days' => 0,
            'ambiguous_days' => 0,
            'review_reasons' => [],
        ]);
        $period = WorkforceLaborPeriod::query()->findOrFail($balance->labor_period_id);
        app(MonthlyLaborBalanceService::class)->refreshPeriodStatus($period);
        app(LaborPeriodCloseService::class)->close($period->fresh(), $this->admin);
        $this->assertSame(LaborPeriodStatus::CLOSED, $period->fresh()->status);

        $row = app(WorkdayValidationAssembler::class)->buildRow(
            (int) $this->company->id,
            (int) $this->store->id,
            $this->employeeA,
            '2026-11-03',
            null,
            WorkforceWorkdayValidation::query()->whereDate('work_date', '2026-11-03')->first(),
            $this->planVersion,
        );
        $this->assertSame('closed', $row['bulk_bucket']);

        $manager = User::where('username', 'manager-bulk')->first();
        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_manual' => [[
                    'employee_id' => $this->employeeA->id,
                    'work_date' => '2026-11-03',
                    'include' => true,
                    'proposal_intervals' => [
                        ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'planned'],
                    ],
                ]],
                'manual_reason' => 'Intento con período cerrado',
                'confirm_only_valid' => true,
            ])
            ->assertOk()
            ->assertJsonPath('confirmed', []);
    }

    public function test_bulk_confirm_only_valid_excludes_blocked_without_aborting_all(): void
    {
        $this->addShift($this->employeeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $this->addShift($this->employeeB, '2026-11-03 09:00:00', '2026-11-03 17:00:00');

        $manager = User::where('username', 'manager-bulk')->first();
        $res = $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_manual' => [
                    [
                        'employee_id' => $this->employeeA->id,
                        'work_date' => '2026-11-03',
                        'include' => true,
                        'proposal_intervals' => [
                            ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'planned'],
                        ],
                    ],
                    [
                        'employee_id' => $this->employeeB->id,
                        'work_date' => '2026-11-03',
                        'include' => false,
                    ],
                ],
                'manual_reason' => 'Solo Ana en el lote',
                'confirm_only_valid' => true,
            ])
            ->assertOk()
            ->json();

        $this->assertCount(1, $res['confirmed']);
        $this->assertSame(
            ValidationStatus::RECONCILED,
            WorkforceWorkdayValidation::query()
                ->where('employee_id', $this->employeeA->id)
                ->whereDate('work_date', '2026-11-03')
                ->value('status')
        );
        $this->assertNull(
            WorkforceWorkdayValidation::query()
                ->where('employee_id', $this->employeeB->id)
                ->whereDate('work_date', '2026-11-03')
                ->value('status')
        );
    }

    public function test_employees_month_view_lists_operational_days(): void
    {
        $this->addShift($this->employeeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $this->addShift($this->employeeA, '2026-11-10 09:00:00', '2026-11-10 17:00:00');

        $manager = User::where('username', 'manager-bulk')->first();
        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.time-control.employees', [
                'store_id' => $this->store->id,
                'employee_id' => $this->employeeA->id,
                'period' => 'month',
                'month' => '2026-11',
            ]))
            ->assertOk()
            ->assertSee('Mes pendiente')
            ->assertSee('Confirmar seleccionadas')
            ->assertSee('Ana Bulk')
            ->assertSee('data-bucket="needs_manual"', false);

        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.time-control.employees', [
                'store_id' => $this->store->id,
                'employee_id' => $this->employeeA->id,
                'week' => '2026-11-02',
            ]))
            ->assertOk()
            ->assertSee('Revisar mes');
    }

    public function test_jornada_index_exposes_selectable_checkboxes(): void
    {
        $this->addShift($this->employeeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $manager = User::where('username', 'manager-bulk')->first();

        $html = $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.validations.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-02',
                'day' => '2026-11-03',
            ]))
            ->assertOk()
            ->assertSee('data-bulk-review-url', false)
            ->assertSee('Confirmar seleccionadas')
            ->getContent();

        $this->assertStringContainsString('data-bucket="needs_manual"', $html);
        $this->assertStringContainsString('wv-bulk-modal', $html);
    }

    public function test_split_and_overnight_manual_bulk(): void
    {
        $shift = WorkforceScheduleShift::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $this->planVersion->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employeeA->id,
            'planned_break_minutes' => 0,
        ]);
        WorkforceScheduleShiftSlot::create([
            'schedule_shift_id' => $shift->id,
            'starts_at' => '2026-11-03 10:00:00',
            'ends_at' => '2026-11-03 14:00:00',
            'sort_order' => 0,
        ]);
        WorkforceScheduleShiftSlot::create([
            'schedule_shift_id' => $shift->id,
            'starts_at' => '2026-11-03 16:00:00',
            'ends_at' => '2026-11-03 20:00:00',
            'sort_order' => 1,
        ]);

        $night = $this->addShift($this->employeeA, '2026-11-04 22:00:00', '2026-11-05 06:00:00');

        $manager = User::where('username', 'manager-bulk')->first();
        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_manual' => [
                    [
                        'employee_id' => $this->employeeA->id,
                        'work_date' => '2026-11-03',
                        'include' => true,
                        'proposal_intervals' => [
                            ['start' => '2026-11-03 10:00:00', 'end' => '2026-11-03 14:00:00', 'source' => 'planned'],
                            ['start' => '2026-11-03 16:00:00', 'end' => '2026-11-03 20:00:00', 'source' => 'planned'],
                        ],
                        'confirmed_schedule_shift_ids' => [$shift->id],
                    ],
                    [
                        'employee_id' => $this->employeeA->id,
                        'work_date' => '2026-11-04',
                        'include' => true,
                        'proposal_intervals' => [
                            ['start' => '2026-11-04 22:00:00', 'end' => '2026-11-05 06:00:00', 'source' => 'planned'],
                        ],
                        'confirmed_schedule_shift_ids' => [$night->id],
                    ],
                ],
                'manual_reason' => 'Lote partido y nocturno',
            ])
            ->assertOk();

        $this->assertSame(8 * 3600, (int) WorkforceWorkdayValidation::query()->whereDate('work_date', '2026-11-03')->value('duration_seconds'));
        $this->assertSame(8 * 3600, (int) WorkforceWorkdayValidation::query()->whereDate('work_date', '2026-11-04')->value('duration_seconds'));
    }

    private function publishWeek(): WorkforceSchedulePlanVersion
    {
        $plan = WorkforceSchedulePlan::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'period_start' => '2026-11-02',
            'period_end' => '2026-11-30',
            'timezone' => 'Europe/Madrid',
        ]);

        return WorkforceSchedulePlanVersion::create([
            'plan_id' => $plan->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now(),
            'published_by' => $this->admin->id,
        ]);
    }

    private function addShift(Employee $employee, string $start, string $end): WorkforceScheduleShift
    {
        $shift = WorkforceScheduleShift::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $this->planVersion->id,
            'store_id' => $this->store->id,
            'employee_id' => $employee->id,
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

    private function shiftOn(Employee $employee, string $date): WorkforceScheduleShift
    {
        return WorkforceScheduleShift::query()
            ->where('plan_version_id', $this->planVersion->id)
            ->where('employee_id', $employee->id)
            ->whereHas('slots', fn ($q) => $q->whereDate('starts_at', $date))
            ->firstOrFail();
    }

    private function seedClosedWorkday(Employee $employee, string $in, string $out): WorkforceWorkday
    {
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => $in,
            'closed_at' => $out,
            'timezone' => 'Europe/Madrid',
        ]);
        foreach ([[PunchType::CLOCK_IN, $in], [PunchType::CLOCK_OUT, $out]] as [$type, $at]) {
            WorkforcePunchEvent::create([
                'uuid' => (string) Str::uuid(),
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'employee_id' => $employee->id,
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
