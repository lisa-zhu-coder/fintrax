<?php

namespace Tests\Workforce;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

trait CreatesWorkforceSchema
{
    protected function createWorkforceSchema(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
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

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('full_name');
            $table->string('position')->nullable();
            $table->decimal('hours', 5, 2)->nullable();
            $table->date('start_date')->nullable();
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
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('rotated_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'store_id']);
        });

        Schema::create('workforce_shifts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies');
            $table->foreignId('store_id')->constrained('stores');
            $table->foreignId('employee_id')->constrained('employees');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('timezone', 64)->default('Europe/Madrid');
            $table->string('status', 32)->default('scheduled');
            $table->string('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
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
    }
}
