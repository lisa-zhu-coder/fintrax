<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4.4.2 — Resultados diarios del motor de cálculo laboral.
 * Append-friendly: el recálculo marca el actual como outdated y crea uno nuevo.
 * No muta fichajes, validaciones ni planificación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_daily_labor_results', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('work_date');

            $table->unsignedBigInteger('workday_id')->nullable();
            $table->unsignedBigInteger('validation_id')->nullable();
            $table->unsignedBigInteger('plan_version_id')->nullable();
            $table->unsignedBigInteger('labor_policy_id')->nullable();
            $table->unsignedInteger('labor_policy_version')->nullable();
            $table->unsignedBigInteger('contract_assignment_id')->nullable();
            $table->unsignedBigInteger('contract_profile_id')->nullable();

            // Segundos internos (preferidos al campo único total_hours).
            $table->unsignedInteger('elapsed_seconds')->default(0);
            $table->unsignedInteger('work_interval_seconds')->default(0);
            $table->unsignedInteger('break_registered_seconds')->default(0);
            $table->unsignedInteger('break_non_computable_seconds')->default(0);
            $table->unsignedInteger('break_computable_seconds')->default(0);
            $table->unsignedInteger('break_unclassified_seconds')->default(0);
            $table->unsignedInteger('computable_seconds')->default(0);
            $table->unsignedInteger('planned_work_seconds')->default(0);
            $table->unsignedInteger('planned_break_seconds')->default(0);

            // Contractual: diario solo si hay distribución fija; semanal siempre como referencia.
            $table->unsignedInteger('contractual_daily_seconds')->nullable();
            $table->unsignedInteger('contractual_weekly_seconds')->nullable();
            $table->boolean('contractual_daily_deferred')->default(true);

            // Diferencias informativas (signed).
            $table->integer('diff_computable_vs_planned_seconds')->nullable();
            $table->integer('diff_computable_vs_contractual_seconds')->nullable();
            $table->integer('diff_planned_vs_contractual_seconds')->nullable();

            $table->string('status', 32)->default('needs_review');
            $table->boolean('is_current')->default(true);
            $table->unsignedInteger('calculation_version')->default(1);
            $table->unsignedInteger('algorithm_version')->default(1);

            $table->boolean('hours_consolidated')->default(false);
            $table->boolean('labor_policy_applied')->default(false);
            $table->boolean('validation_reconciled')->default(false);
            $table->boolean('has_absence_overlap')->default(false);

            $table->json('review_reasons')->nullable();
            $table->json('intervals_snapshot')->nullable();
            $table->json('breaks_snapshot')->nullable();
            $table->json('absences_snapshot')->nullable();
            $table->json('inputs_snapshot')->nullable();
            $table->json('comparison_flags')->nullable();

            $table->timestamp('calculated_at')->nullable();
            $table->unsignedBigInteger('calculated_by')->nullable();
            $table->unsignedBigInteger('supersedes_id')->nullable();
            $table->timestamps();

            $table->unique(
                ['company_id', 'store_id', 'employee_id', 'work_date', 'calculation_version'],
                'wf_daily_labor_calc_version_unique'
            );
            $table->index(
                ['company_id', 'store_id', 'employee_id', 'work_date', 'is_current'],
                'wf_daily_labor_current_idx'
            );
            $table->index(['store_id', 'work_date', 'status'], 'wf_daily_labor_store_date_status_idx');
            $table->index(['workday_id'], 'wf_daily_labor_workday_idx');
            $table->index(['validation_id'], 'wf_daily_labor_validation_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_daily_labor_results');
    }
};
