<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_additional_hour_decisions', function (Blueprint $table) {
            if (! Schema::hasColumn('workforce_additional_hour_decisions', 'compensation_eligible')) {
                $table->boolean('compensation_eligible')->nullable()->after('classification');
            }
            if (! Schema::hasColumn('workforce_additional_hour_decisions', 'classified_by')) {
                $table->unsignedBigInteger('classified_by')->nullable()->after('compensation_eligible');
            }
            if (! Schema::hasColumn('workforce_additional_hour_decisions', 'classified_at')) {
                $table->timestamp('classified_at')->nullable()->after('classified_by');
            }
            if (! Schema::hasColumn('workforce_additional_hour_decisions', 'classification_reason')) {
                $table->text('classification_reason')->nullable()->after('classified_at');
            }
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
            $table->index(['company_id', 'status'], 'wf_hour_bank_accounts_status');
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
            $table->index(['company_id', 'employee_id', 'recorded_at'], 'wf_hour_bank_movements_employee');
            $table->index(['source_type', 'source_id'], 'wf_hour_bank_movements_source');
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
            $table->date('planned_on')->nullable();
            $table->unsignedBigInteger('schedule_absence_id')->nullable()->index();
            $table->unsignedBigInteger('reserve_movement_id')->nullable()->index();
            $table->unsignedBigInteger('release_movement_id')->nullable()->index();
            $table->unsignedBigInteger('consume_movement_id')->nullable()->index();
            $table->unsignedInteger('lock_version')->default(1);
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->json('enjoyment_evidence')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'employee_id', 'status'], 'wf_hour_bank_reservations_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_hour_bank_reservations');
        Schema::dropIfExists('workforce_hour_bank_movements');
        Schema::dropIfExists('workforce_hour_bank_accounts');

        Schema::table('workforce_additional_hour_decisions', function (Blueprint $table) {
            foreach (['classification_reason', 'classified_at', 'classified_by', 'compensation_eligible'] as $col) {
                if (Schema::hasColumn('workforce_additional_hour_decisions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
