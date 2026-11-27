<?php

/**
 * Base aislada para probar el pago de horas.
 * Copia solo el esquema de la base habitual y no escribe en ella.
 *
 *   php scripts/build_hour_pay_demo.php
 */

use App\Models\BankAccount;
use App\Models\CashWallet;
use App\Models\Company;
use App\Models\Employee;
use App\Models\ExpenseCategory;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAdditionalHourCase;
use App\Models\WorkforceAdditionalHourDecision;
use App\Models\WorkforceAdditionalHourProposal;
use App\Models\WorkforceLaborPeriod;
use App\Services\Workforce\AdditionalHourClassificationService;
use App\Services\Workforce\HourBankService;
use App\Services\Workforce\LaborPolicyService;
use App\Workforce\AdditionalHourCaseStatus;
use App\Workforce\AdditionalHourClassification;
use App\Workforce\AdditionalHourDecisionType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

$path = $argv[1] ?? dirname(__DIR__).'/storage/app/workforce-hour-pay.sqlite';
$habitual = dirname(__DIR__).'/database/database.sqlite';
$habitualReal = realpath($habitual) ?: $habitual;
if (realpath($path) === $habitualReal || str_ends_with(rtrim($path, '/'), 'database/database.sqlite')) {
    fwrite(STDERR, "Abortado: no se puede usar la base habitual.\n");
    exit(1);
}
if (! is_file($habitual)) {
    fwrite(STDERR, "No encuentro la base habitual para copiar el esquema.\n");
    exit(1);
}

$before = filemtime($habitual);
@unlink($path);
touch($path);

exec('sqlite3 '.escapeshellarg($habitual).' .schema | grep -v sqlite_sequence | sqlite3 '.escapeshellarg($path), $schemaOut, $schemaCode);
if ($schemaCode !== 0) {
    fwrite(STDERR, "No se pudo copiar el esquema.\n");
    exit(1);
}
exec('sqlite3 '.escapeshellarg($habitual).' ".dump migrations" | grep "^INSERT" | sqlite3 '.escapeshellarg($path), $migrationOut, $migrationCode);
if ($migrationCode !== 0) {
    fwrite(STDERR, "No se pudo copiar el historial de migraciones.\n");
    exit(1);
}

putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE='.$path);
$_ENV['DB_CONNECTION'] = 'sqlite';
$_ENV['DB_DATABASE'] = $path;
$_SERVER['DB_CONNECTION'] = 'sqlite';
$_SERVER['DB_DATABASE'] = $path;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

if (filemtime($habitual) !== $before) {
    fwrite(STDERR, "Abortado: la base habitual cambió al arrancar.\n");
    exit(1);
}

config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $path,
]);
DB::purge('sqlite');
DB::reconnect('sqlite');

Artisan::call('migrate', [
    '--force' => true,
    '--path' => 'database/migrations/2026_11_27_193000_add_hour_settlements_and_employee_rate.php',
]);

$role = Role::query()->create([
    'key' => 'admin',
    'name' => 'Admin',
    'level' => 90,
    'permissions' => [],
]);
$company = Company::query()->create(['name' => 'Empresa Demo Pago']);
session(['company_id' => $company->id]);
$store = Store::query()->create([
    'company_id' => $company->id,
    'name' => 'Tienda Centro',
    'slug' => 'tienda-centro-pago',
]);
$user = User::query()->create([
    'company_id' => $company->id,
    'username' => 'demo.horaspago',
    'name' => 'Demo Horas Pago',
    'email' => 'demo.horaspago@example.com',
    'password' => Hash::make('demo-horas-pago'),
    'role_id' => $role->id,
    'is_active' => true,
]);
$employee = Employee::query()->create([
    'company_id' => $company->id,
    'full_name' => 'Karen Pago',
    'position' => 'Dependienta',
    'hours' => 40,
    'start_date' => '2026-01-01',
    'additional_hour_rate' => '12.50',
    'gross_salary' => 1800,
    'net_salary' => 1450,
]);
$employee->stores()->attach($store->id);

CashWallet::query()->create(['company_id' => $company->id, 'name' => 'Caja Centro']);
BankAccount::query()->create([
    'company_id' => $company->id,
    'store_id' => $store->id,
    'bank_name' => 'Banco Demo',
    'iban' => 'ES7921000813610123456789',
]);
ExpenseCategory::query()->create([
    'company_id' => $company->id,
    'name' => 'Sueldos',
    'sort_order' => 1,
]);

app(LaborPolicyService::class)->publish(
    $user,
    $company->id,
    null,
    null,
    ['hour_bank' => [
        'ordinary_full_time_weekly_hours' => 40,
        'eligible_classifications' => ['irregular_distribution'],
    ]],
    'Política demo de pago',
    CarbonImmutable::parse('2026-11-01', 'UTC'),
);

$period = WorkforceLaborPeriod::query()->create([
    'company_id' => $company->id,
    'period_type' => 'calendar_month',
    'period_key' => '2026-11',
    'starts_on' => '2026-11-01',
    'ends_on' => '2026-11-30',
    'status' => 'open',
    'closure_version' => 0,
]);
$case = WorkforceAdditionalHourCase::query()->create([
    'company_id' => $company->id,
    'employee_id' => $employee->id,
    'labor_period_id' => $period->id,
    'period_type' => 'calendar_month',
    'period_key' => '2026-11',
    'status' => AdditionalHourCaseStatus::AUTHORIZED,
    'lock_version' => 1,
    'authorized_seconds' => 7200,
    'candidate_seconds' => 7200,
    'diff_seconds' => 7200,
    'store_ids' => [$store->id],
    'detected_at' => now(),
    'decided_at' => now(),
]);
$proposal = WorkforceAdditionalHourProposal::query()->create([
    'company_id' => $company->id,
    'employee_id' => $employee->id,
    'case_id' => $case->id,
    'labor_period_id' => $period->id,
    'period_type' => 'calendar_month',
    'period_key' => '2026-11',
    'proposal_version' => 1,
    'is_current' => true,
    'contractual_seconds' => 160 * 3600,
    'computable_seconds' => 162 * 3600,
    'candidate_seconds' => 7200,
    'diff_seconds' => 7200,
    'status' => AdditionalHourCaseStatus::AUTHORIZED,
    'classification' => AdditionalHourClassification::PENDING,
    'source_fingerprint' => hash('sha256', 'demo-pay-'.Str::uuid()),
    'store_ids' => [$store->id],
    'attribution_reliable' => true,
    'detected_at' => now(),
]);
$decision = WorkforceAdditionalHourDecision::query()->create([
    'company_id' => $company->id,
    'employee_id' => $employee->id,
    'case_id' => $case->id,
    'proposal_id' => $proposal->id,
    'labor_period_id' => $period->id,
    'decision_type' => AdditionalHourDecisionType::AUTHORIZE,
    'resulting_status' => AdditionalHourCaseStatus::AUTHORIZED,
    'proposed_seconds' => 7200,
    'authorized_seconds' => 7200,
    'classification' => AdditionalHourClassification::PENDING,
    'reason' => 'Dos horas reconocidas para la demo',
    'decided_by' => $user->id,
    'decided_at' => now(),
    'case_lock_version' => 1,
    'proposal_version' => 1,
    'source_fingerprint' => $proposal->source_fingerprint,
    'snapshot' => ['store_ids' => [$store->id]],
]);
$case->current_proposal_id = $proposal->id;
$case->current_decision_id = $decision->id;
$case->save();

app(AdditionalHourClassificationService::class)->classify(
    $decision,
    $user,
    AdditionalHourClassification::IRREGULAR_DISTRIBUTION,
    true,
    'Distribución irregular apta para la demo',
);
app(HourBankService::class)->creditFromDecision(
    $decision->fresh(),
    $user,
    7200,
    'Acreditación demo',
    'demo-credit-karen',
);

if (filemtime($habitual) !== $before) {
    fwrite(STDERR, "Abortado: la base habitual cambió durante la demo.\n");
    exit(1);
}

echo "Demo lista en {$path}\n";
echo "Usuario demo.horaspago / demo-horas-pago\n";
echo "Karen Pago: 2:00 disponibles, precio habitual 12,50 €\n";
