<?php

namespace Tests\Workforce;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

trait CreatesWorkforceSchema
{
    protected function configurePinKeys(): void
    {
        config([
            'workforce.pin_crypto.version' => 1,
            'workforce.pin_crypto.cipher_key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'workforce.pin_crypto.lookup_key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'workforce.pin_crypto.previous_version' => null,
            'workforce.pin_crypto.previous_cipher_key' => null,
            'workforce.pin_crypto.previous_lookup_key' => null,
        ]);
    }

    protected function createWorkforceSchema(): void
    {
        $this->configurePinKeys();
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('cif')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->string('description')->nullable();
            $table->unsignedInteger('level')->default(0);
            $table->json('permissions')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable();
            $table->string('username')->unique();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('user_store', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'store_id']);
        });

        Schema::create('company_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'company_id']);
        });

        Schema::create('company_role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->json('permissions')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'role_id']);
        });

        Schema::create('job_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('full_name');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('dni')->nullable();
            $table->string('social_security')->nullable();
            $table->string('position')->nullable();
            $table->unsignedBigInteger('job_position_id')->nullable();
            $table->decimal('hours', 5, 2)->nullable();
            $table->decimal('gross_salary', 10, 2)->nullable();
            $table->decimal('net_salary', 10, 2)->nullable();
            $table->decimal('additional_hour_rate', 10, 2)->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employee_store', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['employee_id', 'store_id']);
        });

        Schema::create('employee_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('title')->nullable();
            $table->string('type')->nullable();
            $table->date('document_date')->nullable();
            $table->string('file_path')->nullable();
            $table->timestamps();
        });

        Schema::create('payrolls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('file_name')->nullable();
            $table->date('date')->nullable();
            $table->unsignedTinyInteger('month')->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('file_path')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('overtime_records', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('store_id')->nullable();
            $table->date('date')->nullable();
            $table->decimal('hours', 8, 2)->nullable();
            $table->string('type')->nullable();
            $table->timestamps();
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('description')->nullable();
            $table->decimal('amount', 12, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('workforce_devices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('store_id')->constrained('stores');
            $table->string('name');
            $table->string('device_uid')->nullable();
            $table->string('theme', 16)->default('system');
            $table->string('status', 32)->default('pending');
            $table->string('activation_code_hash')->nullable();
            $table->text('activation_code_encrypted')->nullable();
            $table->timestamp('activation_expires_at')->nullable();
            $table->timestamp('activation_used_at')->nullable();
            $table->string('token_hash')->nullable()->unique();
            $table->string('token_hint', 8)->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedInteger('failed_pin_attempts')->default(0);
            $table->timestamp('pin_locked_until')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('workforce_employee_pins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('employee_id')->constrained('employees');
            $table->foreignId('store_id')->constrained('stores');
            $table->string('pin_hash');
            $table->text('pin_encrypted')->nullable();
            $table->char('pin_lookup', 64)->nullable();
            $table->unsignedSmallInteger('pin_key_version')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('rotated_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'store_id']);
            $table->unique(['store_id', 'pin_lookup'], 'workforce_employee_pins_store_lookup_unique');
        });

        Schema::create('workforce_shifts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('store_id')->constrained('stores');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('schedule_role_id')->nullable();
            $table->unsignedBigInteger('plan_version_id')->nullable();
            $table->unsignedBigInteger('schedule_shift_id')->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('timezone', 64)->default('Europe/Madrid');
            $table->string('status', 32)->default('scheduled');
            $table->string('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('workforce_schedule_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('name');
            $table->string('color', 7)->default('#64748B');
            $table->unsignedInteger('default_break_minutes')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('workforce_schedule_role_store', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('schedule_role_id');
            $table->unsignedBigInteger('store_id');
            $table->timestamps();
        });

        Schema::create('workforce_absence_types', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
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
            $table->string('default_coverage_mode', 16)->default('day');
            $table->string('counter_group', 16)->default('neutral');
            $table->string('coverage_hours_method', 32)->default('day');
            $table->string('remuneration_treatment', 32)->default('unknown');
            $table->boolean('accrues_vacation_rights')->default(false);
            $table->boolean('employee_requestable')->default(false);
            $table->string('review_status', 32)->default('ok');
            $table->json('locked_flags')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('workforce_absence_type_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('absence_type_id');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('contract_profile_id')->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->json('flag_overrides')->nullable();
            $table->string('source_note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->text('change_notes')->nullable();
            $table->timestamps();
        });

        Schema::create('workforce_schedule_plans', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('store_id')->constrained('stores');
            $table->date('period_start');
            $table->date('period_end');
            $table->string('timezone', 64)->default('Europe/Madrid');
            $table->timestamps();
        });

        Schema::create('workforce_schedule_plan_versions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('plan_id');
            $table->string('status', 32)->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('publish_batch_id')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('workforce_schedule_templates', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies');
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('name');
            $table->unsignedBigInteger('schedule_role_id')->nullable();
            $table->unsignedInteger('planned_break_minutes')->default(0);
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('workforce_schedule_template_slots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('template_id');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->boolean('ends_next_day')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('workforce_schedule_shifts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('plan_version_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('schedule_role_id')->nullable();
            $table->unsignedBigInteger('source_template_id')->nullable();
            $table->unsignedInteger('planned_break_minutes')->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('workforce_schedule_shift_slots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('schedule_shift_id');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->smallInteger('starts_utc_offset_minutes')->nullable();
            $table->smallInteger('ends_utc_offset_minutes')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('workforce_schedule_absences', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('plan_version_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('absence_type_id');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();
            $table->string('coverage_mode', 16)->default('day');
            $table->unsignedInteger('covered_minutes')->nullable();
            $table->string('approval_status', 32)->default('approved');
            $table->unsignedBigInteger('vacation_day_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employee_vacation_days', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->date('date');
            $table->timestamps();
        });

        Schema::create('workforce_workdays', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('store_id')->constrained('stores');
            $table->foreignId('employee_id')->constrained('employees');
            $table->unsignedBigInteger('device_id')->nullable();
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->string('status', 32)->default('working');
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->string('timezone', 64)->default('Europe/Madrid');
            $table->timestamps();
        });

        Schema::create('workforce_punch_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('store_id')->constrained('stores');
            $table->foreignId('employee_id')->constrained('employees');
            $table->unsignedBigInteger('device_id')->nullable();
            $table->unsignedBigInteger('workday_id')->nullable();
            $table->string('type', 32);
            $table->string('source', 16)->default('online');
            $table->string('sync_status', 32)->default('received');
            $table->string('idempotency_key')->unique();
            $table->unsignedBigInteger('device_sequence')->nullable();
            $table->timestamp('origin_recorded_at');
            $table->string('origin_timezone', 64)->nullable();
            $table->integer('origin_utc_offset_minutes')->nullable();
            $table->timestamp('server_received_at');
            $table->timestamp('server_accepted_at')->nullable();
            $table->timestamp('trusted_server_anchor_at')->nullable();
            $table->integer('clock_skew_seconds')->nullable();
            $table->boolean('clock_anomaly')->default(false);
            $table->string('rejection_code', 64)->nullable();
            $table->string('rejection_message')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('workforce_punch_corrections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies');
            $table->unsignedBigInteger('workday_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('punch_event_id')->nullable();
            $table->string('original_type', 32)->nullable();
            $table->timestamp('original_origin_recorded_at')->nullable();
            $table->string('corrected_type', 32)->nullable();
            $table->timestamp('corrected_origin_recorded_at')->nullable();
            $table->string('action', 32);
            $table->string('status', 32)->default('pending');
            $table->text('reason');
            $table->text('notes')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('workforce_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->unsignedBigInteger('actor_device_id')->nullable();
            $table->string('action', 64);
            $table->string('subject_type', 64)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });

        Schema::create('workforce_sync_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('store_id')->constrained('stores');
            $table->unsignedBigInteger('device_id');
            $table->unsignedInteger('events_count')->default(0);
            $table->unsignedInteger('accepted_count')->default(0);
            $table->unsignedInteger('rejected_count')->default(0);
            $table->unsignedInteger('pending_review_count')->default(0);
            $table->string('status', 32)->default('processing');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('workforce_workday_validations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('store_id')->constrained('stores');
            $table->foreignId('employee_id')->constrained('employees');
            $table->date('work_date');
            $table->unsignedBigInteger('workday_id')->nullable();
            $table->unsignedBigInteger('plan_version_id')->nullable();
            $table->unsignedBigInteger('time_control_config_id')->nullable();
            $table->string('status', 32)->default('pending');
            $table->string('match_status', 32)->default('unmatched');
            $table->json('matched_schedule_shift_ids')->nullable();
            $table->json('confirmed_schedule_shift_ids')->nullable();
            $table->json('proposal_intervals')->nullable();
            $table->json('proposal_breaks')->nullable();
            $table->json('proposal_rule_meta')->nullable();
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
            $table->unique(['company_id', 'store_id', 'employee_id', 'work_date'], 'wf_validations_natural_unique');
        });

        Schema::create('workforce_workday_validation_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('validation_id');
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('action', 64);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();
        });

        Schema::create('workforce_time_control_configs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('rules');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->text('change_notes')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'store_id', 'version'], 'wf_tc_config_version_unique');
        });

        Schema::create('workforce_contract_profiles', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->string('name');
            $table->string('code', 64)->nullable();
            $table->string('schedule_type', 32)->default('weekly_hours');
            $table->decimal('weekly_hours', 5, 2)->nullable();
            $table->json('weekly_distribution')->nullable();
            $table->string('collective_agreement_ref')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('workforce_employee_contract_assignments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('contract_profile_id')->constrained('workforce_contract_profiles')->cascadeOnDelete();
            $table->string('assignment_kind', 20)->default('standard');
            $table->uuid('change_group')->nullable();
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->decimal('weekly_hours_override', 5, 2)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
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
            $table->unique(
                ['company_id', 'store_id', 'contract_profile_id', 'version'],
                'wf_labor_policies_version_unique'
            );
        });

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
            $table->unsignedInteger('elapsed_seconds')->default(0);
            $table->unsignedInteger('work_interval_seconds')->default(0);
            $table->unsignedInteger('break_registered_seconds')->default(0);
            $table->unsignedInteger('break_non_computable_seconds')->default(0);
            $table->unsignedInteger('break_computable_seconds')->default(0);
            $table->unsignedInteger('break_unclassified_seconds')->default(0);
            $table->unsignedInteger('computable_seconds')->default(0);
            $table->unsignedInteger('planned_work_seconds')->default(0);
            $table->unsignedInteger('planned_break_seconds')->default(0);
            $table->unsignedInteger('contractual_daily_seconds')->nullable();
            $table->unsignedInteger('contractual_weekly_seconds')->nullable();
            $table->boolean('contractual_daily_deferred')->default(true);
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
        });

        Schema::create('workforce_labor_periods', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('period_type', 32)->default('calendar_month');
            $table->string('period_key', 16);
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
        });

        Schema::create('workforce_monthly_labor_balances', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedBigInteger('labor_period_id')->nullable();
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
        });

        Schema::create('workforce_store_operating_hours', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->time('opening_time')->nullable();
            $table->time('closing_time')->nullable();
            $table->boolean('closes_next_day')->default(false);
            $table->time('operational_day_start')->nullable();
            $table->string('timezone', 64)->default('Europe/Madrid');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->text('change_notes')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'store_id', 'version'], 'wf_store_op_hours_version_unique');
        });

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
        });

        Schema::create('workforce_additional_hour_proposals', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedBigInteger('case_id')->index();
            $table->unsignedBigInteger('labor_period_id')->nullable()->index();
            $table->unsignedBigInteger('monthly_labor_balance_id')->nullable()->index();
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
            $table->unique(['case_id', 'proposal_version'], 'wf_add_hour_proposals_version_unique');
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
            $table->unique(['proposal_id', 'daily_labor_result_id'], 'wf_add_hour_sources_unique');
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
            $table->boolean('compensation_eligible')->nullable();
            $table->unsignedBigInteger('classified_by')->nullable();
            $table->timestamp('classified_at')->nullable();
            $table->text('classification_reason')->nullable();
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
            $table->unique(['company_id', 'idempotency_key'], 'wf_add_hour_decisions_idempotency');
        });

        Schema::create('workforce_hour_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('currency_unit', 16)->default('seconds');
            $table->string('status', 24)->default('open');
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();
            $table->unique(['company_id', 'employee_id'], 'wf_hour_bank_accounts_unique');
        });

        Schema::create('workforce_hour_bank_movements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedBigInteger('account_id')->index();
            $table->unsignedBigInteger('store_id')->nullable()->index();
            $table->string('direction', 24);
            $table->string('movement_type', 48);
            $table->unsignedInteger('seconds');
            $table->integer('available_delta_seconds')->default(0);
            $table->integer('reserved_delta_seconds')->default(0);
            $table->date('effective_on')->nullable();
            $table->string('source_type', 120)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_fingerprint', 64)->nullable();
            $table->string('idempotency_key', 120)->nullable();
            $table->unsignedBigInteger('reservation_id')->nullable()->index();
            $table->unsignedBigInteger('related_movement_id')->nullable()->index();
            $table->unsignedBigInteger('labor_period_id')->nullable()->index();
            $table->decimal('conversion_factor', 8, 4)->default(1);
            $table->text('reason');
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->timestamp('recorded_at');
            $table->json('snapshot')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'idempotency_key'], 'wf_hour_bank_movements_idempotency');
        });

        Schema::create('workforce_hour_bank_reservations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedBigInteger('account_id')->index();
            $table->unsignedBigInteger('store_id')->nullable()->index();
            $table->unsignedInteger('seconds');
            $table->string('status', 24)->default('reserved');
            $table->string('source', 32)->default('manual');
            $table->date('planned_on')->nullable();
            $table->date('week_start')->nullable()->index();
            $table->unsignedBigInteger('schedule_absence_id')->nullable()->index();
            $table->unsignedBigInteger('plan_version_id')->nullable()->index();
            $table->uuid('publish_batch_id')->nullable()->index();
            $table->unsignedBigInteger('reserve_movement_id')->nullable()->index();
            $table->unsignedBigInteger('release_movement_id')->nullable()->index();
            $table->unsignedBigInteger('consume_movement_id')->nullable()->index();
            $table->unsignedInteger('lock_version')->default(1);
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->json('enjoyment_evidence')->nullable();
            $table->json('proposal_snapshot')->nullable();
            $table->timestamps();
        });

        Schema::create('workforce_schedule_compensation_decisions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedBigInteger('store_id')->index();
            $table->date('week_start');
            $table->unsignedBigInteger('plan_version_id')->nullable()->index();
            $table->string('decision', 24);
            $table->unsignedInteger('proposed_seconds')->default(0);
            $table->unsignedInteger('accepted_seconds')->default(0);
            $table->string('proposal_status', 32)->nullable();
            $table->json('ambiguity_reasons')->nullable();
            $table->uuid('publish_batch_id')->nullable()->index();
            $table->unsignedBigInteger('reservation_id')->nullable()->index();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->json('snapshot')->nullable();
            $table->timestamps();
            $table->unique(
                ['company_id', 'store_id', 'employee_id', 'week_start', 'publish_batch_id'],
                'wf_sched_comp_decisions_unique'
            );
        });

        Schema::create('workforce_hour_settlements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('employee_id')->index()->constrained('employees')->restrictOnDelete();
            $table->unsignedBigInteger('store_id')->nullable()->index();
            $table->unsignedInteger('seconds');
            $table->decimal('hourly_rate', 10, 2);
            $table->decimal('amount', 10, 2);
            $table->string('payment_method', 16);
            $table->date('paid_on');
            $table->unsignedBigInteger('financial_entry_id')->nullable()->unique();
            $table->unsignedBigInteger('cash_wallet_id')->nullable()->index();
            $table->unsignedBigInteger('bank_account_id')->nullable()->index();
            $table->string('idempotency_key', 80);
            $table->string('request_hash', 64);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->timestamps();
            $table->unique(['company_id', 'idempotency_key'], 'wf_hour_settlements_idempotency');
        });

        Schema::create('workforce_hour_settlement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('settlement_id')->index()->constrained('workforce_hour_settlements')->cascadeOnDelete();
            $table->unsignedBigInteger('decision_id')->index();
            $table->unsignedInteger('seconds');
            $table->string('origin', 32);
            $table->unsignedBigInteger('labor_period_id')->nullable()->index();
            $table->string('period_key', 16)->nullable();
            $table->timestamps();
        });
    }
}
