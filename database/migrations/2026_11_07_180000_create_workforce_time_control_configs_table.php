<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reglas automáticas de Control horario (propuestas de validación).
 * Versionadas; no mutan fichajes originales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_time_control_configs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('rules');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->text('change_notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'store_id', 'is_active', 'effective_from'], 'wf_tc_config_lookup_idx');
            $table->unique(['company_id', 'store_id', 'version'], 'wf_tc_config_version_unique');
        });

        if (Schema::hasTable('workforce_workday_validations')) {
            Schema::table('workforce_workday_validations', function (Blueprint $table) {
                $table->unsignedBigInteger('time_control_config_id')->nullable()->after('plan_version_id');
                $table->json('proposal_rule_meta')->nullable()->after('proposal_breaks');
                $table->index(['time_control_config_id'], 'wf_validations_tc_config_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('workforce_workday_validations')) {
            Schema::table('workforce_workday_validations', function (Blueprint $table) {
                $table->dropIndex('wf_validations_tc_config_idx');
                $table->dropColumn(['time_control_config_id', 'proposal_rule_meta']);
            });
        }
        Schema::dropIfExists('workforce_time_control_configs');
    }
};
