<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_punch_corrections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('punch_event_id')->constrained('workforce_punch_events')->cascadeOnDelete();
            $table->string('original_type', 32);
            $table->timestamp('original_origin_recorded_at');
            $table->string('corrected_type', 32)->nullable();
            $table->timestamp('corrected_origin_recorded_at')->nullable();
            $table->string('action', 32); // amend|void|restore
            $table->string('status', 32)->default('pending'); // pending|approved|rejected
            $table->text('reason');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['punch_event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_punch_corrections');
    }
};
