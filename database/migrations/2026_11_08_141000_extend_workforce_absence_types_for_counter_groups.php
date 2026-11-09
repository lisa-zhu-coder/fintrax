<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4.4.1 — Grupos de contador y propiedades avanzadas de tipos de ausencia.
 * Aditiva y compatible: mapeo inicial desde flags existentes, sin inferir derechos por nombre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_absence_types', function (Blueprint $table) {
            $table->string('counter_group', 16)->default('neutral')->after('default_coverage_mode');
            $table->string('coverage_hours_method', 32)->default('day')->after('counter_group');
            $table->string('remuneration_treatment', 32)->default('unknown')->after('coverage_hours_method');
            $table->boolean('accrues_vacation_rights')->default(false)->after('remuneration_treatment');
            $table->boolean('employee_requestable')->default(false)->after('accrues_vacation_rights');
            $table->string('review_status', 32)->default('ok')->after('employee_requestable');
            $table->json('locked_flags')->nullable()->after('review_status');
        });

        Schema::table('workforce_absence_type_rules', function (Blueprint $table) {
            $table->unsignedBigInteger('store_id')->nullable()->after('company_id');
            $table->unsignedBigInteger('contract_profile_id')->nullable()->after('store_id');
            $table->unsignedBigInteger('created_by')->nullable()->after('source_note');
            $table->text('change_notes')->nullable()->after('created_by');
        });

        if (Schema::hasTable('workforce_absence_types')) {
            $rows = DB::table('workforce_absence_types')->select([
                'id',
                'covers_scheduled_obligation',
                'is_justified',
                'requires_labor_review',
                'is_absence_block',
                'is_paid_by_employer',
                'default_coverage_mode',
            ])->get();

            foreach ($rows as $row) {
                [$group, $review] = $this->mapCounterGroup($row);
                DB::table('workforce_absence_types')->where('id', $row->id)->update([
                    'counter_group' => $group,
                    'coverage_hours_method' => in_array($row->default_coverage_mode, ['day', 'half', 'custom'], true)
                        ? $row->default_coverage_mode
                        : 'day',
                    'remuneration_treatment' => $row->is_paid_by_employer ? 'employer_paid' : 'unknown',
                    'review_status' => $review,
                ]);
            }
        }
    }

    /**
     * @param  object{
     *   covers_scheduled_obligation: mixed,
     *   is_justified: mixed,
     *   requires_labor_review: mixed,
     *   is_absence_block: mixed
     * }  $row
     * @return array{0: string, 1: string}
     */
    private function mapCounterGroup(object $row): array
    {
        if ((bool) $row->covers_scheduled_obligation) {
            return ['included', 'ok'];
        }

        if ((bool) $row->is_absence_block && ! (bool) $row->is_justified) {
            return ['excluded', 'ok'];
        }

        if ((bool) $row->requires_labor_review) {
            return ['neutral', 'needs_review'];
        }

        // Cubierta falsa + justificada u otros: no forzar included/excluded sin revisión.
        return ['neutral', 'needs_review'];
    }

    public function down(): void
    {
        Schema::table('workforce_absence_type_rules', function (Blueprint $table) {
            $table->dropColumn(['store_id', 'contract_profile_id', 'created_by', 'change_notes']);
        });

        Schema::table('workforce_absence_types', function (Blueprint $table) {
            $table->dropColumn([
                'counter_group',
                'coverage_hours_method',
                'remuneration_treatment',
                'accrues_vacation_rights',
                'employee_requestable',
                'review_status',
                'locked_flags',
            ]);
        });
    }
};
