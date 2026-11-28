<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_punch_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('workforce_devices')->nullOnDelete();
            $table->foreignId('workday_id')->nullable()->constrained('workforce_workdays')->nullOnDelete();
            $table->string('type', 32); // clock_in|break_start|break_end|clock_out
            $table->string('source', 16)->default('online'); // online|offline
            $table->string('sync_status', 32)->default('received'); // received|accepted|rejected|pending_review
            $table->string('idempotency_key')->unique();
            $table->unsignedBigInteger('device_sequence')->nullable();
            $table->timestamp('origin_recorded_at'); // hora declarada de origen (local del evento)
            $table->string('origin_timezone', 64)->nullable();
            $table->integer('origin_utc_offset_minutes')->nullable();
            $table->timestamp('server_received_at');
            $table->timestamp('server_accepted_at')->nullable();
            $table->timestamp('trusted_server_anchor_at')->nullable(); // última hora servidor conocida en el device
            $table->integer('clock_skew_seconds')->nullable();
            $table->boolean('clock_anomaly')->default(false);
            $table->string('rejection_code', 64)->nullable();
            $table->string('rejection_message')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'store_id', 'origin_recorded_at'], 'wf_punch_events_company_store_at');
            $table->index(['employee_id', 'origin_recorded_at']);
            $table->index(['workday_id', 'origin_recorded_at']);
            $table->index(['device_id', 'device_sequence']);
            $table->index(['sync_status', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_punch_events');
    }
};
