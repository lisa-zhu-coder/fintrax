<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_hour_bank_reservations', function (Blueprint $table) {
            if (! Schema::hasColumn('workforce_hour_bank_reservations', 'source')) {
                $table->string('source', 32)->default('manual')->after('status');
            }
            if (! Schema::hasColumn('workforce_hour_bank_reservations', 'plan_version_id')) {
                $table->unsignedBigInteger('plan_version_id')->nullable()->index()->after('schedule_absence_id');
            }
            if (! Schema::hasColumn('workforce_hour_bank_reservations', 'week_start')) {
                $table->date('week_start')->nullable()->index()->after('planned_on');
            }
            if (! Schema::hasColumn('workforce_hour_bank_reservations', 'publish_batch_id')) {
                $table->uuid('publish_batch_id')->nullable()->index()->after('week_start');
            }
            if (! Schema::hasColumn('workforce_hour_bank_reservations', 'proposal_snapshot')) {
                $table->json('proposal_snapshot')->nullable()->after('enjoyment_evidence');
            }
        });

        Schema::create('workforce_schedule_compensation_decisions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedBigInteger('store_id')->index();
            $table->date('week_start');
            $table->unsignedBigInteger('plan_version_id')->nullable()->index();
            $table->string('decision', 24); // accept|discard
            $table->unsignedInteger('proposed_seconds')->default(0);
            $table->unsignedInteger('accepted_seconds')->default(0);
            $table->string('proposal_status', 32)->nullable(); // ready|needs_review|insufficient
            $table->json('ambiguity_reasons')->nullable();
            $table->uuid('publish_batch_id')->nullable()->index();
            $table->unsignedBigInteger('reservation_id')->nullable()->index();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->json('snapshot')->nullable();
            $table->timestamps();

            $table->unique(
                ['company_id', 'store_id', 'employee_id', 'week_start', 'publish_batch_id'],
                'wf_sched_comp_decisions_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_schedule_compensation_decisions');

        Schema::table('workforce_hour_bank_reservations', function (Blueprint $table) {
            foreach (['proposal_snapshot', 'publish_batch_id', 'week_start', 'plan_version_id', 'source'] as $col) {
                if (Schema::hasColumn('workforce_hour_bank_reservations', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
