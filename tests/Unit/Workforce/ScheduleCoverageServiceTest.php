<?php

namespace Tests\Unit\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Services\Workforce\ScheduleCoverageService;
use App\Services\Workforce\SchedulePlanService;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkforceAbsenceTypeSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class ScheduleCoverageServiceTest extends TestCase
{
    use CreatesWorkforceSchema;

    public function test_unjustified_absence_does_not_cover_obligation(): void
    {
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
        $company = Company::create(['name' => 'Co']);
        session(['company_id' => $company->id]);
        $store = Store::create(['company_id' => $company->id, 'name' => 'S', 'slug' => 's']);
        $employee = Employee::create([
            'company_id' => $company->id,
            'full_name' => 'Baja',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $employee->stores()->attach($store->id);
        $admin = User::create([
            'company_id' => $company->id,
            'username' => 'adm_'.Str::random(4),
            'name' => 'A',
            'email' => Str::random(4).'@t.local',
            'password' => Hash::make('x'),
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        (new WorkforceAbsenceTypeSeeder())->run();

        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($store, $week, $admin)['draft'];
        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $employee->id,
            'slots' => [['starts_at' => '2026-11-02 09:00:00', 'ends_at' => '2026-11-02 17:00:00']],
        ], $admin);

        $type = WorkforceAbsenceType::query()->where('code', 'unjustified_absence')->firstOrFail();
        app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-03',
            'ends_on' => '2026-11-03',
            'coverage_mode' => 'day',
            'covered_minutes' => 480,
        ], $admin);

        $summary = app(ScheduleCoverageService::class)->summarizeEmployeeWeek(
            $employee,
            $draft->fresh(['shifts.slots', 'absences.type']),
            $week,
            $week->addDays(6),
        );

        $this->assertSame(480, $summary['planned_work_minutes']);
        $this->assertLessThan(0, $summary['planned_delta_minutes']);
        $this->assertSame(0, $summary['justified_absence_minutes']);
        $this->assertGreaterThan(0, $summary['unjustified_minutes']);
        $this->assertFalse($summary['labor_policy_final']);
    }
}
