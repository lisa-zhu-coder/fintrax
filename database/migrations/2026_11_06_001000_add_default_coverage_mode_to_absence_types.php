<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Metadato orientativo para el editor de planificación (no cálculo laboral 4.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_absence_types', function (Blueprint $table) {
            if (! Schema::hasColumn('workforce_absence_types', 'default_coverage_mode')) {
                $table->string('default_coverage_mode', 16)->default('day')->after('copy_allowed');
            }
        });
    }

    public function down(): void
    {
        Schema::table('workforce_absence_types', function (Blueprint $table) {
            if (Schema::hasColumn('workforce_absence_types', 'default_coverage_mode')) {
                $table->dropColumn('default_coverage_mode');
            }
        });
    }
};
