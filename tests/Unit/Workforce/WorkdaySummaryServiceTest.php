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
        $this->assertStringContainsString('12:00–12:30', $summary['breaks_label']);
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
        $this->assertStringContainsString('Descanso sin finalizar', $summary['breaks_label']);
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
