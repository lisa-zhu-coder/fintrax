<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Scopes\BelongsToCompanyScope;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceWorkday;
use App\Portal\PortalHoursReader;
use App\Services\Workforce\MonthlyLaborBalanceService;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\SchedulePublishService;
use App\Workforce\LaborPeriodStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class SchedulePublishBalanceRefreshTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Store $store;

    private Employee $employee;

    private User $admin;

    private MonthlyLaborBalanceService $balances;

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

        $role = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $this->company = Company::create(['name' => 'Empresa Balance']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Luz',
            'slug' => 'luz',
        ]);
        $this->employee = $this->makeEmployee('Lisa Zhu');
        $this->employee->stores()->attach($this->store->id);
        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin_'.Str::random(4),
            'name' => 'Admin',
            'email' => Str::random(6).'@test.local',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        $this->balances = app(MonthlyLaborBalanceService::class);
    }

    public function test_existing_zero_balance_is_replaced_by_published_shift(): void
    {
        $stale = $this->balances->calculate($this->employee, '2026-11-02', $this->admin);
        $this->balances->markOutdatedForEmployeePeriod(
            (int) $this->company->id,
            (int) $this->employee->id,
            '2026-11-02',
            $this->admin,
            'schedule_published',
        );
        $this->assertSame(0, (int) $stale->fresh()->planned_seconds);

        $draft = $this->draft('2026-11-02');
        $this->addShift($draft, $this->employee, '2026-11-02 10:00:00', '2026-11-02 18:00:00');
        $this->publish($draft);

        $current = $this->current('2026-11');
        $this->assertSame(8 * 3600, (int) $current->planned_seconds);
        $this->assertSame(0, (int) $current->computable_seconds);
        $this->assertSame(0, (int) $current->validated_seconds);
        $this->assertNotSame(MonthlyLaborBalanceStatus::OUTDATED, $current->status);
        $this->assertNotSame(MonthlyLaborBalanceStatus::CLOSED, $current->status);
        $this->assertTrue($current->is_current);
        $this->assertFalse((bool) $stale->fresh()->is_current);
        $this->assertSame(0, WorkforceWorkday::query()->count());
        $this->assertSame(0, DB::table('workforce_hour_bank_movements')->count());

        $portal = app(PortalHoursReader::class)->month(
            $this->employee,
            CarbonImmutable::parse('2026-11-01', 'Europe/Madrid'),
        );
        $this->assertSame('8:00', $portal['planned']['label']);
        $this->assertSame('balance', $portal['planned']['source']);
        $this->assertFalse($portal['planned']['stale']);
        $this->assertSame(
            WorkforceMonthlyLaborBalance::formatSeconds((int) $current->planned_seconds),
            $portal['planned']['label'],
        );
    }

    public function test_week_split_across_november_and_december_attributes_by_start_date(): void
    {
        $draft = $this->draft('2026-11-30');
        foreach (['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'] as $day) {
            $this->addShift($draft, $this->employee, $day.' 10:00:00', $day.' 18:00:00');
        }
        $this->publish($draft);

        $this->assertSame(8 * 3600, (int) $this->current('2026-11')->planned_seconds);
        $this->assertSame(32 * 3600, (int) $this->current('2026-12')->planned_seconds);

        $portal = app(PortalHoursReader::class);
        $november = $portal->month($this->employee, CarbonImmutable::parse('2026-11-01', 'Europe/Madrid'));
        $december = $portal->month($this->employee, CarbonImmutable::parse('2026-12-01', 'Europe/Madrid'));
        $this->assertSame('8:00', $november['planned']['label']);
        $this->assertSame('32:00', $december['planned']['label']);
        $this->assertSame('balance', $november['planned']['source']);
        $this->assertSame('balance', $december['planned']['source']);
    }

    public function test_republish_replaces_hours_instead_of_adding_them(): void
    {
        $draft = $this->draft('2026-11-02');
        $shift = $this->addShift($draft, $this->employee, '2026-11-02 10:00:00', '2026-11-02 18:00:00');
        $this->publish($draft);
        $this->assertSame(8 * 3600, (int) $this->current('2026-11')->planned_seconds);

        $next = $this->draft('2026-11-02');
        $copied = $next->shifts()->where('employee_id', $this->employee->id)->first();
        $this->assertNotNull($copied);
        $this->assertNotSame($shift->id, $copied->id);
        app(SchedulePlanService::class)->updateShift($copied, [
            'slots' => [
                ['starts_at' => '2026-11-02 10:00:00', 'ends_at' => '2026-11-02 16:00:00'],
            ],
        ], $this->admin);
        $this->publish($next);

        $current = $this->current('2026-11');
        $this->assertSame(6 * 3600, (int) $current->planned_seconds);
        $this->assertSame(1, $this->currentCount('2026-11'));
        $this->assertSame(1, WorkforceSchedulePlanVersion::query()->where('status', 'published')->count());
    }

    public function test_removing_a_published_shift_clears_its_planned_hours(): void
    {
        $draft = $this->draft('2026-11-02');
        $this->addShift($draft, $this->employee, '2026-11-02 10:00:00', '2026-11-02 18:00:00');
        $this->publish($draft);

        $next = $this->draft('2026-11-02');
        $copied = $next->shifts()->first();
        app(SchedulePlanService::class)->deleteShift($copied, $this->admin);
        $this->publish($next);

        $current = $this->current('2026-11');
        $this->assertSame(0, (int) $current->planned_seconds);
        $this->assertSame(0, (int) WorkforceDailyLaborResult::query()
            ->where('employee_id', $this->employee->id)
            ->where('is_current', true)
            ->sum('planned_work_seconds'));
        $this->assertSame(1, $this->currentCount('2026-11'));
    }

    public function test_reassigning_the_shift_moves_the_planned_hours(): void
    {
        $other = $this->makeEmployee('Maria Laguna');
        $other->stores()->attach($this->store->id);

        $draft = $this->draft('2026-11-02');
        $this->addShift($draft, $this->employee, '2026-11-02 10:00:00', '2026-11-02 18:00:00');
        $this->publish($draft);

        $next = $this->draft('2026-11-02');
        app(SchedulePlanService::class)->updateShift($next->shifts()->first(), [
            'employee_id' => $other->id,
        ], $this->admin);
        $this->publish($next);

        $this->assertSame(0, (int) $this->current('2026-11')->planned_seconds);
        $this->assertSame(8 * 3600, (int) $this->current('2026-11', $other)->planned_seconds);
    }

    public function test_moving_the_shift_to_another_store_does_not_double_count(): void
    {
        $otherStore = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Segundo',
            'slug' => 'segundo',
        ]);
        $this->employee->stores()->attach($otherStore->id);

        $draft = $this->draft('2026-11-02');
        $this->addShift($draft, $this->employee, '2026-11-02 10:00:00', '2026-11-02 18:00:00');
        $this->publish($draft);

        $cleared = $this->draft('2026-11-02');
        app(SchedulePlanService::class)->deleteShift($cleared->shifts()->first(), $this->admin);
        $this->publish($cleared);

        $moved = $this->draft('2026-11-02', $otherStore);
        $this->addShift($moved, $this->employee, '2026-11-02 10:00:00', '2026-11-02 18:00:00');
        $this->publish($moved);

        $current = $this->current('2026-11');
        $this->assertSame(8 * 3600, (int) $current->planned_seconds);
        $daily = WorkforceDailyLaborResult::query()
            ->where('employee_id', $this->employee->id)
            ->where('is_current', true)
            ->get();
        $this->assertSame(8 * 3600, (int) $daily->sum('planned_work_seconds'));
        $this->assertTrue($daily->contains(fn ($row) => (int) $row->store_id === (int) $otherStore->id && (int) $row->planned_work_seconds === 8 * 3600));
    }

    public function test_planned_break_is_not_counted_as_work(): void
    {
        $draft = $this->draft('2026-11-02');
        $this->addShift($draft, $this->employee, '2026-11-02 09:00:00', '2026-11-02 17:00:00', 30);
        $this->publish($draft);

        $this->assertSame((8 * 3600) - (30 * 60), (int) $this->current('2026-11')->planned_seconds);
        $this->assertSame(0, (int) $this->current('2026-11')->computable_seconds);
    }

    public function test_night_shift_counts_once_on_its_start_date(): void
    {
        $draft = $this->draft('2026-11-30');
        $this->addShift($draft, $this->employee, '2026-11-30 22:00:00', '2026-12-01 06:00:00');
        $this->publish($draft);

        $this->assertSame(8 * 3600, (int) $this->current('2026-11')->planned_seconds);
        $this->assertSame(0, (int) $this->current('2026-12')->planned_seconds);
    }

    public function test_repeating_the_same_batch_does_not_duplicate_hours(): void
    {
        $draft = $this->draft('2026-11-02');
        $this->addShift($draft, $this->employee, '2026-11-02 10:00:00', '2026-11-02 18:00:00');
        $batch = (string) Str::uuid();
        $this->publish($draft, $batch);
        $first = $this->current('2026-11');

        $this->publish($draft->fresh(), $batch);

        $again = $this->current('2026-11');
        $this->assertSame($first->id, $again->id);
        $this->assertSame(8 * 3600, (int) $again->planned_seconds);
        $this->assertSame(1, $this->currentCount('2026-11'));
        $this->assertSame(1, WorkforceSchedulePlanVersion::query()->where('status', 'published')->count());

        $this->balances->refreshAfterSchedulePublish(
            (int) $this->company->id,
            [(int) $this->employee->id],
            '2026-11-02',
            '2026-11-08',
            $this->admin,
        );
        $refreshed = $this->current('2026-11');
        $this->assertSame($first->id, $refreshed->id);
        $this->assertSame((int) $first->calculation_version, (int) $refreshed->calculation_version);
    }

    public function test_closed_period_stays_immutable_and_is_audited(): void
    {
        $period = $this->balances->ensurePeriod((int) $this->company->id, '2026-11-02');
        $period->status = LaborPeriodStatus::CLOSED;
        $period->save();
        $closed = WorkforceMonthlyLaborBalance::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'labor_period_id' => $period->id,
            'period_type' => MonthlyLaborBalanceService::PERIOD_TYPE_CALENDAR_MONTH,
            'period_key' => '2026-11',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-30',
            'planned_seconds' => 0,
            'computable_seconds' => 3600,
            'validated_seconds' => 3600,
            'status' => MonthlyLaborBalanceStatus::CLOSED,
            'is_current' => true,
            'calculation_version' => 1,
        ]);

        $draft = $this->draft('2026-11-02');
        $this->addShift($draft, $this->employee, '2026-11-02 10:00:00', '2026-11-02 18:00:00');
        $this->publish($draft);

        $fresh = $closed->fresh();
        $this->assertSame($closed->id, $fresh->id);
        $this->assertSame(0, (int) $fresh->planned_seconds);
        $this->assertSame(3600, (int) $fresh->computable_seconds);
        $this->assertSame(3600, (int) $fresh->validated_seconds);
        $this->assertSame(MonthlyLaborBalanceStatus::CLOSED, $fresh->status);
        $this->assertTrue($fresh->is_current);
        $this->assertSame(1, $this->currentCount('2026-11'));
        $this->assertSame(0, WorkforceDailyLaborResult::query()->count());
        $this->assertDatabaseHas('workforce_audit_logs', [
            'action' => 'monthly_labor_balance.closed_schedule_unchanged',
            'subject_id' => $closed->id,
        ]);
        $this->assertSame(LaborPeriodStatus::CLOSED, $period->fresh()->status);
    }

    public function test_failed_refresh_rolls_back_the_publication(): void
    {
        $stale = $this->balances->calculate($this->employee, '2026-11-02', $this->admin);
        $draft = $this->draft('2026-11-02');
        $this->addShift($draft, $this->employee, '2026-11-02 10:00:00', '2026-11-02 18:00:00');

        $armed = true;
        WorkforceMonthlyLaborBalance::creating(function () use (&$armed) {
            if ($armed) {
                throw new \RuntimeException('fallo de recálculo');
            }
        });

        try {
            $this->publish($draft);
            $this->fail('La publicación debía revertirse.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('fallo de recálculo', $exception->getMessage());
        } finally {
            $armed = false;
        }

        $this->assertTrue($draft->fresh()->isDraft());
        $this->assertSame(0, WorkforceSchedulePlanVersion::query()->where('status', 'published')->count());
        $this->assertSame($stale->id, $this->current('2026-11')->id);
        $this->assertSame(0, (int) $stale->fresh()->planned_seconds);
        $this->assertSame(0, WorkforceDailyLaborResult::query()->count());
    }

    public function test_another_company_balance_is_not_changed(): void
    {
        $otherCompany = Company::create(['name' => 'Otra empresa']);
        session(['company_id' => $otherCompany->id]);
        $otherStore = Store::create([
            'company_id' => $otherCompany->id,
            'name' => 'Otra',
            'slug' => 'otra',
        ]);
        $other = Employee::create([
            'company_id' => $otherCompany->id,
            'full_name' => 'Nuria Compañera',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $other->stores()->attach($otherStore->id);
        $foreign = $this->balances->calculate($other, '2026-11-02', $this->admin);

        session(['company_id' => $this->company->id]);
        $draft = $this->draft('2026-11-02');
        $this->addShift($draft, $this->employee, '2026-11-02 10:00:00', '2026-11-02 18:00:00');
        $this->publish($draft);

        $this->assertSame(8 * 3600, (int) $this->current('2026-11')->planned_seconds);
        $untouched = WorkforceMonthlyLaborBalance::withoutGlobalScope(BelongsToCompanyScope::class)
            ->find($foreign->id);
        $this->assertSame(0, (int) $untouched->planned_seconds);
        $this->assertTrue($untouched->is_current);
        $this->assertSame(0, WorkforceDailyLaborResult::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('employee_id', $other->id)
            ->count());
        $this->assertNull($this->balances->currentFor(
            (int) $otherCompany->id,
            (int) $other->id,
            '2026-11',
        ));
    }

    private function makeEmployee(string $name): Employee
    {
        return Employee::create([
            'company_id' => $this->company->id,
            'full_name' => $name,
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
    }

    private function draft(string $monday, ?Store $store = null): WorkforceSchedulePlanVersion
    {
        $store ??= $this->store;

        return app(SchedulePlanService::class)->getOrCreateDraft(
            $store,
            CarbonImmutable::parse($monday, 'Europe/Madrid'),
            $this->admin,
        )['draft'];
    }

    private function addShift(
        WorkforceSchedulePlanVersion $draft,
        Employee $employee,
        string $starts,
        string $ends,
        int $breakMinutes = 0,
    ): WorkforceScheduleShift {
        return app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $employee->id,
            'planned_break_minutes' => $breakMinutes,
            'slots' => [
                ['starts_at' => $starts, 'ends_at' => $ends],
            ],
        ], $this->admin);
    }

    private function publish(WorkforceSchedulePlanVersion $draft, ?string $batch = null): WorkforceSchedulePlanVersion
    {
        return app(SchedulePublishService::class)->publish($draft, $this->admin, null, $batch);
    }

    private function current(string $period, ?Employee $employee = null): WorkforceMonthlyLaborBalance
    {
        $employee ??= $this->employee;
        $balance = $this->balances->currentFor((int) $employee->company_id, (int) $employee->id, $period);
        $this->assertNotNull($balance);

        return $balance;
    }

    private function currentCount(string $period): int
    {
        return WorkforceMonthlyLaborBalance::query()
            ->where('employee_id', $this->employee->id)
            ->where('period_key', $period)
            ->where('is_current', true)
            ->count();
    }
}
