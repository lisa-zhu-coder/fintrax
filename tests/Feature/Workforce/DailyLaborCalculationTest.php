<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceLaborPolicy;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\ContractProfileService;
use App\Services\Workforce\DailyLaborCalculationService;
use App\Services\Workforce\WorkdayValidationService;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class DailyLaborCalculationTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $store;

    private Store $storeB;

    private Employee $employee;

    private User $admin;

    private User $viewer;

    private DailyLaborCalculationService $calculator;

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

        $this->company = Company::create(['name' => 'Empresa A']);
        $this->companyB = Company::create(['name' => 'Empresa B']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda', 'slug' => 't1']);
        $this->storeB = Store::create(['company_id' => $this->companyB->id, 'name' => 'Otra', 'slug' => 't2']);

        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana',
            'hours' => 36,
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

        $this->calculator = app(DailyLaborCalculationService::class);
    }

    public function test_continuous_workday_with_registered_break_default_policy(): void
    {
        $date = '2026-11-10';
        $this->publishPlan($date, [['2026-11-10 09:00:00', '2026-11-10 17:00:00']], 30);
        $workday = $this->workdayWithEvents($date, [
            [PunchType::CLOCK_IN, '09:00'],
            [PunchType::BREAK_START, '13:00'],
            [PunchType::BREAK_END, '13:30'],
            [PunchType::CLOCK_OUT, '17:00'],
        ]);
        $this->reconcileValidation($workday, $date);

        $result = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);

        $this->assertSame(8 * 3600, $result->elapsed_seconds);
        $this->assertSame(27000, $result->work_interval_seconds);
        $this->assertSame(30 * 60, $result->break_registered_seconds);
        $this->assertSame(30 * 60, $result->break_unclassified_seconds);
        $this->assertSame(0, $result->break_non_computable_seconds);
        // D1: no auto-deduct → computable incluye descanso sin clasificar.
        $this->assertSame(8 * 3600, $result->computable_seconds);
        $this->assertSame(27000, $result->planned_work_seconds);
        $this->assertSame(DailyLaborResultStatus::READY, $result->status);
    }

    public function test_split_shift_excludes_gap_from_work_intervals(): void
    {
        $date = '2026-11-11';
        $this->publishPlan($date, [
            ['2026-11-11 09:00:00', '2026-11-11 13:00:00'],
            ['2026-11-11 16:00:00', '2026-11-11 20:00:00'],
        ], 0);
        $workday = $this->workdayWithEvents($date, [
            [PunchType::CLOCK_IN, '09:00'],
            [PunchType::BREAK_START, '13:00'],
            [PunchType::BREAK_END, '16:00'],
            [PunchType::CLOCK_OUT, '20:00'],
        ]);

        $result = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);

        $this->assertSame(11 * 3600, $result->elapsed_seconds);
        $this->assertSame(8 * 3600, $result->work_interval_seconds);
        $this->assertSame(3 * 3600, $result->break_registered_seconds);
        $this->assertSame(11 * 3600, $result->computable_seconds); // default: no deduct
        $this->assertSame(DailyLaborResultStatus::PROVISIONAL, $result->status); // sin reconciliar
    }

    public function test_auto_deduct_policy_marks_breaks_non_computable(): void
    {
        $date = '2026-11-12';
        WorkforceLaborPolicy::create([
            'company_id' => $this->company->id,
            'version' => 1,
            'effective_from' => '2026-01-01 00:00:00',
            'is_active' => true,
            'rules' => [
                'breaks' => ['auto_deduct_uncredited' => true, 'mode' => 'deduct_uncredited'],
                'comparisons' => ['vs_contractual' => true, 'vs_planned' => true],
            ],
            'created_by' => $this->admin->id,
        ]);
        $this->publishPlan($date, [['2026-11-12 09:00:00', '2026-11-12 17:00:00']], 30);
        $workday = $this->workdayWithEvents($date, [
            [PunchType::CLOCK_IN, '09:00'],
            [PunchType::BREAK_START, '13:00'],
            [PunchType::BREAK_END, '13:30'],
            [PunchType::CLOCK_OUT, '17:00'],
        ]);
        $this->reconcileValidation($workday, $date);

        $result = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);

        $this->assertSame(30 * 60, $result->break_non_computable_seconds);
        $this->assertSame(0, $result->break_unclassified_seconds);
        $this->assertSame(27000, $result->computable_seconds);
        $this->assertTrue($result->labor_policy_applied);
    }

    public function test_planned_break_without_punch_is_not_auto_deducted(): void
    {
        $date = '2026-11-13';
        $this->publishPlan($date, [['2026-11-13 09:00:00', '2026-11-13 17:00:00']], 30);
        $workday = $this->workdayWithEvents($date, [
            [PunchType::CLOCK_IN, '09:00'],
            [PunchType::CLOCK_OUT, '17:00'],
        ]);

        $result = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);

        $this->assertSame(0, $result->break_registered_seconds);
        $this->assertSame(8 * 3600, $result->computable_seconds);
        $this->assertTrue(collect($result->review_reasons)->contains(
            fn ($r) => str_contains($r, 'descanso planificado no acreditado')
        ));
    }

    public function test_incomplete_punches_need_review(): void
    {
        $date = '2026-11-14';
        $this->workdayWithEvents($date, [
            [PunchType::CLOCK_IN, '09:00'],
        ], WorkdayStatus::WORKING, closed: false);

        $result = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);

        $this->assertSame(DailyLaborResultStatus::NEEDS_REVIEW, $result->status);
    }

    public function test_temporary_contract_36_40_36_without_daily_quota(): void
    {
        $svc = app(ContractProfileService::class);
        $p36 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '36h',
            'weekly_hours' => 36,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $p40 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '40h',
            'weekly_hours' => 40,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $svc->assignToEmployee($this->admin, $this->employee, $p36, ['valid_from' => '2026-01-01']);
        $svc->assignTemporaryChange($this->admin, $this->employee, [
            'valid_from' => '2026-12-01',
            'valid_to' => '2026-12-31',
            'contract_profile_id' => $p40->id,
        ]);

        foreach (['2026-11-30' => 36, '2026-12-15' => 40, '2027-01-02' => 36] as $date => $hours) {
            $result = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);
            $this->assertSame($hours * 3600, $result->contractual_weekly_seconds, $date);
            $this->assertTrue($result->contractual_daily_deferred, $date);
            $this->assertNull($result->diff_computable_vs_contractual_seconds, $date);
        }
    }

    public function test_fixed_distribution_sets_daily_contractual_seconds(): void
    {
        $profile = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => 'Fija',
            'weekly_hours' => 40,
            'schedule_type' => 'distributed',
            'weekly_distribution' => [
                'mon' => 8, 'tue' => 8, 'wed' => 8, 'thu' => 8, 'fri' => 8, 'sat' => 0, 'sun' => 0,
            ],
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        app(ContractProfileService::class)->assignToEmployee($this->admin, $this->employee, $profile, [
            'valid_from' => '2026-01-01',
        ]);

        // 2026-11-10 is Tuesday
        $result = $this->calculator->calculate($this->employee, (int) $this->store->id, '2026-11-10', $this->admin);

        $this->assertFalse($result->contractual_daily_deferred);
        $this->assertSame(8 * 3600, $result->contractual_daily_seconds);
    }

    public function test_overnight_and_dst_spring_forward_interval(): void
    {
        // Cruce de medianoche 22:00 → 06:00
        $date = '2026-11-07';
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => CarbonImmutable::parse('2026-11-07 22:00:00', 'Europe/Madrid'),
            'closed_at' => CarbonImmutable::parse('2026-11-08 06:00:00', 'Europe/Madrid'),
            'timezone' => 'Europe/Madrid',
        ]);
        $this->addEvent($workday, PunchType::CLOCK_IN, CarbonImmutable::parse('2026-11-07 22:00:00', 'Europe/Madrid'));
        $this->addEvent($workday, PunchType::CLOCK_OUT, CarbonImmutable::parse('2026-11-08 06:00:00', 'Europe/Madrid'));

        $result = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);
        $this->assertSame(8 * 3600, $result->elapsed_seconds);

        // DST spring forward 2026-03-29: 01:00 → 03:00 local loses 1h
        $dstDate = '2026-03-29';
        $dstWorkday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => CarbonImmutable::parse('2026-03-29 00:30:00', 'Europe/Madrid'),
            'closed_at' => CarbonImmutable::parse('2026-03-29 04:30:00', 'Europe/Madrid'),
            'timezone' => 'Europe/Madrid',
        ]);
        $this->addEvent($dstWorkday, PunchType::CLOCK_IN, CarbonImmutable::parse('2026-03-29 00:30:00', 'Europe/Madrid'));
        $this->addEvent($dstWorkday, PunchType::CLOCK_OUT, CarbonImmutable::parse('2026-03-29 04:30:00', 'Europe/Madrid'));

        $dstResult = $this->calculator->calculate($this->employee, (int) $this->store->id, $dstDate, $this->admin);
        // 00:30 → 04:30 across spring forward ≈ 3h de reloj civil / 3h UTC span
        $this->assertSame(3 * 3600, $dstResult->elapsed_seconds);
    }

    public function test_recalculate_is_idempotent_and_keeps_history_when_forced(): void
    {
        $date = '2026-11-15';
        $this->workdayWithEvents($date, [
            [PunchType::CLOCK_IN, '09:00'],
            [PunchType::CLOCK_OUT, '17:00'],
        ]);

        $first = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);
        $second = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $second->calculation_version);

        $forced = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin, true);
        $this->assertNotSame($first->id, $forced->id);
        $this->assertSame(2, $forced->calculation_version);
        $this->assertTrue($forced->is_current);

        $old = WorkforceDailyLaborResult::query()->find($first->id);
        $this->assertFalse($old->is_current);
        $this->assertSame(DailyLaborResultStatus::OUTDATED, $old->status);
    }

    public function test_reopen_validation_marks_result_outdated(): void
    {
        $date = '2026-11-16';
        $workday = $this->workdayWithEvents($date, [
            [PunchType::CLOCK_IN, '09:00'],
            [PunchType::CLOCK_OUT, '17:00'],
        ]);
        $validation = $this->reconcileValidation($workday, $date);
        $result = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);
        $this->assertTrue($result->is_current);

        app(WorkdayValidationService::class)->reopen($this->admin, $validation, 'Revisión manual');

        $result->refresh();
        $this->assertFalse($result->is_current);
        $this->assertSame(DailyLaborResultStatus::OUTDATED, $result->status);
    }

    public function test_recalculate_after_mark_outdated_does_not_reuse_version_one(): void
    {
        $date = '2026-11-18';
        $this->workdayWithEvents($date, [
            [PunchType::CLOCK_IN, '09:00'],
            [PunchType::CLOCK_OUT, '17:00'],
        ]);

        $first = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);
        $this->assertSame(1, $first->calculation_version);

        $this->calculator->markOutdated(
            (int) $this->company->id,
            (int) $this->store->id,
            (int) $this->employee->id,
            $date,
            $this->admin,
            'Fuente cambiada',
        );

        $this->assertNull($this->calculator->currentFor(
            (int) $this->company->id,
            (int) $this->store->id,
            (int) $this->employee->id,
            $date,
        ));

        $second = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);
        $this->assertSame(2, $second->calculation_version);
        $this->assertTrue($second->is_current);
        $this->assertNotSame($first->id, $second->id);
    }

    public function test_company_isolation_and_permissions(): void
    {
        $date = '2026-11-17';
        $this->workdayWithEvents($date, [
            [PunchType::CLOCK_IN, '09:00'],
            [PunchType::CLOCK_OUT, '17:00'],
        ]);
        $result = $this->calculator->calculate($this->employee, (int) $this->store->id, $date, $this->admin);

        session(['company_id' => $this->companyB->id]);
        $isolation = $this->actingAs($this->admin)
            ->get(route('workforce.daily-labor.show', $result));
        $this->assertTrue(in_array($isolation->status(), [403, 404], true));

        session(['company_id' => $this->company->id]);
        $this->actingAs($this->viewer)
            ->get(route('workforce.daily-labor.index', ['store_id' => $this->store->id, 'week' => $date]))
            ->assertRedirect();

        $this->actingAs($this->viewer)
            ->post(route('workforce.daily-labor.recalculate', $result))
            ->assertForbidden();
    }

    public function test_ui_recalculate_week_creates_results(): void
    {
        $week = '2026-11-09'; // Monday
        $this->workdayWithEvents('2026-11-10', [
            [PunchType::CLOCK_IN, '09:00'],
            [PunchType::CLOCK_OUT, '17:00'],
        ]);

        $this->actingAs($this->admin)
            ->post(route('workforce.daily-labor.recalculate-week'), [
                'store_id' => $this->store->id,
                'week' => $week,
                'employee_id' => $this->employee->id,
            ])
            ->assertRedirect();

        $this->assertGreaterThanOrEqual(1, WorkforceDailyLaborResult::query()
            ->where('employee_id', $this->employee->id)
            ->where('is_current', true)
            ->count());
    }

    private function publishPlan(string $day, array $slots, int $breakMinutes = 0): WorkforceSchedulePlanVersion
    {
        $weekStart = CarbonImmutable::parse($day, 'Europe/Madrid')->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
        $plan = WorkforceSchedulePlan::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'period_start' => $weekStart,
            'period_end' => CarbonImmutable::parse($weekStart)->addDays(6)->toDateString(),
            'timezone' => 'Europe/Madrid',
        ]);
        $version = WorkforceSchedulePlanVersion::create([
            'uuid' => (string) Str::uuid(),
            'plan_id' => $plan->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now(),
        ]);
        $shift = WorkforceScheduleShift::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'planned_break_minutes' => $breakMinutes,
        ]);
        foreach ($slots as $i => [$start, $end]) {
            WorkforceScheduleShiftSlot::create([
                'schedule_shift_id' => $shift->id,
                'starts_at' => $start,
                'ends_at' => $end,
                'sort_order' => $i,
            ]);
        }

        return $version->fresh(['shifts.slots']);
    }

    private function workdayWithEvents(
        string $date,
        array $events,
        string $status = WorkdayStatus::CLOSED,
        bool $closed = true,
    ): WorkforceWorkday {
        $opened = CarbonImmutable::parse($date.' '.$events[0][1].':00', 'Europe/Madrid');
        $last = end($events);
        $closedAt = $closed
            ? CarbonImmutable::parse($date.' '.$last[1].':00', 'Europe/Madrid')
            : null;
        // Ajuste cruce medianoche si clock_out < clock_in (no aplica con HH:MM mismo día).

        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'status' => $status,
            'opened_at' => $opened,
            'closed_at' => $closedAt,
            'timezone' => 'Europe/Madrid',
        ]);

        foreach ($events as [$type, $hm]) {
            $this->addEvent($workday, $type, CarbonImmutable::parse($date.' '.$hm.':00', 'Europe/Madrid'));
        }

        return $workday->fresh(['punchEvents']);
    }

    private function addEvent(WorkforceWorkday $workday, string $type, CarbonImmutable $at): WorkforcePunchEvent
    {
        return WorkforcePunchEvent::create([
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
            'origin_timezone' => 'Europe/Madrid',
            'server_received_at' => $at,
            'server_accepted_at' => $at,
            'clock_anomaly' => false,
        ]);
    }

    private function reconcileValidation(WorkforceWorkday $workday, string $date): WorkforceWorkdayValidation
    {
        return WorkforceWorkdayValidation::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => $date,
            'workday_id' => $workday->id,
            'status' => ValidationStatus::RECONCILED,
            'match_status' => 'matched',
            'reconciled_by' => $this->admin->id,
            'reconciled_at' => now(),
        ]);
    }
}
