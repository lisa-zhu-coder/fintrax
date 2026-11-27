<?php

/**
 * Demo aislada: Karen Demo — horas adicionales → bolsa → compensación desde Horarios.
 *
 * NO toca database/database.sqlite ni datos reales.
 * Usa servicios reales (balance, detección, autorización, clasificación, crédito, planificación).
 *
 * Uso:
 *   php scripts/build_karen_demo_hour_bank.php
 *   php scripts/build_karen_demo_hour_bank.php --stage=detected|ready|published|consumed
 *   php scripts/build_karen_demo_hour_bank.php /ruta/custom.sqlite --stage=ready
 *
 * Servir (sin cambiar .env):
 *   DB_CONNECTION=sqlite DB_DATABASE="…/storage/app/karen-demo-hour-bank.sqlite" \
 *     APP_ENV=local php artisan serve --host=127.0.0.1 --port=8016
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
use App\Services\Workforce\AdditionalHourAuthorizationService;
use App\Services\Workforce\AdditionalHourClassificationService;
use App\Services\Workforce\AdditionalHourDetectionService;
use App\Services\Workforce\ContractProfileService;
use App\Services\Workforce\HourBankService;
use App\Services\Workforce\LaborPolicyService;
use App\Services\Workforce\MonthlyLaborBalanceService;
use App\Services\Workforce\ScheduleCompensationService;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\SchedulePublishService;
use App\Workforce\AdditionalHourClassification;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\HourBankReservationStatus;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkforceAbsenceTypeSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Workforce\CreatesWorkforceSchema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

if (! app()->environment(['local', 'testing'])) {
    fwrite(STDERR, "Abortado: solo local/testing.\n");
    exit(1);
}

$args = array_values(array_filter($argv, fn ($a, $i) => $i > 0 && ! str_starts_with((string) $a, '--'), ARRAY_FILTER_USE_BOTH));
$stage = 'ready';
foreach ($argv as $arg) {
    if (str_starts_with((string) $arg, '--stage=')) {
        $stage = substr((string) $arg, 8);
    }
}
if (! in_array($stage, ['detected', 'ready', 'published', 'consumed'], true)) {
    fwrite(STDERR, "Stage inválido. Usa detected|ready|published|consumed.\n");
    exit(1);
}

$path = $args[0] ?? storage_path('app/karen-demo-hour-bank.sqlite');
$realDefault = realpath(database_path('database.sqlite')) ?: database_path('database.sqlite');
$realPath = $path;
if (is_file($path)) {
    $realPath = realpath($path) ?: $path;
}
if ($realPath === $realDefault || str_ends_with(rtrim($path, '/'), 'database/database.sqlite')) {
    fwrite(STDERR, "Abortado: no se puede sobrescribir la base habitual (database.sqlite).\n");
    exit(1);
}

@unlink($path);
touch($path);

config([
    'app.env' => 'local',
    'app.key' => config('app.key') ?: 'base64:'.base64_encode(random_bytes(32)),
    'app.timezone' => 'Europe/Madrid',
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $path,
]);
DB::purge('sqlite');
DB::reconnect('sqlite');

$schema = new class {
    use CreatesWorkforceSchema;

    public function run(): void
    {
        $this->createWorkforceSchema();
    }
};
$schema->run();
(new WorkforceAbsenceTypeSeeder())->run();

// Stub mínimo para no romper el dashboard si se visita por error.
if (! Schema::hasTable('financial_entries')) {
    Schema::create('financial_entries', function ($table) {
        $table->id();
        $table->unsignedBigInteger('company_id')->nullable();
        $table->unsignedBigInteger('store_id')->nullable();
        $table->string('type')->nullable();
        $table->decimal('amount', 12, 2)->default(0);
        $table->date('date')->nullable();
        $table->string('reporting_month', 7)->nullable();
        $table->text('description')->nullable();
        $table->timestamp('deleted_at')->nullable();
        $table->timestamps();
    });
}

$role = Role::create([
    'key' => 'admin',
    'name' => 'Admin',
    'level' => 90,
    'permissions' => [],
]);

$company = Company::create(['name' => 'Empresa Demo Bolsa']);
session(['company_id' => $company->id]);
$store = Store::create([
    'company_id' => $company->id,
    'name' => 'Tienda Demo Compensaciones',
    'slug' => 'tienda-demo-compensaciones',
]);

$admin = User::create([
    'company_id' => $company->id,
    'username' => 'demo.karen.bolsa',
    'name' => 'Demo Karen Bolsa',
    'email' => 'demo.karen.bolsa@example.test',
    'password' => Hash::make('demo-karen-bolsa'),
    'role_id' => $role->id,
    'is_active' => true,
]);
$admin->stores()->attach([$store->id]);

$karen = Employee::create([
    'company_id' => $company->id,
    'full_name' => 'Karen Demo',
    'hours' => 40,
    // Ventana semanal: 5 laborables → 40 h contractuales en noviembre.
    'start_date' => '2026-11-02',
    'end_date' => '2026-11-06',
    'dni' => 'DEMO-KAREN-BOLSA',
    'position' => 'Demo bolsa de horas',
]);
$karen->stores()->attach([$store->id]);

$profile = WorkforceContractProfile::create([
    'company_id' => $company->id,
    'name' => '40h semanales demo',
    'code' => 'demo40',
    'weekly_hours' => 40,
    'schedule_type' => 'weekly_hours',
    'is_active' => true,
    'created_by' => $admin->id,
]);
app(ContractProfileService::class)->assignToEmployee($admin, $karen, $profile, [
    'valid_from' => '2026-01-01',
]);

/**
 * Semana 1 (02–06/11): 42 h computables validadas.
 * Lun–Jue 8 h + Vie 10 h = 42 h. Contractual ventana = 40 h → +2 h candidatas.
 */
$week1 = [
    '2026-11-02' => 8,
    '2026-11-03' => 8,
    '2026-11-04' => 8,
    '2026-11-05' => 8,
    '2026-11-06' => 10,
];
foreach ($week1 as $date => $hours) {
    $seconds = $hours * 3600;
    $workday = WorkforceWorkday::create([
        'uuid' => (string) Str::uuid(),
        'company_id' => $company->id,
        'store_id' => $store->id,
        'employee_id' => $karen->id,
        'status' => WorkdayStatus::CLOSED,
        'opened_at' => CarbonImmutable::parse($date.' 09:00:00', 'Europe/Madrid'),
        'closed_at' => CarbonImmutable::parse($date.' 09:00:00', 'Europe/Madrid')->addSeconds($seconds),
        'timezone' => 'Europe/Madrid',
    ]);
    WorkforceWorkdayValidation::create([
        'uuid' => (string) Str::uuid(),
        'company_id' => $company->id,
        'store_id' => $store->id,
        'employee_id' => $karen->id,
        'work_date' => $date,
        'workday_id' => $workday->id,
        'status' => ValidationStatus::RECONCILED,
        'duration_seconds' => $seconds,
        'reconciled_at' => now(),
        'reconciled_by' => $admin->id,
        'lock_version' => 1,
    ]);
    WorkforceDailyLaborResult::create([
        'company_id' => $company->id,
        'store_id' => $store->id,
        'employee_id' => $karen->id,
        'work_date' => $date,
        'workday_id' => $workday->id,
        'computable_seconds' => $seconds,
        'elapsed_seconds' => $seconds,
        'planned_work_seconds' => min($seconds, 8 * 3600),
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

app(LaborPolicyService::class)->publish(
    $admin,
    (int) $company->id,
    null,
    null,
    [
        'hour_bank' => [
            'ordinary_full_time_weekly_hours' => 40,
            'eligible_classifications' => [
                AdditionalHourClassification::IRREGULAR_DISTRIBUTION,
            ],
        ],
    ],
    'Política de prueba: la jornada completa es 40 h. La distribución irregular puede compensarse con descanso. Las complementarias no aplican. Las extraordinarias quedan fuera de la bolsa.',
    CarbonImmutable::parse('2026-01-01', 'UTC'),
);

$balances = app(MonthlyLaborBalanceService::class);
$detection = app(AdditionalHourDetectionService::class);
$authorization = app(AdditionalHourAuthorizationService::class);
$classification = app(AdditionalHourClassificationService::class);
$hourBank = app(HourBankService::class);
$plans = app(SchedulePlanService::class);

$balance = $balances->calculate($karen->fresh(), '2026-11-01', $admin, true);
$case = $detection->syncFromBalance($balance, $admin, true);

if ((int) $case->candidate_seconds !== 2 * 3600) {
    fwrite(STDERR, sprintf(
        "Esperado candidato 2h; obtenido %ss (contractual=%s computable=%s diff=%s).\n",
        $case->candidate_seconds,
        $balance->contractual_seconds,
        $balance->computable_seconds,
        $balance->diff_computable_vs_contractual_seconds
    ));
    exit(1);
}

if ($stage === 'detected') {
    $finalBank = $hourBank->balanceFor((int) $company->id, (int) $karen->id);
    $meta = [
        'sqlite' => $path,
        'stage' => $stage,
        'company_id' => $company->id,
        'store_id' => $store->id,
        'employee_id' => $karen->id,
        'case_id' => $case->fresh()->id,
        'week1' => '2026-11-02 → 2026-11-06 (42 h validadas, pendientes de reconocer)',
        'balance_available' => $finalBank['available_seconds'],
        'balance_reserved' => $finalBank['reserved_seconds'],
        'balance_consumed' => $finalBank['consumed_seconds'],
        'login' => [
            'user' => 'demo.karen.bolsa',
            'pass' => 'demo-karen-bolsa',
        ],
        'urls' => [
            'hour_bank' => '/workforce/hour-bank/employees/'.$karen->id,
            'hour_bank_index' => '/workforce/hour-bank',
            'time_control' => '/workforce/time-control/employees?period=month&month=2026-11&employee_id='.$karen->id,
        ],
    ];
    file_put_contents(storage_path('app/karen-demo-hour-bank.meta.json'), json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    echo "OK demo Karen Bolsa generada\n";
    echo "sqlite={$path}\nstage=detected case_id={$case->id} candidate={$case->candidate_seconds}\n";
    echo "user=demo.karen.bolsa\npass=demo-karen-bolsa\n";
    exit(0);
}

$decision = $authorization->authorize(
    $case->fresh(),
    $admin,
    2 * 3600,
    'Autorización demo +2 h (semana 42 h vs contrato 40 h)',
    false,
    (int) $case->lock_version,
    'demo-karen-auth-2h',
);

$classification->classify(
    $decision->fresh(),
    $admin,
    AdditionalHourClassification::IRREGULAR_DISTRIBUTION,
    true,
    'Distribución irregular de prueba: 2 h por encima de 40 h, compensables con descanso según la política vigente. No son complementarias.',
);

$hourBank->creditFromDecision(
    $decision->fresh(),
    $admin,
    2 * 3600,
    'Acreditación demo 2 h desde autorización',
    'demo-karen-credit-2h',
);

$bankAfterCredit = $hourBank->balanceFor((int) $company->id, (int) $karen->id);
if ((int) $bankAfterCredit['available_seconds'] !== 2 * 3600) {
    fwrite(STDERR, "Saldo disponible esperado 2h tras crédito.\n");
    exit(1);
}

// Ampliar contrato activo para poder planificar la semana de compensación en diciembre.
$karen->update([
    'end_date' => '2026-12-31',
]);

/**
 * Semana 2 (07–13/12): planificada 38 h (sin vacaciones).
 * Propuesta de compensación 2 h desde Horarios.
 */
$week2 = '2026-12-07'; // lunes
$monday = CarbonImmutable::parse($week2, 'Europe/Madrid');
$draft = $plans->getOrCreateDraft($store, $monday, $admin)['draft'];
$dailyMinutes = [8 * 60, 8 * 60, 8 * 60, 8 * 60, 6 * 60]; // 38 h
foreach ($dailyMinutes as $i => $mins) {
    $day = $monday->addDays($i);
    $end = CarbonImmutable::parse($day->toDateString().' 09:00:00', 'Europe/Madrid')->addMinutes($mins);
    $plans->createShift($draft, [
        'employee_id' => $karen->id,
        'slots' => [[
            'starts_at' => $day->toDateString().' 09:00:00',
            'ends_at' => $end->format('Y-m-d H:i:s'),
        ]],
    ], $admin);
}
$draft = $draft->fresh(['shifts.slots', 'absences.type', 'plan']);

$proposals = app(ScheduleCompensationService::class)->proposeForDraftWeek(
    $store,
    $draft,
    $monday,
    $monday->addDays(6),
    collect([$karen->fresh()]),
);
$proposal = $proposals[0] ?? null;
if (! $proposal || (int) ($proposal['proposed_seconds'] ?? 0) !== 2 * 3600) {
    fwrite(STDERR, 'No se detectó propuesta de compensación de 2 h en la semana planificada.'."\n");
    exit(1);
}

$publishedInfo = null;
$consumeInfo = null;

if (in_array($stage, ['published', 'consumed'], true)) {
    $key = $proposal['key'];
    $result = app(SchedulePublishService::class)->publishMany(
        $store,
        [$week2],
        $admin,
        (string) Str::uuid(),
        [],
        'Publicación demo compensación Karen',
        [$key => 'accept'],
    );
    $publishedInfo = $result;
    $bank = $hourBank->balanceFor((int) $company->id, (int) $karen->id);
    if ((int) $bank['reserved_seconds'] !== 2 * 3600 || (int) $bank['available_seconds'] !== 0) {
        fwrite(STDERR, "Tras publicar se esperaba disponible=0 reservado=2h.\n");
        exit(1);
    }
}

if ($stage === 'consumed') {
    $reservation = DB::table('workforce_hour_bank_reservations')
        ->where('employee_id', $karen->id)
        ->where('status', HourBankReservationStatus::RESERVED)
        ->orderByDesc('id')
        ->first();
    if (! $reservation) {
        fwrite(STDERR, "No hay reserva abierta para consumir.\n");
        exit(1);
    }
    // Evidencia autorizada: jornadas reconciliadas de la semana planificada (38 h).
    foreach ($dailyMinutes as $i => $mins) {
        $date = $monday->addDays($i)->toDateString();
        WorkforceWorkdayValidation::query()->updateOrCreate(
            [
                'company_id' => $company->id,
                'store_id' => $store->id,
                'employee_id' => $karen->id,
                'work_date' => $date,
            ],
            [
                'uuid' => (string) Str::uuid(),
                'status' => ValidationStatus::RECONCILED,
                'duration_seconds' => $mins * 60,
                'reconciled_at' => now(),
                'reconciled_by' => $admin->id,
                'incident_flags' => [],
                'lock_version' => 1,
            ]
        );
    }
    $consumeInfo = app(ScheduleCompensationService::class)->tryConsumeAfterValidation(
        \App\Models\WorkforceHourBankReservation::query()->findOrFail($reservation->id),
        $admin,
        true, // confirmación humana explícita de disfrute (demo)
    );
    if (! ($consumeInfo['consumed'] ?? false)) {
        // Fallback UI-equivalent: consumo manual con evidencia.
        $hourBank->consume(
            \App\Models\WorkforceHourBankReservation::query()->findOrFail($reservation->id),
            $admin,
            'Consumo demo: disfrute de reducción de jornada confirmado',
            ['summary' => 'Confirmación demo de disfrute 2 h'],
            'demo-karen-consume-2h',
        );
        $consumeInfo = ['consumed' => true, 'reason' => 'manual_consume_fallback'];
    }
}

$finalBank = $hourBank->balanceFor((int) $company->id, (int) $karen->id);
$expenses = (int) DB::table('expenses')->count();
$payrolls = (int) DB::table('payrolls')->count();
$overtime = (int) DB::table('overtime_records')->count();

$meta = [
    'sqlite' => $path,
    'stage' => $stage,
    'company_id' => $company->id,
    'store_id' => $store->id,
    'employee_id' => $karen->id,
    'case_id' => $case->fresh()->id,
    'decision_id' => $decision->fresh()->id,
    'week1' => '2026-11-02 → 2026-11-06 (42 h validadas)',
    'week2' => $week2.' (38 h planificadas)',
    'balance_available' => $finalBank['available_seconds'],
    'balance_reserved' => $finalBank['reserved_seconds'],
    'balance_consumed' => $finalBank['consumed_seconds'],
    'side_effects' => compact('expenses', 'payrolls', 'overtime'),
    'proposal' => $proposal['message'] ?? null,
    'login' => [
        'user' => 'demo.karen.bolsa',
        'pass' => 'demo-karen-bolsa',
    ],
    'urls' => [
        'additional_hours' => '/workforce/additional-hours/'.$case->id,
        'hour_bank' => '/workforce/hour-bank/employees/'.$karen->id,
        'schedules' => '/workforce/schedules?store_id='.$store->id.'&week='.$week2,
    ],
];

file_put_contents(
    storage_path('app/karen-demo-hour-bank.meta.json'),
    json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
);

echo "OK demo Karen Bolsa generada\n";
echo "sqlite={$path}\n";
echo "stage={$stage}\n";
echo "user=demo.karen.bolsa\n";
echo "pass=demo-karen-bolsa\n";
echo "company={$company->name} id={$company->id}\n";
echo "store={$store->name} id={$store->id}\n";
echo "employee=Karen Demo id={$karen->id}\n";
echo "case_id={$case->id}\n";
echo "available={$finalBank['available_seconds']}s reserved={$finalBank['reserved_seconds']}s consumed={$finalBank['consumed_seconds']}s\n";
echo "expenses={$expenses} payrolls={$payrolls} overtime={$overtime}\n";
echo "serve=\n";
echo "  DB_CONNECTION=sqlite DB_DATABASE=\"{$path}\" APP_ENV=local php artisan serve --host=127.0.0.1 --port=8016\n";
echo "open=\n";
echo "  http://127.0.0.1:8016{$meta['urls']['additional_hours']}\n";
echo "  http://127.0.0.1:8016{$meta['urls']['hour_bank']}\n";
echo "  http://127.0.0.1:8016{$meta['urls']['schedules']}\n";
