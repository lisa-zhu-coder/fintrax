<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4.4.3 — Balances mensuales versionados y cierre de períodos.
 * No genera extras, deudas ni liquidaciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_labor_periods', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('period_type', 32)->default('calendar_month');
            $table->string('period_key', 16); // YYYY-MM
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 32)->default('open');
            $table->unsignedInteger('closure_version')->default(0);
            $table->json('blocking_reasons')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->unsignedBigInteger('reopened_by')->nullable();
            $table->text('reopen_reason')->nullable();
            $table->json('snapshot')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'period_type', 'period_key'], 'wf_labor_periods_unique');
            $table->index(['company_id', 'status']);
        });

        Schema::create('workforce_monthly_labor_balances', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('labor_period_id')->nullable()->constrained('workforce_labor_periods')->nullOnDelete();
            $table->string('period_type', 32)->default('calendar_month');
            $table->string('period_key', 16);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedBigInteger('labor_policy_id')->nullable();
            $table->unsignedInteger('labor_policy_version')->nullable();
            $table->unsignedInteger('contractual_seconds')->nullable();
            $table->boolean('contractual_resolved')->default(false);
            $table->unsignedInteger('planned_seconds')->default(0);
            $table->unsignedInteger('registered_seconds')->default(0);
            $table->unsignedInteger('validated_seconds')->default(0);
            $table->unsignedInteger('computable_seconds')->default(0);
            $table->unsignedInteger('absence_included_seconds')->default(0);
            $table->unsignedInteger('absence_excluded_seconds')->default(0);
            $table->unsignedInteger('absence_neutral_seconds')->default(0);
            $table->unsignedInteger('absence_coverage_seconds')->default(0);
            $table->integer('diff_computable_vs_contractual_seconds')->nullable();
            $table->integer('diff_planned_vs_contractual_seconds')->nullable();
            $table->integer('diff_computable_vs_planned_seconds')->nullable();
            $table->unsignedInteger('pending_days')->default(0);
            $table->unsignedInteger('ambiguous_days')->default(0);
            $table->unsignedInteger('ready_days')->default(0);
            $table->json('store_ids')->nullable();
            $table->json('store_breakdown')->nullable();
            $table->json('weekly_breakdown')->nullable();
            $table->json('daily_result_ids')->nullable();
            $table->json('review_reasons')->nullable();
            $table->json('absence_snapshot')->nullable();
            $table->json('inputs_snapshot')->nullable();
            $table->string('status', 32)->default('open');
            $table->boolean('is_current')->default(true);
            $table->unsignedInteger('calculation_version')->default(1);
            $table->unsignedInteger('algorithm_version')->default(1);
            $table->timestamp('calculated_at')->nullable();
            $table->unsignedBigInteger('calculated_by')->nullable();
            $table->unsignedBigInteger('supersedes_id')->nullable();
            $table->timestamps();

            $table->unique(
                ['company_id', 'employee_id', 'period_type', 'period_key', 'calculation_version'],
                'wf_monthly_balances_version_unique'
            );
            $table->index(['company_id', 'period_key', 'is_current'], 'wf_monthly_balances_current_idx');
            $table->index(['employee_id', 'period_key', 'is_current'], 'wf_monthly_balances_employee');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_monthly_labor_balances');
        Schema::dropIfExists('workforce_labor_periods');
    }
};
