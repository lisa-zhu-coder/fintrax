<?php

/**
 * SQLite aislada para capturas UI compensaciones desde Horarios (4.5.2). No toca producción.
 */

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Services\Workforce\HourBankService;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\SchedulePublishService;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkforceAbsenceTypeSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Workforce\CreatesWorkforceSchema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$path = $argv[1] ?? storage_path('app/schedule-compensation-452.sqlite');
@unlink($path);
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

$schema = new class {
    use CreatesWorkforceSchema;

    public function run(): void
    {
        $this->createWorkforceSchema();
    }
};
$schema->run();
(new WorkforceAbsenceTypeSeeder())->run();

$role = Role::create([
    'key' => 'admin',
    'name' => 'Admin',
    'level' => 90,
    'permissions' => [
        'hr.workforce_schedules.view' => true,
        'hr.workforce_schedules.edit' => true,
        'hr.workforce_hour_bank.view' => true,
        'hr.workforce_hour_bank.reserve' => true,
        'hr.workforce_hour_bank.consume' => true,
        'hr.workforce_hour_bank.credit' => true,
        'hr.workforce_hour_bank.adjust' => true,
    ],
]);

$company = Company::create(['name' => 'Empresa Validación Compensaciones']);
session(['company_id' => $company->id]);
$store = Store::create(['company_id' => $company->id, 'name' => 'Tienda Centro', 'slug' => 'centro-452']);

$admin = User::create([
    'company_id' => $company->id,
    'username' => 'demo.comp452',
    'name' => 'Demo Compensaciones',
    'email' => 'demo.comp452@example.test',
    'password' => Hash::make('demo-comp-452'),
    'role_id' => $role->id,
    'is_active' => true,
]);
$admin->stores()->attach([$store->id]);

$karen = Employee::create([
    'company_id' => $company->id,
    'full_name' => 'Karen Compensa',
    'hours' => 40,
    'start_date' => '2026-01-01',
]);
$karen->stores()->attach([$store->id]);

$maria = Employee::create([
    'company_id' => $company->id,
    'full_name' => 'María Sin Déficit',
    'hours' => 40,
    'start_date' => '2026-01-01',
]);
$maria->stores()->attach([$store->id]);

$laura = Employee::create([
    'company_id' => $company->id,
    'full_name' => 'Laura Revisión',
    'hours' => 40,
    'start_date' => '2026-01-01',
]);
$laura->stores()->attach([$store->id]);

$hourBank = app(HourBankService::class);
$hourBank->adjust($karen, $admin, 2 * 3600, 'Crédito demo 2h compensables');
$hourBank->adjust($laura, $admin, 3600, 'Crédito demo 1h compensable');

$plans = app(SchedulePlanService::class);
$week = '2026-11-30';
$monday = CarbonImmutable::parse($week, 'Europe/Madrid');

$planWeek = function (Employee $employee, float $hours) use ($plans, $store, $admin, $monday) {
    $draft = $plans->getOrCreateDraft($store, $monday, $admin)['draft'];
    $minutes = (int) round($hours * 60);
    $perDay = intdiv($minutes, 5);
    $remainder = $minutes - ($perDay * 5);
    $daily = array_fill(0, 5, $perDay);
    for ($i = 0; $i < $remainder; $i++) {
        $daily[$i]++;
    }
    foreach ($daily as $i => $mins) {
        if ($mins <= 0) {
            continue;
        }
        $day = $monday->addDays($i);
        $endHour = 9 + ($mins / 60);
        $endH = (int) floor($endHour);
        $endM = (int) round(($endHour - $endH) * 60);
        $plans->createShift($draft, [
            'employee_id' => $employee->id,
            'slots' => [[
                'starts_at' => $day->toDateString().' 09:00:00',
                'ends_at' => $day->toDateString().sprintf(' %02d:%02d:00', $endH, $endM),
            ]],
        ], $admin);
    }
};

$planWeek($karen, 38);
$planWeek($maria, 40);
$planWeek($laura, 39);

echo "OK sqlite={$path}\n";
echo "login=demo.comp452 / demo-comp-452\n";
echo "store_id={$store->id} week={$week}\n";
echo "company_id={$company->id}\n";
