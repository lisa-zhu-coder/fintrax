<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceWorkday;
use App\Services\Workforce\WorkdayValidationAssembler;
use App\Support\Workforce\WorkforceDateTime;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class PunchTimezoneDisplayTest extends TestCase
{
    use CreatesWorkforceSchema;

    public function test_validation_row_shows_madrid_time_not_utc_minus_one(): void
    {
        config([
            'app.timezone' => 'UTC',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        date_default_timezone_set('UTC');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->createWorkforceSchema();

        $role = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $company = Company::create(['name' => 'TZ Co']);
        $store = Store::create(['company_id' => $company->id, 'name' => 'Tienda TZ', 'slug' => 'tz']);
        $employee = Employee::create([
            'company_id' => $company->id,
            'full_name' => 'Empleado TZ',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($store->id);

        // Fichaje real: 15:53 Madrid el 7/11/2026 = 14:53 UTC
        $originUtc = CarbonImmutable::parse('2026-11-07T14:53:37Z');
        $outUtc = CarbonImmutable::parse('2026-11-07T18:00:00Z'); // 19:00 Madrid

        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'store_id' => $store->id,
            'employee_id' => $employee->id,
            'status' => WorkdayStatus::CLOSED,
            'timezone' => 'Europe/Madrid',
            'opened_at' => $originUtc,
            'closed_at' => $outUtc,
        ]);

        foreach ([
            [PunchType::CLOCK_IN, $originUtc],
            [PunchType::CLOCK_OUT, $outUtc],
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

        $row = app(WorkdayValidationAssembler::class)->buildRow(
            (int) $company->id,
            (int) $store->id,
            $employee,
            '2026-11-07',
            $workday->fresh(['punchEvents', 'corrections', 'employee']),
            null,
            null,
        );

        $this->assertSame('15:53', $row['punched']['clock_in_label']);
        $this->assertSame('19:00', $row['punched']['clock_out_label']);
        $this->assertStringStartsWith('2026-11-07T14:53:37', $row['punched']['clock_in']);
        $this->assertStringContainsString('15:53', $row['punched']['label']);
        $this->assertStringNotContainsString('14:53–', $row['punched']['label']);
    }

    public function test_ingest_iso_client_recorded_at_keeps_utc_instant(): void
    {
        config(['app.timezone' => 'UTC']);
        // Client envía toISOString() de 15:53 Madrid → 14:53Z
        $parsed = WorkforceDateTime::instant('2026-11-07T14:53:37.000Z');
        $this->assertNotNull($parsed);
        $this->assertSame('UTC', $parsed->timezoneName);
        $this->assertSame('15:53', $parsed->timezone('Europe/Madrid')->format('H:i'));
    }
}
