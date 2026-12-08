<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columna aditiva. Las solicitudes ya creadas quedan con NULL:
 * ese NULL significa que el valor anterior no se conservó, no que estuviera vacío.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employee_change_requests')) {
            return;
        }
        if (Schema::hasColumn('employee_change_requests', 'baseline_encrypted')) {
            return;
        }

        Schema::table('employee_change_requests', function (Blueprint $table) {
            $table->text('baseline_encrypted')->nullable()->after('proposed_encrypted');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('employee_change_requests')) {
            return;
        }
        if (! Schema::hasColumn('employee_change_requests', 'baseline_encrypted')) {
            return;
        }

        Schema::table('employee_change_requests', function (Blueprint $table) {
            $table->dropColumn('baseline_encrypted');
        });
    }
};
