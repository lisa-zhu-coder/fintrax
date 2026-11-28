<?php

namespace App\Console\Commands;

use App\Models\WorkforceSchedulePlan;
use App\Services\Workforce\SchedulePlanService;
use Illuminate\Console\Command;

/**
 * Heal puntual de borradores históricos que perdieron ausencias por el filtro copy_allowed.
 * No se ejecuta en el hot path: las eliminaciones intencionales del borrador deben persistir.
 */
class HealScheduleAbsenceDrafts extends Command
{
    protected $signature = 'workforce:heal-schedule-absence-drafts
                            {--dry-run : Solo informar sin escribir}
                            {--store= : Filtrar por store_id}';

    protected $description = 'Restaura ausencias faltantes en borradores respecto a la versión publicada (legacy)';

    public function handle(SchedulePlanService $plans): int
    {
        $dry = (bool) $this->option('dry-run');
        $storeId = $this->option('store') ? (int) $this->option('store') : null;

        $query = WorkforceSchedulePlan::query()->orderBy('id');
        if ($storeId) {
            $query->where('store_id', $storeId);
        }

        $restoredTotal = 0;
        $plansTouched = 0;

        foreach ($query->cursor() as $plan) {
            $published = $plan->versions()->where('status', 'published')->orderByDesc('version')->first();
            $draft = $plan->versions()->where('status', 'draft')->orderByDesc('version')->first();
            if (! $published || ! $draft) {
                continue;
            }
            $published->load('absences');
            if ($published->absences->isEmpty()) {
                continue;
            }

            if ($dry) {
                $draft->load('absences');
                $missing = 0;
                $existing = [];
                foreach ($draft->absences as $a) {
                    $existing[$this->identity($a)] = true;
                }
                foreach ($published->absences as $a) {
                    if (! isset($existing[$this->identity($a)])) {
                        $missing++;
                    }
                }
                if ($missing > 0) {
                    $this->line(sprintf(
                        'Plan #%d store=%d week=%s → %d ausencias a restaurar',
                        $plan->id,
                        $plan->store_id,
                        $plan->period_start,
                        $missing,
                    ));
                    $restoredTotal += $missing;
                    $plansTouched++;
                }
                continue;
            }

            $n = $plans->restoreMissingAbsencesFromPublished($published, $draft);
            if ($n > 0) {
                $this->info(sprintf('Plan #%d: restauradas %d ausencias', $plan->id, $n));
                $restoredTotal += $n;
                $plansTouched++;
            }
        }

        $this->info(($dry ? '[dry-run] ' : '')."Planes: {$plansTouched}, ausencias: {$restoredTotal}");

        return self::SUCCESS;
    }

    private function identity(object $absence): string
    {
        $starts = $absence->starts_on instanceof \DateTimeInterface
            ? $absence->starts_on->format('Y-m-d')
            : (string) $absence->starts_on;
        $ends = $absence->ends_on instanceof \DateTimeInterface
            ? $absence->ends_on->format('Y-m-d')
            : (string) $absence->ends_on;

        return implode(':', [
            (int) $absence->employee_id,
            (int) ($absence->absence_type_id ?? 0),
            $starts,
            $ends,
            (string) $absence->coverage_mode,
            (string) ($absence->covered_minutes ?? ''),
        ]);
    }
}
