<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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
            $table->index(['company_id', 'store_id', 'is_active', 'effective_from'], 'wf_store_op_hours_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_store_operating_hours');
    }
};
