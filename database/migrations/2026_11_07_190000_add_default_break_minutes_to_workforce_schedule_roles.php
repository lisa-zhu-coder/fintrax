<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Descanso predeterminado por puesto de planificación.
 * Solo sugerencia al crear turnos; no altera turnos publicados ni fichajes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_schedule_roles', function (Blueprint $table) {
            if (! Schema::hasColumn('workforce_schedule_roles', 'default_break_minutes')) {
                $table->unsignedInteger('default_break_minutes')->default(0)->after('color');
            }
        });
    }

    public function down(): void
    {
        Schema::table('workforce_schedule_roles', function (Blueprint $table) {
            if (Schema::hasColumn('workforce_schedule_roles', 'default_break_minutes')) {
                $table->dropColumn('default_break_minutes');
            }
        });
    }
};
