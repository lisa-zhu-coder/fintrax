<?php

namespace Tests\Unit\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use App\Models\WorkforceWorkday;
use App\Services\Workforce\WorkdayShiftMatchingService;
use App\Workforce\ValidationMatchStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class WorkdayShiftMatchingServiceTest extends TestCase
{
    use CreatesWorkforceSchema;

    private WorkdayShiftMatchingService $matching;

    private Company $company;

    private Store $storeA;

    private Store $storeB;

    private Employee $employee;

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
        session(['company_id' => null]);

        $this->matching = app(WorkdayShiftMatchingService::class);
        $this->company = Company::create(['name' => 'Co']);
        session(['company_id' => $this->company->id]);
        $this->storeA = Store::create(['company_id' => $this->company->id, 'name' => 'A', 'slug' => 'a']);
        $this->storeB = Store::create(['company_id' => $this->company->id, 'name' => 'B', 'slug' => 'b']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $this->employee->stores()->attach([$this->storeA->id, $this->storeB->id]);
    }

    public function test_single_compatible_shift(): void
    {
        $version = $this->publishedVersion($this->storeA, '2026-11-02');
        $shift = $this->addShift($version, $this->storeA, $this->employee->id, [
            ['2026-11-03 09:00:00', '2026-11-03 17:00:00'],
        ]);
        $workday = $this->workday($this->storeA, '2026-11-03 09:05:00', '2026-11-03 17:02:00');

        $result = $this->matching->matchWorkday($workday, $version);

        $this->assertSame(ValidationMatchStatus::MATCHED, $result['match_status']);
        $this->assertCount(1, $result['candidates']);
        $this->assertSame($shift->id, $result['candidates'][0]['schedule_shift_id']);
    }

    public function test_multiple_compatible_shifts_are_ambiguous(): void
    {
        $version = $this->publishedVersion($this->storeA, '2026-11-02');
        $this->addShift($version, $this->storeA, $this->employee->id, [
            ['2026-11-03 08:00:00', '2026-11-03 14:00:00'],
        ]);
        $this->addShift($version, $this->storeA, $this->employee->id, [
            ['2026-11-03 10:00:00', '2026-11-03 18:00:00'],
        ]);
        $workday = $this->workday($this->storeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');

        $result = $this->matching->matchWorkday($workday, $version);

        $this->assertSame(ValidationMatchStatus::AMBIGUOUS, $result['match_status']);
        $this->assertCount(2, $result['candidates']);
    }

    public function test_workday_without_shift(): void
    {
        $version = $this->publishedVersion($this->storeA, '2026-11-02');
        $this->addShift($version, $this->storeA, $this->employee->id, [
            ['2026-11-04 09:00:00', '2026-11-04 17:00:00'],
        ]);
        $workday = $this->workday($this->storeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');

        $result = $this->matching->matchWorkday($workday, $version);

        $this->assertSame(ValidationMatchStatus::UNMATCHED, $result['match_status']);
        $this->assertSame([], $result['candidates']);
    }

    public function test_split_shift_counts_as_one_candidate(): void
    {
        $version = $this->publishedVersion($this->storeA, '2026-11-02');
        $shift = $this->addShift($version, $this->storeA, $this->employee->id, [
            ['2026-11-03 09:00:00', '2026-11-03 13:00:00'],
            ['2026-11-03 16:00:00', '2026-11-03 20:00:00'],
        ], breakMinutes: 60);
        $workday = $this->workday($this->storeA, '2026-11-03 09:00:00', '2026-11-03 20:00:00');

        $result = $this->matching->matchWorkday($workday, $version);

        $this->assertSame(ValidationMatchStatus::MATCHED, $result['match_status']);
        $this->assertCount(1, $result['candidates']);
        $this->assertCount(2, $result['candidates'][0]['slots']);
        $this->assertSame($shift->id, $result['candidates'][0]['schedule_shift_id']);
    }

    public function test_night_shift_crossing_midnight(): void
    {
        $version = $this->publishedVersion($this->storeA, '2026-11-02');
        $shift = $this->addShift($version, $this->storeA, $this->employee->id, [
            ['2026-11-03 22:00:00', '2026-11-04 06:00:00'],
        ]);
        $workday = $this->workday($this->storeA, '2026-11-03 22:05:00', '2026-11-04 06:01:00');

        $result = $this->matching->matchWorkday($workday, $version);

        $this->assertSame(ValidationMatchStatus::MATCHED, $result['match_status']);
        $this->assertSame($shift->id, $result['candidates'][0]['schedule_shift_id']);
    }

    public function test_multiple_shifts_same_day_disjoint_match_by_window(): void
    {
        $version = $this->publishedVersion($this->storeA, '2026-11-02');
        $morning = $this->addShift($version, $this->storeA, $this->employee->id, [
            ['2026-11-03 08:00:00', '2026-11-03 12:00:00'],
        ]);
        $this->addShift($version, $this->storeA, $this->employee->id, [
            ['2026-11-03 16:00:00', '2026-11-03 20:00:00'],
        ]);
        $workday = $this->workday($this->storeA, '2026-11-03 08:00:00', '2026-11-03 12:00:00');

        $result = $this->matching->matchWorkday($workday, $version);

        $this->assertSame(ValidationMatchStatus::MATCHED, $result['match_status']);
        $this->assertSame($morning->id, $result['candidates'][0]['schedule_shift_id']);
    }

    public function test_multi_store_employee_only_matches_workday_store(): void
    {
        $versionA = $this->publishedVersion($this->storeA, '2026-11-02');
        $versionB = $this->publishedVersion($this->storeB, '2026-11-02');
        $this->addShift($versionA, $this->storeA, $this->employee->id, [
            ['2026-11-03 09:00:00', '2026-11-03 17:00:00'],
        ]);
        $shiftB = $this->addShift($versionB, $this->storeB, $this->employee->id, [
            ['2026-11-03 09:00:00', '2026-11-03 17:00:00'],
        ]);
        $workday = $this->workday($this->storeB, '2026-11-03 09:00:00', '2026-11-03 17:00:00');

        $result = $this->matching->matchWorkday($workday, $versionB);

        $this->assertSame(ValidationMatchStatus::MATCHED, $result['match_status']);
        $this->assertSame($shiftB->id, $result['candidates'][0]['schedule_shift_id']);
        $this->assertSame($this->storeB->id, $result['candidates'][0]['store_id']);
    }

    public function test_confirmable_rejects_arbitrary_ids(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->matching->assertConfirmable([999], [
            ['schedule_shift_id' => 1, 'overlap_seconds' => 10],
        ]);
    }

    public function test_planned_snapshot_survives_version_reference(): void
    {
        $version = $this->publishedVersion($this->storeA, '2026-11-02');
        $this->addShift($version, $this->storeA, $this->employee->id, [
            ['2026-11-03 10:00:00', '2026-11-03 16:00:00'],
        ], breakMinutes: 30);

        $snap = $this->matching->buildPlannedSnapshot(
            $version->fresh(['shifts.slots', 'absences']),
            $this->employee->id,
            $this->storeA->id,
            CarbonImmutable::parse('2026-11-03', 'Europe/Madrid')
        );

        $this->assertSame($version->id, $snap['plan_version_id']);
        $this->assertCount(1, $snap['intervals']);
        $this->assertSame(30, $snap['breaks'][0]['planned_break_minutes']);
    }

    private function publishedVersion(Store $store, string $weekStart): WorkforceSchedulePlanVersion
    {
        $plan = WorkforceSchedulePlan::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $store->id,
            'period_start' => $weekStart,
            'period_end' => CarbonImmutable::parse($weekStart)->addDays(6)->toDateString(),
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

    private function addShift(
        WorkforceSchedulePlanVersion $version,
        Store $store,
        int $employeeId,
        array $slots,
        int $breakMinutes = 0,
    ): WorkforceScheduleShift {
        $shift = WorkforceScheduleShift::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'store_id' => $store->id,
            'employee_id' => $employeeId,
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

        return $shift->fresh('slots');
    }

    private function workday(Store $store, string $opened, string $closed): WorkforceWorkday
    {
        return WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $store->id,
            'employee_id' => $this->employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => $opened,
            'closed_at' => $closed,
            'timezone' => 'Europe/Madrid',
        ]);
    }
}
