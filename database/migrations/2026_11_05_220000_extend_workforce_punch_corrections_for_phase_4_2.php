<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Extiende correcciones para fichajes omitidos (sin evento),
 * vínculo a jornada/empleado/tienda y notas de resolución.
 * Aditiva y segura con filas existentes: no elimina columnas ni datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_punch_corrections', function (Blueprint $table) {
            if (! Schema::hasColumn('workforce_punch_corrections', 'workday_id')) {
                $table->unsignedBigInteger('workday_id')->nullable()->after('company_id');
            }
            if (! Schema::hasColumn('workforce_punch_corrections', 'store_id')) {
                $table->unsignedBigInteger('store_id')->nullable()->after('workday_id');
            }
            if (! Schema::hasColumn('workforce_punch_corrections', 'employee_id')) {
                $table->unsignedBigInteger('employee_id')->nullable()->after('store_id');
            }
            if (! Schema::hasColumn('workforce_punch_corrections', 'notes')) {
                $table->text('notes')->nullable()->after('reason');
            }
            if (! Schema::hasColumn('workforce_punch_corrections', 'resolution_notes')) {
                $table->text('resolution_notes')->nullable()->after('notes');
            }
        });

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE workforce_punch_corrections MODIFY punch_event_id BIGINT UNSIGNED NULL');
            DB::statement('ALTER TABLE workforce_punch_corrections MODIFY original_type VARCHAR(32) NULL');
            DB::statement('ALTER TABLE workforce_punch_corrections MODIFY original_origin_recorded_at TIMESTAMP NULL');

            // Backfill desde evento original cuando exista (filas previas a 4.2).
            DB::statement('
                UPDATE workforce_punch_corrections c
                INNER JOIN workforce_punch_events e ON e.id = c.punch_event_id
                SET
                    c.workday_id = COALESCE(c.workday_id, e.workday_id),
                    c.store_id = COALESCE(c.store_id, e.store_id),
                    c.employee_id = COALESCE(c.employee_id, e.employee_id)
                WHERE c.punch_event_id IS NOT NULL
            ');
        } elseif ($driver === 'pgsql') {
            DB::statement('ALTER TABLE workforce_punch_corrections ALTER COLUMN punch_event_id DROP NOT NULL');
            DB::statement('ALTER TABLE workforce_punch_corrections ALTER COLUMN original_type DROP NOT NULL');
            DB::statement('ALTER TABLE workforce_punch_corrections ALTER COLUMN original_origin_recorded_at DROP NOT NULL');

            DB::statement('
                UPDATE workforce_punch_corrections AS c
                SET
                    workday_id = COALESCE(c.workday_id, e.workday_id),
                    store_id = COALESCE(c.store_id, e.store_id),
                    employee_id = COALESCE(c.employee_id, e.employee_id)
                FROM workforce_punch_events AS e
                WHERE e.id = c.punch_event_id
                  AND c.punch_event_id IS NOT NULL
            ');
        } elseif ($driver === 'sqlite') {
            // SQLite de desarrollo: backfill best-effort sin ALTER NOT NULL (tests usan CreatesWorkforceSchema).
            $rows = DB::table('workforce_punch_corrections')
                ->whereNotNull('punch_event_id')
                ->whereNull('workday_id')
                ->get(['id', 'punch_event_id']);
            foreach ($rows as $row) {
                $event = DB::table('workforce_punch_events')->where('id', $row->punch_event_id)->first();
                if ($event) {
                    DB::table('workforce_punch_corrections')->where('id', $row->id)->update([
                        'workday_id' => $event->workday_id,
                        'store_id' => $event->store_id,
                        'employee_id' => $event->employee_id,
                    ]);
                }
            }
        }

        Schema::table('workforce_punch_corrections', function (Blueprint $table) {
            if (! $this->indexExists('workforce_punch_corrections', 'wf_corrections_workday_status_idx')) {
                $table->index(['workday_id', 'status'], 'wf_corrections_workday_status_idx');
            }
            if (! $this->indexExists('workforce_punch_corrections', 'wf_corrections_store_status_idx')) {
                $table->index(['store_id', 'status'], 'wf_corrections_store_status_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('workforce_punch_corrections', function (Blueprint $table) {
            if ($this->indexExists('workforce_punch_corrections', 'wf_corrections_workday_status_idx')) {
                $table->dropIndex('wf_corrections_workday_status_idx');
            }
            if ($this->indexExists('workforce_punch_corrections', 'wf_corrections_store_status_idx')) {
                $table->dropIndex('wf_corrections_store_status_idx');
            }

            if (Schema::hasColumn('workforce_punch_corrections', 'resolution_notes')) {
                $table->dropColumn('resolution_notes');
            }
            if (Schema::hasColumn('workforce_punch_corrections', 'notes')) {
                $table->dropColumn('notes');
            }
            if (Schema::hasColumn('workforce_punch_corrections', 'employee_id')) {
                $table->dropColumn('employee_id');
            }
            if (Schema::hasColumn('workforce_punch_corrections', 'store_id')) {
                $table->dropColumn('store_id');
            }
            if (Schema::hasColumn('workforce_punch_corrections', 'workday_id')) {
                $table->dropColumn('workday_id');
            }
        });
    }

    private function indexExists(string $table, string $index): bool
    {
        if (method_exists(Schema::class, 'hasIndex')) {
            return Schema::hasIndex($table, $index);
        }

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            $db = Schema::getConnection()->getDatabaseName();
            $found = DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.statistics WHERE table_schema = ? AND table_name = ? AND index_name = ?',
                [$db, $table, $index]
            );

            return ((int) ($found->c ?? 0)) > 0;
        }

        return false;
    }
};
