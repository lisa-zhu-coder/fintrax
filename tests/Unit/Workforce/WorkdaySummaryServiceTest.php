<?php

namespace Tests\Unit\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceWorkday;
use App\Services\Workforce\WorkdaySummaryService;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class WorkdaySummaryServiceTest extends TestCase
{
    use CreatesWorkforceSchema;

    private WorkdaySummaryService $service;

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

        $this->service = new WorkdaySummaryService();
        $this->company = Company::create(['name' => 'Empresa Demo']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Tienda Centro',
            'slug' => 'tienda-centro',
        ]);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Prueba',
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
    }

    public function test_calculates_worked_hours_minus_completed_breaks(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeWorkday($opened, WorkdayStatus::CLOSED, $opened->addHours(8));

        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->addEvent($workday, PunchType::BREAK_START, $opened->addHours(3));
        $this->addEvent($workday, PunchType::BREAK_END, $opened->addHours(3)->addMinutes(30));
        $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));

        $summary = $this->service->summarize($workday->fresh(['punchEvents']));

        $this->assertSame('09:00', $summary['clock_in']->timezone('Europe/Madrid')->format('H:i'));
        $this->assertSame('17:00', $summary['clock_out']->timezone('Europe/Madrid')->format('H:i'));
        $this->assertSame('7:30', $summary['worked_hours_label']);
        $this->assertFalse($summary['is_incomplete']);
        // Etiqueta compacta en tablas; el intervalo queda en breaks[].
        $this->assertSame('30 min', $summary['breaks_label']);
        $this->assertCount(1, $summary['breaks']);
        $this->assertSame('12:00', $summary['breaks'][0]['start']->timezone('Europe/Madrid')->format('H:i'));
        $this->assertSame('12:30', $summary['breaks'][0]['end']->timezone('Europe/Madrid')->format('H:i'));
    }

    public function test_open_workday_is_incomplete_and_ignores_rejected_events(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 10:00:00', 'Europe/Madrid');
        $workday = $this->makeWorkday($opened, WorkdayStatus::WORKING);

        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(1), PunchSyncStatus::REJECTED);

        $summary = $this->service->summarize($workday->fresh(['punchEvents']));

        $this->assertTrue($summary['is_incomplete']);
        $this->assertNull($summary['clock_out']);
        $this->assertTrue($summary['has_rejected']);
        $this->assertSame('En curso', $summary['status_label']);
    }

    public function test_pending_review_events_count_toward_hours(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 08:00:00', 'Europe/Madrid');
        $workday = $this->makeWorkday($opened, WorkdayStatus::CLOSED, $opened->addHours(4));

        $this->addEvent($workday, PunchType::CLOCK_IN, $opened, PunchSyncStatus::PENDING_REVIEW);
        $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(4), PunchSyncStatus::PENDING_REVIEW);

        $summary = $this->service->summarize($workday->fresh(['punchEvents']));

        $this->assertTrue($summary['has_pending_review']);
        $this->assertTrue($summary['is_provisional']);
        $this->assertSame('4:00', $summary['worked_hours_label']);
    }

    public function test_open_break_is_labeled_and_marks_hours_provisional(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeWorkday($opened, WorkdayStatus::ON_BREAK);

        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->addEvent($workday, PunchType::BREAK_START, $opened->addHours(3));

        $summary = $this->service->summarize($workday->fresh(['punchEvents']));

        $this->assertTrue($summary['has_open_break']);
        $this->assertTrue($summary['is_incomplete']);
        $this->assertTrue($summary['is_provisional']);
        $this->assertSame('Abierto (desde 12:00)', $summary['breaks_label']);
        $this->assertStringNotContainsString('…', $summary['breaks_label']);
        $this->assertNotEmpty($summary['incidents']);
        $this->assertTrue(
            collect($summary['incidents'])->contains(fn (string $i) => str_contains($i, 'Descanso sin finalizar'))
        );
    }

    public function test_complete_workday_hours_are_not_provisional(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeWorkday($opened, WorkdayStatus::CLOSED, $opened->addHours(8));

        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));

        $summary = $this->service->summarize($workday->fresh(['punchEvents']));

        $this->assertFalse($summary['is_provisional']);
        $this->assertFalse($summary['has_open_break']);
        $this->assertSame([], $summary['incidents']);
        $this->assertSame('8:00', $summary['worked_hours_label']);
        $this->assertCount(1, $summary['work_intervals']);
        $this->assertSame('09:00', $summary['work_intervals'][0]['start']->timezone('Europe/Madrid')->format('H:i'));
        $this->assertSame('17:00', $summary['work_intervals'][0]['end']->timezone('Europe/Madrid')->format('H:i'));
    }

    public function test_split_shift_builds_two_work_intervals_and_excludes_break_gap(): void
    {
        // 11:03 in → 15:05 break → 18:58 return → 23:10 out
        $in = CarbonImmutable::parse('2026-11-05 11:03:00', 'Europe/Madrid');
        $breakStart = CarbonImmutable::parse('2026-11-05 15:05:00', 'Europe/Madrid');
        $breakEnd = CarbonImmutable::parse('2026-11-05 18:58:00', 'Europe/Madrid');
        $out = CarbonImmutable::parse('2026-11-05 23:10:00', 'Europe/Madrid');
        $workday = $this->makeWorkday($in, WorkdayStatus::CLOSED, $out);

        $this->addEvent($workday, PunchType::CLOCK_IN, $in);
        $this->addEvent($workday, PunchType::BREAK_START, $breakStart);
        $this->addEvent($workday, PunchType::BREAK_END, $breakEnd);
        $this->addEvent($workday, PunchType::CLOCK_OUT, $out);

        $summary = $this->service->summarize($workday->fresh(['punchEvents']));

        $this->assertCount(2, $summary['work_intervals']);
        $this->assertSame('11:03', $summary['work_intervals'][0]['start']->timezone('Europe/Madrid')->format('H:i'));
        $this->assertSame('15:05', $summary['work_intervals'][0]['end']->timezone('Europe/Madrid')->format('H:i'));
        $this->assertSame('18:58', $summary['work_intervals'][1]['start']->timezone('Europe/Madrid')->format('H:i'));
        $this->assertSame('23:10', $summary['work_intervals'][1]['end']->timezone('Europe/Madrid')->format('H:i'));

        // Transcurrido 11:03→23:10 = 12h07; pausa 3h53; intervalos trabajados = 8h14
        $this->assertSame('12:07', $summary['elapsed_hours_label']);
        $this->assertSame('3:53', $summary['break_hours_label']);
        $this->assertSame('8:14', $summary['worked_hours_label']);
        $this->assertNotSame($summary['elapsed_hours_label'], $summary['worked_hours_label']);
    }

    public function test_multiple_breaks_create_three_work_intervals(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeWorkday($opened, WorkdayStatus::CLOSED, $opened->addHours(9));

        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->addEvent($workday, PunchType::BREAK_START, $opened->addHours(2));
        $this->addEvent($workday, PunchType::BREAK_END, $opened->addHours(2)->addMinutes(20));
        $this->addEvent($workday, PunchType::BREAK_START, $opened->addHours(5));
        $this->addEvent($workday, PunchType::BREAK_END, $opened->addHours(5)->addMinutes(30));
        $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(9));

        $summary = $this->service->summarize($workday->fresh(['punchEvents']));

        $this->assertCount(3, $summary['work_intervals']);
        $this->assertCount(2, $summary['breaks']);
        $this->assertSame('8:10', $summary['worked_hours_label']); // 9h - 50min
        $this->assertSame('0:50', $summary['break_hours_label']);
    }

    public function test_overnight_work_interval_crosses_midnight(): void
    {
        $in = CarbonImmutable::parse('2026-11-05 22:00:00', 'Europe/Madrid');
        $out = CarbonImmutable::parse('2026-11-06 06:00:00', 'Europe/Madrid');
        $workday = $this->makeWorkday($in, WorkdayStatus::CLOSED, $out);

        $this->addEvent($workday, PunchType::CLOCK_IN, $in);
        $this->addEvent($workday, PunchType::CLOCK_OUT, $out);

        $summary = $this->service->summarize($workday->fresh(['punchEvents']));

        $this->assertCount(1, $summary['work_intervals']);
        $this->assertSame('22:00', $summary['work_intervals'][0]['start']->timezone('Europe/Madrid')->format('H:i'));
        $this->assertSame('06:00', $summary['work_intervals'][0]['end']->timezone('Europe/Madrid')->format('H:i'));
        $this->assertSame('8:00', $summary['worked_hours_label']);
    }

    public function test_entry_without_exit_marks_open_work_interval(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 10:00:00', 'Europe/Madrid');
        $workday = $this->makeWorkday($opened, WorkdayStatus::WORKING);

        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);

        $summary = $this->service->summarize($workday->fresh(['punchEvents']));

        $this->assertCount(1, $summary['work_intervals']);
        $this->assertNull($summary['work_intervals'][0]['end']);
        $this->assertTrue($summary['work_intervals'][0]['incomplete']);
        $this->assertTrue($summary['is_incomplete']);
    }

    private function makeWorkday(CarbonImmutable $opened, string $status, ?CarbonImmutable $closed = null): WorkforceWorkday
    {
        return WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'status' => $status,
            'opened_at' => $opened,
            'closed_at' => $closed,
            'timezone' => 'Europe/Madrid',
        ]);
    }

    private function addEvent(
        WorkforceWorkday $workday,
        string $type,
        CarbonImmutable $at,
        string $sync = PunchSyncStatus::ACCEPTED,
    ): WorkforcePunchEvent {
        return WorkforcePunchEvent::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'workday_id' => $workday->id,
            'type' => $type,
            'source' => 'online',
            'sync_status' => $sync,
            'idempotency_key' => (string) Str::uuid(),
            'origin_recorded_at' => $at,
            'origin_timezone' => 'Europe/Madrid',
            'server_received_at' => $at,
            'server_accepted_at' => $sync === PunchSyncStatus::REJECTED ? null : $at,
            'clock_anomaly' => false,
        ]);
    }
}
