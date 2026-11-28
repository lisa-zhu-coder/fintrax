<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workforce_schedule_plan_versions')) {
            return;
        }
        if (Schema::hasColumn('workforce_schedule_plan_versions', 'publish_batch_id')) {
            return;
        }

        Schema::table('workforce_schedule_plan_versions', function (Blueprint $table) {
            $table->uuid('publish_batch_id')->nullable()->after('notes')->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('workforce_schedule_plan_versions')) {
            return;
        }
        if (! Schema::hasColumn('workforce_schedule_plan_versions', 'publish_batch_id')) {
            return;
        }

        Schema::table('workforce_schedule_plan_versions', function (Blueprint $table) {
            $table->dropIndex(['publish_batch_id']);
            $table->dropColumn('publish_batch_id');
        });
    }
};
