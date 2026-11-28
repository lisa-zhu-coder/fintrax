<?php

/**
 * Construye una SQLite temporal aislada (schema Workforce + escenario 160/166)
 * usando el motor real de balance + detección. No toca producción ni la DB habitual.
 *
 * Uso:
 *   php scripts/build_additional_hours_capture_db.php [/tmp/fintrax-additional-hours-capture.sqlite]
 */

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\AdditionalHourDetectionService;
use App\Services\Workforce\ContractProfileService;
use App\Services\Workforce\MonthlyLaborBalanceService;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Workforce\CreatesWorkforceSchema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$path = $argv[1] ?? '/tmp/fintrax-additional-hours-capture.sqlite';
@unlink($path);
@unlink($path.'.meta.json');
touch($path);

config([
    'app.env' => 'local',
    'app.key' => config('app.key') ?: 'base64:'.base64_encode(random_bytes(32)),
    'app.timezone' => 'Europe/Madrid',
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $path,
]);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\DB::reconnect('sqlite');
date_default_timezone_set('Europe/Madrid');

$schema = new class {
    use CreatesWorkforceSchema;

    public function run(): void
    {
        $this->createWorkforceSchema();
    }
};
$schema->run();

$role = Role::create([
    'key' => 'admin',
    'name' => 'Admin',
    'level' => 90,
    'permissions' => [
        'hr.workforce_additional_hours.view' => true,
        'hr.workforce_additional_hours.review' => true,
        'hr.workforce_additional_hours.authorize' => true,
        'hr.workforce_validations.view' => true,
        'hr.workforce_monthly_balances.view' => true,
    ],
]);

$company = Company::create(['name' => 'Empresa Validación 4.4.4']);
$store1 = Store::create(['company_id' => $company->id, 'name' => 'Tienda Centro', 'slug' => 'tienda-centro']);
$store2 = Store::create(['company_id' => $company->id, 'name' => 'Tienda Norte', 'slug' => 'tienda-norte']);
session(['company_id' => $company->id]);

$admin = User::create([
    'company_id' => $company->id,
    'username' => 'demo.capturas',
    'name' => 'Demo Capturas',
    'email' => 'demo.capturas@example.test',
    'password' => Hash::make('demo-capturas-444'),
    'role_id' => $role->id,
    'is_active' => true,
]);
$admin->stores()->attach([$store1->id, $store2->id]);

$employee = Employee::create([
    'company_id' => $company->id,
    'full_name' => 'Ana Validación 160/166',
    'position' => 'Validación',
    'hours' => 40,
    'start_date' => '2026-11-02',
    'end_date' => '2026-11-27',
    'dni' => 'VAL444A',
]);
$employee->stores()->attach([$store1->id, $store2->id]);

$profile = WorkforceContractProfile::create([
    'company_id' => $company->id,
    'name' => '40h variable validación',
    'weekly_hours' => 40,
    'schedule_type' => 'weekly_hours',
    'is_active' => true,
    'created_by' => $admin->id,
]);
app(ContractProfileService::class)->assignToEmployee($admin, $employee, $profile, [
    'valid_from' => '2026-01-01',
]);

$weekdays = [];
for ($d = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid'); $d->lte(CarbonImmutable::parse('2026-11-27', 'Europe/Madrid')); $d = $d->addDay()) {
    if ($d->dayOfWeekIso <= 5) {
        $weekdays[] = $d->toDateString();
    }
}

foreach ($weekdays as $i => $date) {
    $hours = $i < 14 ? 8 : 9; // 14×8 + 6×9 = 166h
    $store = $i % 2 === 0 ? $store1 : $store2;
    $computable = $hours * 3600;

    $workday = WorkforceWorkday::create([
        'uuid' => (string) Str::uuid(),
        'company_id' => $company->id,
        'store_id' => $store->id,
        'employee_id' => $employee->id,
        'status' => WorkdayStatus::CLOSED,
        'opened_at' => CarbonImmutable::parse($date.' 09:00:00', 'Europe/Madrid'),
        'closed_at' => CarbonImmutable::parse($date.' 19:00:00', 'Europe/Madrid'),
        'timezone' => 'Europe/Madrid',
    ]);

    WorkforceWorkdayValidation::create([
        'uuid' => (string) Str::uuid(),
        'company_id' => $company->id,
        'store_id' => $store->id,
        'employee_id' => $employee->id,
        'work_date' => $date,
        'workday_id' => $workday->id,
        'status' => ValidationStatus::RECONCILED,
        'duration_seconds' => $computable,
        'reconciled_at' => now(),
        'reconciled_by' => $admin->id,
    ]);

    WorkforceDailyLaborResult::create([
        'company_id' => $company->id,
        'store_id' => $store->id,
        'employee_id' => $employee->id,
        'work_date' => $date,
        'workday_id' => $workday->id,
        'computable_seconds' => $computable,
        'elapsed_seconds' => $computable,
        'planned_work_seconds' => $computable,
        'contractual_daily_seconds' => 8 * 3600,
        'status' => DailyLaborResultStatus::READY,
        'is_current' => true,
        'validation_reconciled' => true,
        'hours_consolidated' => true,
        'calculation_version' => 1,
        'algorithm_version' => 1,
        'calculated_at' => now(),
    ]);
}

$balances = app(MonthlyLaborBalanceService::class);
$balance = $balances->calculate($employee->fresh(), '2026-11-01', $admin, true);
$case = app(AdditionalHourDetectionService::class)->syncFromBalance($balance, $admin, true);

file_put_contents($path.'.meta.json', json_encode([
    'db' => $path,
    'engine' => 'MonthlyLaborBalanceService+AdditionalHourDetectionService',
    'case_id' => $case->id,
    'company_id' => $company->id,
    'employee' => $employee->full_name,
    'username' => 'demo.capturas',
    'password' => 'demo-capturas-444',
    'month' => '2026-11',
    'contractual_hours' => ((int) $balance->contractual_seconds) / 3600,
    'computable_hours' => ((int) $balance->computable_seconds) / 3600,
    'candidate_hours' => ((int) $case->candidate_seconds) / 3600,
    'diff_hours' => ((int) $case->diff_seconds) / 3600,
    'store_ids' => $case->store_ids,
    'status' => $case->status,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

echo "DB={$path}\n";
echo "CASE={$case->id}\n";
echo "USER=demo.capturas\n";
echo "PASS=demo-capturas-444\n";
echo 'CONTRACTUAL='.(((int) $balance->contractual_seconds) / 3600)."h\n";
echo 'COMPUTABLE='.(((int) $balance->computable_seconds) / 3600)."h\n";
echo 'CANDIDATE='.(((int) $case->candidate_seconds) / 3600)."h\n";
echo "STATUS={$case->status}\n";
