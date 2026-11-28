<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_additional_hour_cases', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedBigInteger('labor_period_id')->nullable()->index();
            $table->string('period_type', 32)->default('calendar_month');
            $table->string('period_key', 16);
            $table->unsignedBigInteger('current_proposal_id')->nullable()->index();
            $table->unsignedBigInteger('current_decision_id')->nullable()->index();
            $table->string('status', 40)->default('none');
            $table->unsignedInteger('lock_version')->default(1);
            $table->unsignedInteger('authorized_seconds')->default(0);
            $table->unsignedInteger('candidate_seconds')->default(0);
            $table->integer('diff_seconds')->nullable();
            $table->json('store_ids')->nullable();
            $table->timestamp('detected_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['company_id', 'employee_id', 'period_type', 'period_key'],
                'wf_add_hour_cases_unique'
            );
            $table->index(['company_id', 'period_key', 'status'], 'wf_add_hour_cases_period_status');
        });

        Schema::create('workforce_additional_hour_proposals', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedBigInteger('case_id')->index();
            $table->unsignedBigInteger('labor_period_id')->nullable()->index();
            $table->unsignedBigInteger('monthly_labor_balance_id')->nullable();
            $table->index('monthly_labor_balance_id', 'wf_add_hour_proposals_balance');
            $table->unsignedInteger('balance_calculation_version')->nullable();
            $table->string('period_type', 32)->default('calendar_month');
            $table->string('period_key', 16);
            $table->unsignedInteger('proposal_version')->default(1);
            $table->boolean('is_current')->default(true);
            $table->unsignedInteger('contractual_seconds')->default(0);
            $table->unsignedInteger('computable_seconds')->default(0);
            $table->unsignedInteger('absence_coverage_seconds')->default(0);
            $table->integer('diff_seconds')->nullable();
            $table->unsignedInteger('candidate_seconds')->default(0);
            $table->string('status', 40)->default('pending_review');
            $table->string('classification', 40)->default('pending');
            $table->string('basis', 64)->default('computable_after_absence_coverage');
            $table->string('source_fingerprint', 64)->nullable();
            $table->json('store_ids')->nullable();
            $table->json('store_breakdown')->nullable();
            $table->json('inputs_snapshot')->nullable();
            $table->json('absence_snapshot')->nullable();
            $table->json('review_reasons')->nullable();
            $table->boolean('attribution_reliable')->default(true);
            $table->unsignedBigInteger('supersedes_id')->nullable();
            $table->unsignedBigInteger('detected_by')->nullable();
            $table->timestamp('detected_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['case_id', 'proposal_version'],
                'wf_add_hour_proposals_version_unique'
            );
            $table->index(['company_id', 'period_key', 'is_current'], 'wf_add_hour_proposals_current');
        });

        Schema::create('workforce_additional_hour_sources', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('proposal_id')->index();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedBigInteger('store_id')->nullable()->index();
            $table->unsignedBigInteger('daily_labor_result_id')->nullable()->index();
            $table->date('work_date')->nullable();
            $table->unsignedInteger('computable_seconds')->default(0);
            $table->unsignedInteger('planned_seconds')->default(0);
            $table->unsignedInteger('contractual_seconds')->default(0);
            $table->unsignedInteger('absence_coverage_seconds')->default(0);
            $table->integer('contribution_seconds')->nullable();
            $table->string('daily_status', 32)->nullable();
            $table->json('evidence_snapshot')->nullable();
            $table->timestamps();

            $table->unique(
                ['proposal_id', 'daily_labor_result_id'],
                'wf_add_hour_sources_unique'
            );
            $table->index(['company_id', 'employee_id', 'work_date'], 'wf_add_hour_sources_day');
        });

        Schema::create('workforce_additional_hour_decisions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedBigInteger('case_id')->index();
            $table->unsignedBigInteger('proposal_id')->index();
            $table->unsignedBigInteger('labor_period_id')->nullable()->index();
            $table->string('decision_type', 40);
            $table->string('resulting_status', 40);
            $table->unsignedInteger('proposed_seconds')->default(0);
            $table->unsignedInteger('authorized_seconds')->default(0);
            $table->string('classification', 40)->default('pending');
            $table->text('reason');
            $table->unsignedBigInteger('decided_by');
            $table->timestamp('decided_at');
            $table->unsignedInteger('case_lock_version')->nullable();
            $table->unsignedInteger('proposal_version')->nullable();
            $table->string('source_fingerprint', 64)->nullable();
            $table->string('idempotency_key', 80)->nullable();
            $table->string('request_hash', 64)->nullable();
            $table->json('snapshot')->nullable();
            $table->timestamps();

            $table->unique(
                ['company_id', 'idempotency_key'],
                'wf_add_hour_decisions_idempotency'
            );
            $table->index(['case_id', 'decided_at'], 'wf_add_hour_decisions_case_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_additional_hour_decisions');
        Schema::dropIfExists('workforce_additional_hour_sources');
        Schema::dropIfExists('workforce_additional_hour_proposals');
        Schema::dropIfExists('workforce_additional_hour_cases');
    }
};
