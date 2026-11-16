<?php

namespace App\Services\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforcePunchCorrection;
use App\Support\Workforce\WorkforceDateTime;
use App\Workforce\CorrectionStatus;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

/**
 * Prepara y genera exportación PDF/CSV de fichajes (auditable).
 */
class PunchExportService
{
    public function __construct(
        private readonly WorkdayValidationAssembler $assembler,
    ) {
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array{files: list<array{name:string,content:string,mime:string}>, provisional: bool}
     */
    public function buildPdfBundle(
        Store $store,
        CarbonImmutable $from,
        CarbonImmutable $to,
        array $employeeIds,
    ): array {
        $files = [];
        $anyProvisional = false;

        $employees = Employee::query()
            ->where('company_id', $store->company_id)
            ->whereIn('id', $employeeIds)
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $store->id))
            ->orderBy('full_name')
            ->get();

        $company = Company::query()->where('id', $store->company_id)->first();

        foreach ($employees as $employee) {
            [$days, $provisional] = $this->daysForEmployee($store, $employee, $from, $to);
            $anyProvisional = $anyProvisional || $provisional;

            $pdf = new PunchTimesheetPdf([
                'company' => $this->displayPersonalField($company?->name ?? null),
                'company_cif' => $this->displayPersonalField($company?->cif ?? null),
                'store' => $this->displayPersonalField($store->name ?? null),
                'employee' => $this->displayPersonalField($employee->full_name ?? null),
                'dni' => $this->displayPersonalField($employee->dni ?? null),
                'social_security' => $this->displayPersonalField($employee->social_security ?? null),
                'period' => $from->format('d/m/Y').' – '.$to->format('d/m/Y'),
                'issued_at' => CarbonImmutable::now('Europe/Madrid')->format('d/m/Y H:i'),
            ], $days, $provisional);
            $pdf->render();
            $slug = preg_replace('/[^a-z0-9_-]+/i', '_', $employee->full_name) ?: 'empleado';
            $files[] = [
                'name' => 'fichajes_'.$slug.'_'.$from->toDateString().'_'.$to->toDateString().($provisional ? '_PROVISIONAL' : '').'.pdf',
                'content' => $pdf->Output('S'),
                'mime' => 'application/pdf',
            ];
        }

        return ['files' => $files, 'provisional' => $anyProvisional];
    }

    /**
     * @param  list<int>  $employeeIds
     */
    public function buildCsv(
        Store $store,
        CarbonImmutable $from,
        CarbonImmutable $to,
        array $employeeIds,
    ): string {
        $lines = [];
        $lines[] = $this->csvRow([
            'empleado', 'fecha', 'planificado', 'fichado', 'validado', 'descanso',
            'computable', 'estado', 'provisional', 'incidencias', 'correcciones',
        ]);

        $employees = Employee::query()
            ->where('company_id', $store->company_id)
            ->whereIn('id', $employeeIds)
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $store->id))
            ->orderBy('full_name')
            ->get();

        foreach ($employees as $employee) {
            [$days] = $this->daysForEmployee($store, $employee, $from, $to);
            foreach ($days as $day) {
                $lines[] = $this->csvRow([
                    $employee->full_name,
                    $day['date'] ?? '',
                    $day['planned'] ?? '',
                    $day['punched'] ?? '',
                    $day['validated'] ?? '',
                    $day['breaks'] ?? '',
                    $day['computable'] ?? '',
                    $day['status'] ?? '',
                    ! empty($day['provisional']) ? 'si' : 'no',
                    implode(' | ', $day['incidents'] ?? []),
                    $day['corrections_note'] ?? '',
                ]);
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Empaqueta varios PDFs en un ZIP en memoria.
     *
     * @param  list<array{name:string,content:string}>  $files
     */
    public function zipFiles(array $files): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'fxzip');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach ($files as $file) {
            $zip->addFromString($file['name'], $file['content']);
        }
        $zip->close();
        $content = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $content;
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function daysForEmployee(
        Store $store,
        Employee $employee,
        CarbonImmutable $from,
        CarbonImmutable $to,
    ): array {
        $days = [];
        $provisional = false;
        $cursor = $from->startOfWeek(CarbonImmutable::MONDAY);
        $endWeek = $to->startOfWeek(CarbonImmutable::MONDAY);

        $rowsByDate = [];
        for ($w = $cursor; $w->lte($endWeek); $w = $w->addWeek()) {
            $payload = $this->assembler->assembleWeek(
                (int) $store->company_id,
                (int) $store->id,
                $w,
                (int) $employee->id,
                null,
            );
            foreach ($payload['rows'] ?? [] as $row) {
                $date = $row['work_date'] ?? null;
                if (! $date || $date < $from->toDateString() || $date > $to->toDateString()) {
                    continue;
                }
                $rowsByDate[$date] = $row;
            }
        }

        $laborByDate = [];
        if (Schema::hasTable('workforce_daily_labor_results')) {
            $laborByDate = WorkforceDailyLaborResult::query()
                ->where('company_id', $store->company_id)
                ->where('store_id', $store->id)
                ->where('employee_id', $employee->id)
                ->where('is_current', true)
                ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
                ->get()
                ->keyBy(fn ($r) => $r->work_date->toDateString());
        }

        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $date = $d->toDateString();
            $row = $rowsByDate[$date] ?? null;
            if (! $row) {
                continue;
            }
            if (($row['planned']['intervals'] ?? []) === []
                && ($row['punched']['intervals'] ?? []) === []
                && ($row['planned']['absences'] ?? []) === []
            ) {
                continue;
            }

            $isReconciled = ($row['status'] ?? '') === ValidationStatus::RECONCILED;
            if (! $isReconciled) {
                $provisional = true;
            }

            $labor = $laborByDate[$date] ?? null;
            $computableLabel = '—';
            $computableSeconds = 0;
            if ($labor && (string) $labor->status === DailyLaborResultStatus::READY) {
                $computableSeconds = (int) $labor->computable_seconds;
                $computableLabel = WorkforceDailyLaborResult::formatSeconds($computableSeconds);
            } elseif ($labor) {
                $computableLabel = WorkforceDailyLaborResult::formatSeconds((int) $labor->computable_seconds).' *';
                $computableSeconds = (int) $labor->computable_seconds;
            }

            $correctionsNote = $this->correctionsNote((int) ($row['workday_id'] ?? 0));

            $tz = (string) ($row['timezone'] ?? 'Europe/Madrid');
            $validated = $this->validatedDayPresentation(
                $row['proposal']['intervals'] ?? [],
                $row['proposal']['breaks'] ?? [],
                (string) ($row['proposal']['breaks_label'] ?? '—'),
                $tz,
                $isReconciled,
            );

            $days[] = [
                'date' => $date,
                'date_label' => $d->format('d/m/Y'),
                // CSV / auditoría interna (no se muestran en el PDF simplificado).
                'planned' => $row['planned']['label'] ?? '—',
                'punched' => $row['punched']['label'] ?? '—',
                'validated' => $row['proposal']['label'] ?? '—',
                'breaks' => $row['proposal']['breaks_label']
                    ?? $row['punched']['breaks_label']
                    ?? $row['planned']['breaks_label']
                    ?? '—',
                'computable' => $computableLabel,
                'computable_seconds' => $computableSeconds,
                'status' => $row['status_label'] ?? ($row['status'] ?? ''),
                'provisional' => ! $isReconciled,
                'incidents' => array_slice($row['incidents'] ?? [], 0, 5),
                'corrections_note' => $correctionsNote,
                // PDF: solo horario validado.
                'intervals' => $validated['intervals'],
                'break_label' => $validated['break_label'],
                'day_total_seconds' => $validated['day_total_seconds'],
                'day_total_label' => $validated['day_total_label'],
            ];
        }

        return [$days, $provisional];
    }

    /**
     * Presentación de intervalos validados para el PDF (sin etiquetas técnicas).
     *
     * @param  list<array<string, mixed>>  $proposalIntervals
     * @param  list<array<string, mixed>>  $proposalBreaks
     * @return array{
     *   intervals: list<array{entrada: string, salida: string}>,
     *   break_label: string,
     *   day_total_seconds: ?int,
     *   day_total_label: string
     * }
     */
    private function validatedDayPresentation(
        array $proposalIntervals,
        array $proposalBreaks,
        string $breaksLabel,
        string $tz,
        bool $isReconciled,
    ): array {
        $intervals = [];
        $sumSeconds = 0;
        $complete = true;

        foreach ($proposalIntervals as $interval) {
            $startRaw = $interval['start'] ?? $interval['starts_at'] ?? null;
            $endRaw = $interval['end'] ?? $interval['ends_at'] ?? null;
            $start = WorkforceDateTime::instant($startRaw)
                ?? WorkforceDateTime::civil($startRaw, $tz)?->utc();
            $end = WorkforceDateTime::instant($endRaw)
                ?? WorkforceDateTime::civil($endRaw, $tz)?->utc();

            $entrada = $interval['start_label']
                ?? ($start ? WorkforceDateTime::formatLocal($start, 'H:i', $tz) : null);
            $salida = $interval['end_label']
                ?? ($end ? WorkforceDateTime::formatLocal($end, 'H:i', $tz) : null);

            if (! $entrada || ! $salida || ! $start || ! $end) {
                $complete = false;
            } elseif ($end->greaterThan($start)) {
                $sumSeconds += $end->getTimestamp() - $start->getTimestamp();
            } else {
                $complete = false;
            }

            $intervals[] = [
                'entrada' => $entrada ?: '—',
                'salida' => $salida ?: '—',
            ];
        }

        $breakMinutes = $this->sumBreakMinutes($proposalBreaks, $tz);
        $breakLabel = $breaksLabel !== '' && $breaksLabel !== '—'
            ? $breaksLabel
            : ($breakMinutes > 0 ? $breakMinutes.' min' : '—');

        // Si hay un único intervalo continuo y el descanso validado es en minutos
        // (no ya separado en franjas), restarlo una sola vez. Con varios intervalos
        // el hueco entre franjas ya excluye el descanso.
        if ($complete && count($proposalIntervals) === 1 && $breakMinutes > 0) {
            $sumSeconds = max(0, $sumSeconds - ($breakMinutes * 60));
        }

        if (! $isReconciled) {
            return [
                'intervals' => $intervals !== [] ? $intervals : [['entrada' => '—', 'salida' => '—']],
                'break_label' => $breakLabel,
                'day_total_seconds' => null,
                'day_total_label' => 'Pendiente',
            ];
        }

        if (! $complete || $intervals === []) {
            return [
                'intervals' => $intervals !== [] ? $intervals : [['entrada' => '—', 'salida' => '—']],
                'break_label' => $breakLabel,
                'day_total_seconds' => null,
                'day_total_label' => 'Pendiente',
            ];
        }

        return [
            'intervals' => $intervals,
            'break_label' => $breakLabel,
            'day_total_seconds' => $sumSeconds,
            'day_total_label' => $this->formatHoursLabel($sumSeconds),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $breaks
     */
    private function sumBreakMinutes(array $breaks, string $tz): int
    {
        if ($breaks === []) {
            return 0;
        }

        return (int) collect($breaks)->sum(function ($b) use ($tz) {
            if (isset($b['minutes']) || isset($b['planned_break_minutes'])) {
                return (int) ($b['minutes'] ?? $b['planned_break_minutes'] ?? 0);
            }
            $start = WorkforceDateTime::instant($b['start'] ?? null)
                ?? WorkforceDateTime::civil($b['start'] ?? null, $tz)?->utc();
            $end = WorkforceDateTime::instant($b['end'] ?? null)
                ?? WorkforceDateTime::civil($b['end'] ?? null, $tz)?->utc();
            if ($start && $end && $end->greaterThan($start)) {
                return (int) round(($end->getTimestamp() - $start->getTimestamp()) / 60);
            }

            return 0;
        });
    }

    private function formatHoursLabel(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0:00';
        }
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);

        return sprintf('%d:%02d', $h, $m);
    }

    private function displayPersonalField(?string $value): string
    {
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : 'No informado';
    }

    private function correctionsNote(int $workdayId): ?string
    {
        if ($workdayId <= 0 || ! Schema::hasTable('workforce_punch_corrections')) {
            return null;
        }
        $rows = WorkforcePunchCorrection::query()
            ->where('workday_id', $workdayId)
            ->where('status', CorrectionStatus::APPROVED)
            ->orderBy('id')
            ->get(['action', 'reason', 'original_type', 'corrected_type']);
        if ($rows->isEmpty()) {
            return null;
        }

        return $rows->map(function ($c) {
            return trim(($c->action ?? '').' '.($c->original_type ?? '').'→'.($c->corrected_type ?? '').' ('.$c->reason.')');
        })->implode('; ');
    }

    /**
     * @param  list<string|null>  $cells
     */
    private function csvRow(array $cells): string
    {
        return implode(';', array_map(function ($c) {
            $v = str_replace(['"', ';', "\n", "\r"], ['""', ',', ' ', ' '], (string) $c);

            return '"'.$v.'"';
        }, $cells));
    }
}
