<?php

/**
 * Semilla SINTÉTICA para capturas UI de Horas adicionales (Fase 4.4.4).
 * Usar SOLO contra una copia temporal de SQLite. No ejecutar en producción.
 *
 * Ejemplo:
 *   APP_ENV=local DB_CONNECTION=sqlite DB_DATABASE=/tmp/fintrax-workforce-444.sqlite \
 *   php scripts/seed_additional_hours_ux_demo.php
 */

use App\Models\Employee;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAdditionalHourCase;
use App\Models\WorkforceAdditionalHourDecision;
use App\Models\WorkforceAdditionalHourProposal;
use App\Models\WorkforceAdditionalHourSource;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceLaborPeriod;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Workforce\AdditionalHourCaseStatus;
use App\Workforce\AdditionalHourClassification;
use App\Workforce\AdditionalHourDecisionType;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\LaborPeriodStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! app()->environment(['local', 'testing'])) {
    fwrite(STDERR, "Abortado: solo local/testing.\n");
    exit(1);
}

$companyId = (int) (Store::query()->value('company_id') ?? 1);
$store = Store::query()->where('company_id', $companyId)->orderBy('id')->first();
$admin = User::query()->where('company_id', $companyId)->orderBy('id')->first()
    ?? User::query()->orderBy('id')->first();

if (! $store || ! $admin) {
    fwrite(STDERR, "Faltan tienda o usuario en la base temporal.\n");
    exit(1);
}

$employee = Employee::query()->updateOrCreate(
    ['company_id' => $companyId, 'full_name' => 'Ana Demo Adicionales'],
    [
        'position' => 'Demo',
        'hours' => 20,
        'start_date' => '2026-11-02',
        'end_date' => '2026-11-06',
        'dni' => 'DEMO444A',
    ]
);
$employee->stores()->syncWithoutDetaching([$store->id]);

$period = WorkforceLaborPeriod::query()->updateOrCreate(
    [
        'company_id' => $companyId,
        'period_type' => 'calendar_month',
        'period_key' => '2026-11',
    ],
    [
        'starts_on' => '2026-11-01',
        'ends_on' => '2026-11-30',
        'status' => LaborPeriodStatus::OPEN,
        'closure_version' => 0,
    ]
);

WorkforceMonthlyLaborBalance::query()
    ->where('company_id', $companyId)
    ->where('employee_id', $employee->id)
    ->where('period_key', '2026-11')
    ->update(['is_current' => false, 'status' => MonthlyLaborBalanceStatus::OUTDATED]);

$daily = WorkforceDailyLaborResult::query()->create([
    'uuid' => (string) Str::uuid(),
    'company_id' => $companyId,
    'store_id' => $store->id,
    'employee_id' => $employee->id,
    'work_date' => '2026-11-03',
    'computable_seconds' => 10 * 3600,
    'elapsed_seconds' => 10 * 3600,
    'planned_work_seconds' => 8 * 3600,
    'contractual_daily_seconds' => 4 * 3600,
    'status' => DailyLaborResultStatus::READY,
    'is_current' => true,
    'validation_reconciled' => true,
    'hours_consolidated' => true,
    'calculation_version' => 1,
    'algorithm_version' => 1,
    'calculated_at' => now(),
]);

$balance = WorkforceMonthlyLaborBalance::query()->create([
    'uuid' => (string) Str::uuid(),
    'company_id' => $companyId,
    'employee_id' => $employee->id,
    'labor_period_id' => $period->id,
    'period_type' => 'calendar_month',
    'period_key' => '2026-11',
    'starts_on' => '2026-11-01',
    'ends_on' => '2026-11-30',
    'contractual_seconds' => 20 * 3600,
    'contractual_resolved' => true,
    'planned_seconds' => 40 * 3600,
    'registered_seconds' => 50 * 3600,
    'validated_seconds' => 50 * 3600,
    'computable_seconds' => 50 * 3600,
    'absence_coverage_seconds' => 0,
    'diff_computable_vs_contractual_seconds' => 30 * 3600,
    'pending_days' => 0,
    'ambiguous_days' => 0,
    'ready_days' => 5,
    'store_ids' => [$store->id],
    'store_breakdown' => [[
        'store_id' => $store->id,
        'computable_seconds' => 50 * 3600,
        'planned_seconds' => 40 * 3600,
        'registered_seconds' => 50 * 3600,
        'validated_seconds' => 50 * 3600,
        'absence_coverage_seconds' => 0,
        'days' => 5,
    ]],
    'daily_result_ids' => [$daily->id],
    'review_reasons' => [],
    'absence_snapshot' => [],
    'inputs_snapshot' => ['demo' => true, 'label' => 'Ana Demo Adicionales'],
    'status' => MonthlyLaborBalanceStatus::READY_TO_CLOSE,
    'is_current' => true,
    'calculation_version' => 1,
    'algorithm_version' => 1,
    'calculated_at' => now(),
    'calculated_by' => $admin->id,
]);

$case = WorkforceAdditionalHourCase::query()->updateOrCreate(
    [
        'company_id' => $companyId,
        'employee_id' => $employee->id,
        'period_type' => 'calendar_month',
        'period_key' => '2026-11',
    ],
    [
        'labor_period_id' => $period->id,
        'status' => AdditionalHourCaseStatus::PENDING_REVIEW,
        'lock_version' => 1,
        'authorized_seconds' => 0,
        'candidate_seconds' => 30 * 3600,
        'diff_seconds' => 30 * 3600,
        'store_ids' => [$store->id],
        'detected_at' => now(),
    ]
);

WorkforceAdditionalHourProposal::query()
    ->where('case_id', $case->id)
    ->update(['is_current' => false, 'status' => AdditionalHourCaseStatus::OUTDATED]);

$proposal = WorkforceAdditionalHourProposal::query()->create([
    'uuid' => (string) Str::uuid(),
    'company_id' => $companyId,
    'employee_id' => $employee->id,
    'case_id' => $case->id,
    'labor_period_id' => $period->id,
    'monthly_labor_balance_id' => $balance->id,
    'balance_calculation_version' => 1,
    'period_type' => 'calendar_month',
    'period_key' => '2026-11',
    'proposal_version' => 1,
    'is_current' => true,
    'contractual_seconds' => 20 * 3600,
    'computable_seconds' => 50 * 3600,
    'absence_coverage_seconds' => 0,
    'diff_seconds' => 30 * 3600,
    'candidate_seconds' => 30 * 3600,
    'status' => AdditionalHourCaseStatus::PENDING_REVIEW,
    'classification' => AdditionalHourClassification::PENDING,
    'basis' => 'computable_after_absence_coverage',
    'source_fingerprint' => hash('sha256', 'demo-444'),
    'store_ids' => [$store->id],
    'store_breakdown' => $balance->store_breakdown,
    'inputs_snapshot' => ['demo' => true],
    'absence_snapshot' => [],
    'review_reasons' => ['Datos sintéticos de demostración UI.'],
    'attribution_reliable' => true,
    'detected_by' => $admin->id,
    'detected_at' => now(),
]);

WorkforceAdditionalHourSource::query()->where('proposal_id', $proposal->id)->delete();
WorkforceAdditionalHourSource::query()->create([
    'proposal_id' => $proposal->id,
    'company_id' => $companyId,
    'employee_id' => $employee->id,
    'store_id' => $store->id,
    'daily_labor_result_id' => $daily->id,
    'work_date' => '2026-11-03',
    'computable_seconds' => 10 * 3600,
    'planned_seconds' => 8 * 3600,
    'contractual_seconds' => 4 * 3600,
    'absence_coverage_seconds' => 0,
    'contribution_seconds' => 6 * 3600,
    'daily_status' => DailyLaborResultStatus::READY,
    'evidence_snapshot' => ['note' => 'Evidencia sintética'],
]);

$case->current_proposal_id = $proposal->id;
$case->save();

echo "OK case_id={$case->id} employee={$employee->full_name} period=2026-11 store={$store->name}\n";
echo "Login sugerido: {$admin->username}\n";
