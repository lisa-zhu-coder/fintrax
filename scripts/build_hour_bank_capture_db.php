<?php

/**
 * SQLite aislada para capturas UI Bolsa de horas (4.5.1). No toca producción.
 */

use App\Models\Company;
use App\Models\Employee;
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
use Illuminate\Support\Facades\Hash;
use Tests\Workforce\CreatesWorkforceSchema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$path = $argv[1] ?? '/tmp/fintrax-hour-bank-capture.sqlite';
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

$role = Role::create([
    'key' => 'admin',
    'name' => 'Admin',
    'level' => 90,
    'permissions' => [
        'hr.workforce_hour_bank.view' => true,
        'hr.workforce_hour_bank.credit' => true,
        'hr.workforce_hour_bank.reserve' => true,
        'hr.workforce_hour_bank.consume' => true,
        'hr.workforce_hour_bank.adjust' => true,
        'hr.workforce_additional_hours.view' => true,
    ],
]);

$company = Company::create(['name' => 'Empresa Validación Bolsa']);
session(['company_id' => $company->id]);
$store1 = Store::create(['company_id' => $company->id, 'name' => 'Tienda Centro', 'slug' => 'centro']);
$store2 = Store::create(['company_id' => $company->id, 'name' => 'Tienda Norte', 'slug' => 'norte']);

$admin = User::create([
    'company_id' => $company->id,
    'username' => 'demo.bolsa',
    'name' => 'Demo Bolsa',
    'email' => 'demo.bolsa@example.test',
    'password' => Hash::make('demo-bolsa-451'),
    'role_id' => $role->id,
    'is_active' => true,
]);
$admin->stores()->attach([$store1->id, $store2->id]);

$employee = Employee::create([
    'company_id' => $company->id,
    'full_name' => 'Ana Bolsa 160/166',
    'hours' => 40,
    'start_date' => '2026-11-01',
]);
$employee->stores()->attach([$store1->id, $store2->id]);

$period = WorkforceLaborPeriod::create([
    'company_id' => $company->id,
    'period_type' => 'calendar_month',
    'period_key' => '2026-11',
    'starts_on' => '2026-11-01',
    'ends_on' => '2026-11-30',
    'status' => 'open',
    'closure_version' => 0,
]);

$case = WorkforceAdditionalHourCase::create([
    'company_id' => $company->id,
    'employee_id' => $employee->id,
    'labor_period_id' => $period->id,
    'period_type' => 'calendar_month',
    'period_key' => '2026-11',
    'status' => AdditionalHourCaseStatus::AUTHORIZED,
    'lock_version' => 2,
    'authorized_seconds' => 6 * 3600,
    'candidate_seconds' => 6 * 3600,
    'diff_seconds' => 6 * 3600,
    'store_ids' => [$store1->id, $store2->id],
    'detected_at' => now(),
    'decided_at' => now(),
]);

$proposal = WorkforceAdditionalHourProposal::create([
    'company_id' => $company->id,
    'employee_id' => $employee->id,
    'case_id' => $case->id,
    'labor_period_id' => $period->id,
    'period_type' => 'calendar_month',
    'period_key' => '2026-11',
    'proposal_version' => 1,
    'is_current' => true,
    'contractual_seconds' => 160 * 3600,
    'computable_seconds' => 166 * 3600,
    'candidate_seconds' => 6 * 3600,
    'diff_seconds' => 6 * 3600,
    'status' => AdditionalHourCaseStatus::AUTHORIZED,
    'classification' => AdditionalHourClassification::PENDING,
    'source_fingerprint' => hash('sha256', 'bolsa-capture'),
    'store_ids' => [$store1->id, $store2->id],
    'attribution_reliable' => true,
    'detected_at' => now(),
]);

$decision = WorkforceAdditionalHourDecision::create([
    'company_id' => $company->id,
    'employee_id' => $employee->id,
    'case_id' => $case->id,
    'proposal_id' => $proposal->id,
    'labor_period_id' => $period->id,
    'decision_type' => AdditionalHourDecisionType::AUTHORIZE,
    'resulting_status' => AdditionalHourCaseStatus::AUTHORIZED,
    'proposed_seconds' => 6 * 3600,
    'authorized_seconds' => 6 * 3600,
    'classification' => AdditionalHourClassification::PENDING,
    'reason' => 'Autorización completa +6h',
    'decided_by' => $admin->id,
    'decided_at' => now(),
    'source_fingerprint' => $proposal->source_fingerprint,
    'snapshot' => ['store_ids' => [$store1->id, $store2->id]],
]);
$case->update(['current_proposal_id' => $proposal->id, 'current_decision_id' => $decision->id]);

app(LaborPolicyService::class)->publish(
    $admin,
    (int) $company->id,
    null,
    null,
    [
        'hour_bank' => [
            'ordinary_full_time_weekly_hours' => 40,
            'eligible_classifications' => [AdditionalHourClassification::IRREGULAR_DISTRIBUTION],
        ],
    ],
    'Captura: distribución irregular compensable. Jornada completa 40 h.',
    CarbonImmutable::parse('2026-01-01', 'UTC'),
);

$classification = app(AdditionalHourClassificationService::class);
$classification->classify(
    $decision,
    $admin,
    AdditionalHourClassification::IRREGULAR_DISTRIBUTION,
    true,
    'Distribución irregular apta para compensación (captura)',
);

$hourBank = app(HourBankService::class);
$hourBank->creditFromDecision($decision->fresh(), $admin, 6 * 3600, 'Acreditación captura 6h');
$hourBank->reserve(
    $employee,
    $admin,
    2 * 3600,
    'Reserva parcial captura',
    CarbonImmutable::parse('2026-12-15', 'Europe/Madrid'),
    $store1->id,
);

echo "DB={$path}\n";
echo "USER=demo.bolsa\n";
echo "PASS=demo-bolsa-451\n";
echo "EMPLOYEE={$employee->id}\n";
