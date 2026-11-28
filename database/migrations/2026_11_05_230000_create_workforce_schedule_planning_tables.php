<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4.3 — planificación de horarios (aditiva, compatible con datos existentes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_schedule_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name');
            $table->string('color', 7)->default('#64748B');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'name']);
            $table->index(['company_id', 'is_active', 'sort_order']);
        });

        Schema::create('workforce_schedule_role_store', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_role_id')->constrained('workforce_schedule_roles')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['schedule_role_id', 'store_id'], 'wf_role_store_unique');
        });

        Schema::create('workforce_absence_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name');
            $table->string('icon', 64)->nullable();
            $table->string('legal_category', 64)->default('other');
            $table->boolean('is_justified')->default(false);
            $table->boolean('counts_as_effective_work')->default(false);
            $table->boolean('covers_scheduled_obligation')->default(false);
            $table->boolean('is_paid_by_employer')->default(false);
            $table->boolean('affects_contractual_obligation')->default(true);
            $table->boolean('requires_approval')->default(false);
            $table->boolean('requires_documentation')->default(false);
            $table->boolean('requires_labor_review')->default(false);
            $table->boolean('is_absence_block')->default(true);
            $table->boolean('copy_allowed')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('workforce_absence_type_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('absence_type_id')->constrained('workforce_absence_types')->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->json('flag_overrides')->nullable();
            $table->string('source_note')->nullable();
            $table->timestamps();
            $table->index(['absence_type_id', 'company_id', 'valid_from'], 'wf_absence_rules_lookup');
        });

        Schema::create('workforce_schedule_plans', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('timezone', 64)->default('Europe/Madrid');
            $table->timestamps();
            $table->unique(['store_id', 'period_start'], 'wf_plans_store_period_unique');
            $table->index(['company_id', 'store_id', 'period_start']);
        });

        Schema::create('workforce_schedule_plan_versions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('plan_id')->constrained('workforce_schedule_plans')->cascadeOnDelete();
            $table->string('status', 32)->default('draft'); // draft|published|archived
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['plan_id', 'status']);
        });

        Schema::create('workforce_schedule_templates', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->string('name');
            $table->foreignId('schedule_role_id')->nullable()->constrained('workforce_schedule_roles')->nullOnDelete();
            $table->unsignedInteger('planned_break_minutes')->default(0);
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('workforce_schedule_template_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('workforce_schedule_templates')->cascadeOnDelete();
            $table->time('starts_at');
            $table->time('ends_at');
            $table->boolean('ends_next_day')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('workforce_schedule_shifts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('plan_version_id')->constrained('workforce_schedule_plan_versions')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('schedule_role_id')->nullable()->constrained('workforce_schedule_roles')->nullOnDelete();
            $table->foreignId('source_template_id')->nullable()->constrained('workforce_schedule_templates')->nullOnDelete();
            $table->unsignedInteger('planned_break_minutes')->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['plan_version_id', 'employee_id']);
            $table->index(['plan_version_id', 'store_id']);
        });

        Schema::create('workforce_schedule_shift_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_shift_id')->constrained('workforce_schedule_shifts')->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['schedule_shift_id', 'starts_at']);
        });

        Schema::create('workforce_schedule_absences', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('plan_version_id')->constrained('workforce_schedule_plan_versions')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('absence_type_id')->constrained('workforce_absence_types')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();
            $table->string('coverage_mode', 16)->default('day'); // day|half|custom
            $table->unsignedInteger('covered_minutes')->nullable();
            $table->string('approval_status', 32)->default('approved');
            $table->unsignedBigInteger('vacation_day_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['plan_version_id', 'employee_id', 'starts_on'], 'wf_schedule_absences_lookup');
        });

        // Capa operativa existente: trazabilidad tras publicar + employee nullable.
        Schema::table('workforce_shifts', function (Blueprint $table) {
            if (! Schema::hasColumn('workforce_shifts', 'schedule_role_id')) {
                $table->unsignedBigInteger('schedule_role_id')->nullable()->after('employee_id');
            }
            if (! Schema::hasColumn('workforce_shifts', 'plan_version_id')) {
                $table->unsignedBigInteger('plan_version_id')->nullable()->after('schedule_role_id');
            }
            if (! Schema::hasColumn('workforce_shifts', 'schedule_shift_id')) {
                $table->unsignedBigInteger('schedule_shift_id')->nullable()->after('plan_version_id');
            }
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE workforce_shifts MODIFY employee_id BIGINT UNSIGNED NULL');
        } elseif ($driver === 'pgsql') {
            DB::statement('ALTER TABLE workforce_shifts ALTER COLUMN employee_id DROP NOT NULL');
        }
    }

    public function down(): void
    {
        Schema::table('workforce_shifts', function (Blueprint $table) {
            foreach (['schedule_shift_id', 'plan_version_id', 'schedule_role_id'] as $col) {
                if (Schema::hasColumn('workforce_shifts', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::dropIfExists('workforce_schedule_absences');
        Schema::dropIfExists('workforce_schedule_shift_slots');
        Schema::dropIfExists('workforce_schedule_shifts');
        Schema::dropIfExists('workforce_schedule_template_slots');
        Schema::dropIfExists('workforce_schedule_templates');
        Schema::dropIfExists('workforce_schedule_plan_versions');
        Schema::dropIfExists('workforce_schedule_plans');
        Schema::dropIfExists('workforce_absence_type_rules');
        Schema::dropIfExists('workforce_absence_types');
        Schema::dropIfExists('workforce_schedule_role_store');
        Schema::dropIfExists('workforce_schedule_roles');
    }
};
