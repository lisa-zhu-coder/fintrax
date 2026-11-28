<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_schedule_shift_slots', function (Blueprint $table) {
            $table->smallInteger('starts_utc_offset_minutes')->nullable()->after('ends_at');
            $table->smallInteger('ends_utc_offset_minutes')->nullable()->after('starts_utc_offset_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('workforce_schedule_shift_slots', function (Blueprint $table) {
            $table->dropColumn(['starts_utc_offset_minutes', 'ends_utc_offset_minutes']);
        });
    }
};
