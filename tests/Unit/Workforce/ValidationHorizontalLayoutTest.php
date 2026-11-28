<?php

namespace Tests\Unit\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Store;
use App\Services\Workforce\EffectiveWorkdayService;
use App\Services\Workforce\TimeControlRulesService;
use App\Services\Workforce\WorkdayShiftMatchingService;
use App\Services\Workforce\WorkdaySummaryService;
use App\Services\Workforce\WorkdayValidationAssembler;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class ValidationHorizontalLayoutTest extends TestCase
{
    use CreatesWorkforceSchema;

    private WorkdayValidationAssembler $assembler;

    private Company $company;

    private Store $store;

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

        $this->company = Company::create(['name' => 'Empresa VH']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda', 'slug' => 'vh']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Horizontal',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);

        $this->assembler = new WorkdayValidationAssembler(
            new WorkdayShiftMatchingService,
            app(EffectiveWorkdayService::class),
            app(WorkdaySummaryService::class),
            new TimeControlRulesService,
        );
    }

    public function test_detects_overlapping_planned_intervals(): void
    {
        $fn = new ReflectionMethod(WorkdayValidationAssembler::class, 'plannedIntervalsOverlap');
        $fn->setAccessible(true);

        $overlap = $fn->invoke($this->assembler, [
            ['starts_at' => '2026-11-07 10:00:00', 'ends_at' => '2026-11-07 14:00:00'],
            ['starts_at' => '2026-11-07 13:00:00', 'ends_at' => '2026-11-07 17:00:00'],
        ]);
        $this->assertTrue($overlap);

        $contiguous = $fn->invoke($this->assembler, [
            ['starts_at' => '2026-11-07 10:00:00', 'ends_at' => '2026-11-07 14:00:00'],
            ['starts_at' => '2026-11-07 14:00:00', 'ends_at' => '2026-11-07 18:00:00'],
        ]);
        $this->assertFalse($contiguous);

        $split = $fn->invoke($this->assembler, [
            ['starts_at' => '2026-11-07 10:00:00', 'ends_at' => '2026-11-07 14:00:00'],
            ['starts_at' => '2026-11-07 17:00:00', 'ends_at' => '2026-11-07 21:00:00'],
        ]);
        $this->assertFalse($split);
    }

    public function test_overnight_intervals_are_comparable_for_overlap(): void
    {
        $fn = new ReflectionMethod(WorkdayValidationAssembler::class, 'plannedIntervalsOverlap');
        $fn->setAccessible(true);

        $overlap = $fn->invoke($this->assembler, [
            ['starts_at' => '2026-11-07 22:00:00', 'ends_at' => '2026-11-07 06:00:00'],
            ['starts_at' => '2026-11-07 23:00:00', 'ends_at' => '2026-11-07 04:00:00'],
        ]);
        $this->assertTrue($overlap);
    }

    public function test_normalize_keeps_paired_start_end_labels_for_split_shifts(): void
    {
        $fn = new ReflectionMethod(WorkdayValidationAssembler::class, 'normalizePlannedIntervals');
        $fn->setAccessible(true);
        $normalized = $fn->invoke($this->assembler, [
            ['starts_at' => '2026-11-07 10:00:00', 'ends_at' => '2026-11-07 14:00:00'],
            ['starts_at' => '2026-11-07 17:00:00', 'ends_at' => '2026-11-07 21:00:00'],
        ], 'Europe/Madrid');

        $this->assertCount(2, $normalized);
        $this->assertSame('10:00', $normalized[0]['start_label']);
        $this->assertSame('14:00', $normalized[0]['end_label']);
        $this->assertSame('17:00', $normalized[1]['start_label']);
        $this->assertSame('21:00', $normalized[1]['end_label']);
        $this->assertFalse($normalized[0]['crosses_midnight']);
    }
}
