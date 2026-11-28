<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4.3.8 — Validación / conciliación de jornadas.
 * Aditiva. No muta fichajes ni planificación publicada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_workday_validations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('work_date');
            $table->unsignedBigInteger('workday_id')->nullable();
            $table->unsignedBigInteger('plan_version_id')->nullable();
            $table->string('status', 32)->default('pending');
            $table->string('match_status', 32)->default('unmatched');
            $table->json('matched_schedule_shift_ids')->nullable();
            $table->json('confirmed_schedule_shift_ids')->nullable();
            $table->json('proposal_intervals')->nullable();
            $table->json('proposal_breaks')->nullable();
            $table->json('planned_snapshot')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->json('incident_flags')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('proposed_by')->nullable();
            $table->timestamp('proposed_at')->nullable();
            $table->unsignedBigInteger('reconciled_by')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->unsignedBigInteger('reopened_by')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->text('reopen_reason')->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();

            $table->unique(
                ['company_id', 'store_id', 'employee_id', 'work_date'],
                'wf_validations_natural_unique'
            );
            $table->index(['store_id', 'work_date', 'status'], 'wf_validations_store_date_status_idx');
            $table->index(['workday_id'], 'wf_validations_workday_idx');
            $table->index(['plan_version_id'], 'wf_validations_plan_version_idx');
        });

        Schema::create('workforce_workday_validation_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('validation_id');
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('action', 64);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();

            $table->index(['validation_id', 'created_at'], 'wf_validation_events_validation_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_workday_validation_events');
        Schema::dropIfExists('workforce_workday_validations');
    }
};
