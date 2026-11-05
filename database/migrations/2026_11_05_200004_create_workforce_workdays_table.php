<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_workdays', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('workforce_devices')->nullOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained('workforce_shifts')->nullOnDelete();
            $table->string('status', 32)->default('working'); // working|on_break|closed
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->string('timezone', 64)->default('Europe/Madrid');
            $table->timestamps();

            $table->index(['company_id', 'store_id', 'employee_id', 'status']);
            $table->index(['employee_id', 'opened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_workdays');
    }
};
