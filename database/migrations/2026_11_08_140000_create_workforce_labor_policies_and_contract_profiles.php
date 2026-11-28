<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4.4.1 — Políticas laborales definitivas y perfiles contractuales.
 * Separadas de workforce_time_control_configs (propuesta de validación).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_contract_profiles', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->string('name');
            $table->string('code', 64)->nullable();
            $table->string('schedule_type', 32)->default('weekly_hours'); // weekly_hours|distributed|irregular
            $table->decimal('weekly_hours', 5, 2)->nullable();
            $table->json('weekly_distribution')->nullable(); // {mon:null|hours,...} sin asumir 5×8
            $table->string('collective_agreement_ref')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'store_id', 'is_active'], 'wf_contract_profiles_lookup_idx');
        });

        Schema::create('workforce_employee_contract_assignments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('contract_profile_id')->constrained('workforce_contract_profiles', 'id', 'wf_emp_contract_profile_fk')->cascadeOnDelete();
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->decimal('weekly_hours_override', 5, 2)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'valid_from', 'valid_to'], 'wf_emp_contract_assign_lookup_idx');
            $table->index(['company_id', 'employee_id'], 'wf_emp_contract_assign_company_idx');
        });

        Schema::create('workforce_labor_policies', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->foreignId('contract_profile_id')->nullable()->constrained('workforce_contract_profiles')->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('rules');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->text('change_notes')->nullable();
            $table->timestamps();

            $table->index(
                ['company_id', 'store_id', 'contract_profile_id', 'is_active', 'effective_from'],
                'wf_labor_policies_lookup_idx'
            );
            $table->unique(
                ['company_id', 'store_id', 'contract_profile_id', 'version'],
                'wf_labor_policies_version_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_labor_policies');
        Schema::dropIfExists('workforce_employee_contract_assignments');
        Schema::dropIfExists('workforce_contract_profiles');
    }
};
