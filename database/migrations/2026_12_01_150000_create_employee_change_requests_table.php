<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabla nueva. No modifica employees.
 * pending_slot vale 1 solo mientras la solicitud está pendiente.
 * MySQL 8.4 y SQLite admiten varios NULL en un índice único, así que el historial no choca.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employee_change_requests')) {
            return;
        }

        Schema::create('employee_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('field_key', 32);
            $table->text('proposed_encrypted');
            $table->unsignedSmallInteger('key_version');
            $table->unsignedSmallInteger('baseline_key_version');
            $table->char('baseline_hmac', 64);
            $table->string('status', 20);
            $table->unsignedTinyInteger('pending_slot')->nullable()->storedAs(
                "case when status = 'pending' then 1 else null end"
            );
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason_encrypted')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('employee_notified_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'field_key', 'pending_slot'], 'employee_change_requests_one_pending');
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_change_requests');
    }
};
