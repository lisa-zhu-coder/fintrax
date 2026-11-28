<?php

namespace App\Services\Workforce;

use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceWorkday;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Resumen de jornada en solo lectura a partir de eventos de fichaje.
 *
 * Regla provisional de horas (hasta Fase 4.4):
 * - Se consideran eventos accepted y pending_review (no rejected).
 * - Tiempo bruto = apertura → cierre (o ahora si sigue abierta).
 * - Se restan intervalos de descanso completados (break_start → break_end).
 * - Descansos abiertos sin break_end no se descuentan del total (jornada incompleta).
 * - Con anomalías, descanso incompleto o pending_review las horas son provisionales:
 *   no son definitivas ni sirven para calcular horas extras automáticamente.
 * - Esta regla NO implica política laboral definitiva ni clasificación de horas extras.
 */
final class WorkdaySummaryService
{
    /**
     * @return array{
     *   clock_in: ?CarbonImmutable,
     *   clock_out: ?CarbonImmutable,
     *   breaks: list<array{start: CarbonImmutable, end: ?CarbonImmutable}>,
     *   breaks_label: string,
     *   work_intervals: list<array{start: CarbonImmutable, end: ?CarbonImmutable, incomplete: bool}>,
     *   elapsed_seconds: int,
     *   elapsed_hours_label: string,
     *   break_seconds: int,
     *   break_hours_label: string,
     *   worked_seconds: int,
     *   worked_hours_label: string,
     *   is_incomplete: bool,
     *   has_open_break: bool,
     *   has_pending_review: bool,
     *   has_rejected: bool,
     *   has_anomaly: bool,
     *   is_provisional: bool,
     *   incidents: list<string>,
     *   status_label: string,
     *   countable_events: Collection<int, WorkforcePunchEvent>
     * }
     */
    public function summarize(WorkforceWorkday $workday): array
    {
        $allEvents = $workday->relationLoaded('punchEvents')
            ? $workday->punchEvents
            : $workday->punchEvents()->orderBy('origin_recorded_at')->orderBy('id')->get();

        $ordered = $allEvents
            ->sort(function (WorkforcePunchEvent $a, WorkforcePunchEvent $b) {
                $ta = $a->origin_recorded_at?->getTimestamp() ?? 0;
                $tb = $b->origin_recorded_at?->getTimestamp() ?? 0;

                return $ta <=> $tb ?: ((int) $a->id <=> (int) $b->id);
            })
            ->values();

        $countable = $ordered->filter(fn (WorkforcePunchEvent $e) => in_array(
            $e->sync_status,
            [PunchSyncStatus::ACCEPTED, PunchSyncStatus::PENDING_REVIEW],
            true
        ))->values();

        $clockIn = $this->firstOfType($countable, PunchType::CLOCK_IN);
        $clockOut = $this->lastOfType($countable, PunchType::CLOCK_OUT);
        $breaks = $this->breakIntervals($countable);
        $workIntervals = $this->workIntervals($countable);

        $elapsedSeconds = $this->computeElapsedSeconds($clockIn, $clockOut, $workday);
        $breakSeconds = $this->computeBreakSeconds($breaks);
        $workedSeconds = $this->computeWorkedSecondsFromIntervals($workIntervals, $workday);
        // Compatibilidad: si no hay intervalos parseables, conservar cálculo span−breaks.
        if ($workIntervals === [] && $clockIn) {
            $workedSeconds = $this->computeWorkedSeconds($clockIn, $clockOut, $breaks, $workday);
        }
        $isIncomplete = $this->isIncomplete($workday, $clockIn, $clockOut, $breaks)
            || $this->hasOpenWorkInterval($workIntervals);
        $hasOpenBreak = $this->hasOpenBreak($breaks);
        $hasPendingReview = $ordered->contains(
            fn (WorkforcePunchEvent $e) => $e->sync_status === PunchSyncStatus::PENDING_REVIEW
        );
        $hasRejected = $ordered->contains(
            fn (WorkforcePunchEvent $e) => $e->sync_status === PunchSyncStatus::REJECTED
        );
        $hasAnomaly = $ordered->contains(fn (WorkforcePunchEvent $e) => (bool) $e->clock_anomaly);
        $isProvisional = $isIncomplete || $hasPendingReview || $hasAnomaly || $hasOpenBreak;

        return [
            'clock_in' => $clockIn,
            'clock_out' => $clockOut,
            'breaks' => $breaks,
            'breaks_label' => $this->formatBreaksLabel($breaks),
            'work_intervals' => $workIntervals,
            'elapsed_seconds' => $elapsedSeconds,
            'elapsed_hours_label' => $this->formatDuration($elapsedSeconds),
            'break_seconds' => $breakSeconds,
            'break_hours_label' => $this->formatDuration($breakSeconds),
            'worked_seconds' => $workedSeconds,
            'worked_hours_label' => $this->formatDuration($workedSeconds),
            'is_incomplete' => $isIncomplete,
            'has_open_break' => $hasOpenBreak,
            'has_pending_review' => $hasPendingReview,
            'has_rejected' => $hasRejected,
            'has_anomaly' => $hasAnomaly,
            'is_provisional' => $isProvisional,
            'incidents' => $this->buildIncidents(
                $workday,
                $clockIn,
                $clockOut,
                $hasOpenBreak,
                $hasPendingReview,
                $hasAnomaly,
                $hasRejected,
                $isIncomplete,
            ),
            'status_label' => $this->statusLabel($workday, $isIncomplete),
            'countable_events' => $countable,
        ];
    }

    /**
     * Resumen a partir de la secuencia efectiva (originales + correcciones aprobadas).
     *
     * @param  list<array{type: string, at: CarbonImmutable, sync_status: string, clock_anomaly?: bool}>  $effectiveEvents
     */
    public function summarizeEffective(
        WorkforceWorkday $workday,
        array $effectiveEvents,
        ?string $derivedStatus = null,
    ): array {
        $countable = collect($effectiveEvents)
            ->filter(fn (array $e) => in_array(
                $e['sync_status'],
                [PunchSyncStatus::ACCEPTED, PunchSyncStatus::PENDING_REVIEW],
                true
            ))
            ->sort(function (array $a, array $b) {
                $ta = $a['at']->getTimestamp();
                $tb = $b['at']->getTimestamp();

                return $ta <=> $tb;
            })
            ->values();

        $clockIn = $this->firstAtOfType($countable, PunchType::CLOCK_IN);
        $clockOut = $this->lastAtOfType($countable, PunchType::CLOCK_OUT);
        $breaks = $this->breakIntervalsFromArrays($countable);
        $workIntervals = $this->workIntervalsFromArrays($countable);

        $proxy = clone $workday;
        if ($derivedStatus) {
            $proxy->status = $derivedStatus;
            if ($derivedStatus === WorkdayStatus::CLOSED && $clockOut) {
                $proxy->closed_at = $clockOut;
            }
        }

        $elapsedSeconds = $this->computeElapsedSeconds($clockIn, $clockOut, $proxy);
        $breakSeconds = $this->computeBreakSeconds($breaks);
        $workedSeconds = $this->computeWorkedSecondsFromIntervals($workIntervals, $proxy);
        if ($workIntervals === [] && $clockIn) {
            $workedSeconds = $this->computeWorkedSeconds($clockIn, $clockOut, $breaks, $proxy);
        }
        $isIncomplete = $this->isIncomplete($proxy, $clockIn, $clockOut, $breaks)
            || $this->hasOpenWorkInterval($workIntervals);
        $hasOpenBreak = $this->hasOpenBreak($breaks);
        $hasPendingReview = $countable->contains(
            fn (array $e) => ($e['sync_status'] ?? '') === PunchSyncStatus::PENDING_REVIEW
        );
        $hasAnomaly = $countable->contains(fn (array $e) => (bool) ($e['clock_anomaly'] ?? false));
        $isProvisional = $isIncomplete || $hasPendingReview || $hasAnomaly || $hasOpenBreak;

        return [
            'clock_in' => $clockIn,
            'clock_out' => $clockOut,
            'breaks' => $breaks,
            'breaks_label' => $this->formatBreaksLabel($breaks),
            'work_intervals' => $workIntervals,
            'elapsed_seconds' => $elapsedSeconds,
            'elapsed_hours_label' => $this->formatDuration($elapsedSeconds),
            'break_seconds' => $breakSeconds,
            'break_hours_label' => $this->formatDuration($breakSeconds),
            'worked_seconds' => $workedSeconds,
            'worked_hours_label' => $this->formatDuration($workedSeconds),
            'is_incomplete' => $isIncomplete,
            'has_open_break' => $hasOpenBreak,
            'has_pending_review' => $hasPendingReview,
            'has_rejected' => false,
            'has_anomaly' => $hasAnomaly,
            'is_provisional' => $isProvisional,
            'incidents' => $this->buildIncidents(
                $proxy,
                $clockIn,
                $clockOut,
                $hasOpenBreak,
                $hasPendingReview,
                $hasAnomaly,
                false,
                $isIncomplete,
            ),
            'status_label' => $this->statusLabel($proxy, $isIncomplete),
            'countable_events' => $countable,
        ];
    }

    /**
     * @param  Collection<int, WorkforcePunchEvent>  $events
     */
    private function firstOfType(Collection $events, string $type): ?CarbonImmutable
    {
        $event = $events->first(fn (WorkforcePunchEvent $e) => $e->type === $type);

        return $event?->origin_recorded_at
            ? CarbonImmutable::instance($event->origin_recorded_at)
            : null;
    }

    /**
     * @param  Collection<int, WorkforcePunchEvent>  $events
     */
    private function lastOfType(Collection $events, string $type): ?CarbonImmutable
    {
        $event = $events->last(fn (WorkforcePunchEvent $e) => $e->type === $type);

        return $event?->origin_recorded_at
            ? CarbonImmutable::instance($event->origin_recorded_at)
            : null;
    }

    /**
     * @param  Collection<int, array{type: string, at: CarbonImmutable}>  $events
     */
    private function firstAtOfType(Collection $events, string $type): ?CarbonImmutable
    {
        $row = $events->first(fn (array $e) => $e['type'] === $type);

        return $row['at'] ?? null;
    }

    /**
     * @param  Collection<int, array{type: string, at: CarbonImmutable}>  $events
     */
    private function lastAtOfType(Collection $events, string $type): ?CarbonImmutable
    {
        $row = $events->last(fn (array $e) => $e['type'] === $type);

        return $row['at'] ?? null;
    }

    /**
     * @param  Collection<int, WorkforcePunchEvent>  $events
     * @return list<array{start: CarbonImmutable, end: ?CarbonImmutable}>
     */
    private function breakIntervals(Collection $events): array
    {
        $intervals = [];
        $openStart = null;

        foreach ($events as $event) {
            if ($event->type === PunchType::BREAK_START && $event->origin_recorded_at) {
                $openStart = CarbonImmutable::instance($event->origin_recorded_at);
            } elseif ($event->type === PunchType::BREAK_END && $event->origin_recorded_at) {
                $end = CarbonImmutable::instance($event->origin_recorded_at);
                if ($openStart) {
                    $intervals[] = ['start' => $openStart, 'end' => $end];
                    $openStart = null;
                }
            }
        }

        if ($openStart) {
            $intervals[] = ['start' => $openStart, 'end' => null];
        }

        return $intervals;
    }

    /**
     * @param  Collection<int, array{type: string, at: CarbonImmutable}>  $events
     * @return list<array{start: CarbonImmutable, end: ?CarbonImmutable}>
     */
    private function breakIntervalsFromArrays(Collection $events): array
    {
        $intervals = [];
        $openStart = null;

        foreach ($events as $event) {
            if ($event['type'] === PunchType::BREAK_START) {
                $openStart = $event['at'];
            } elseif ($event['type'] === PunchType::BREAK_END) {
                if ($openStart) {
                    $intervals[] = ['start' => $openStart, 'end' => $event['at']];
                    $openStart = null;
                }
            }
        }

        if ($openStart) {
            $intervals[] = ['start' => $openStart, 'end' => null];
        }

        return $intervals;
    }

    /**
     * Intervalos registrados de trabajo (no pausa) a partir de la secuencia de eventos.
     * CLOCK_IN / BREAK_END abren; BREAK_START / CLOCK_OUT cierran.
     * El hueco entre franjas (pausa fuera de trabajo) no forma parte de ningún intervalo.
     *
     * @param  Collection<int, WorkforcePunchEvent>  $events
     * @return list<array{start: CarbonImmutable, end: ?CarbonImmutable, incomplete: bool}>
     */
    private function workIntervals(Collection $events): array
    {
        $typed = $events
            ->filter(fn (WorkforcePunchEvent $e) => $e->origin_recorded_at !== null)
            ->map(fn (WorkforcePunchEvent $e) => [
                'type' => $e->type,
                'at' => CarbonImmutable::instance($e->origin_recorded_at),
            ])
            ->values();

        return $this->workIntervalsFromArrays($typed);
    }

    /**
     * @param  Collection<int, array{type: string, at: CarbonImmutable}>  $events
     * @return list<array{start: CarbonImmutable, end: ?CarbonImmutable, incomplete: bool}>
     */
    private function workIntervalsFromArrays(Collection $events): array
    {
        $intervals = [];
        $openStart = null;

        foreach ($events as $event) {
            $type = $event['type'];
            $at = $event['at'];

            if ($type === PunchType::CLOCK_IN || $type === PunchType::BREAK_END) {
                // Si ya hay intervalo abierto (p.ej. break_end sin break_start previo), no fusionar.
                if ($openStart === null) {
                    $openStart = $at;
                }
                continue;
            }

            if ($type === PunchType::BREAK_START || $type === PunchType::CLOCK_OUT) {
                if ($openStart !== null) {
                    $intervals[] = [
                        'start' => $openStart,
                        'end' => $at,
                        'incomplete' => false,
                    ];
                    $openStart = null;
                }
            }
        }

        if ($openStart !== null) {
            $intervals[] = [
                'start' => $openStart,
                'end' => null,
                'incomplete' => true,
            ];
        }

        return $intervals;
    }

    /**
     * @param  list<array{start: CarbonImmutable, end: ?CarbonImmutable, incomplete?: bool}>  $intervals
     */
    private function hasOpenWorkInterval(array $intervals): bool
    {
        foreach ($intervals as $interval) {
            if ($interval['end'] === null || ! empty($interval['incomplete'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tiempo transcurrido entre primera entrada y última salida (incluye pausas).
     * No equivale a tiempo laboral computable ni a «presencia en establecimiento».
     */
    private function computeElapsedSeconds(
        ?CarbonImmutable $clockIn,
        ?CarbonImmutable $clockOut,
        WorkforceWorkday $workday,
    ): int {
        $start = $clockIn
            ?? ($workday->opened_at ? CarbonImmutable::instance($workday->opened_at) : null);
        if (! $start) {
            return 0;
        }

        $end = $clockOut
            ?? ($workday->closed_at ? CarbonImmutable::instance($workday->closed_at) : null)
            ?? ($workday->isOpen() ? CarbonImmutable::now($workday->timezone ?: 'Europe/Madrid') : null);

        if (! $end || $end->lessThan($start)) {
            return 0;
        }

        return (int) $start->diffInSeconds($end, true);
    }

    /**
     * @param  list<array{start: CarbonImmutable, end: ?CarbonImmutable}>  $breaks
     */
    private function computeBreakSeconds(array $breaks): int
    {
        $seconds = 0;
        foreach ($breaks as $break) {
            if ($break['end'] === null) {
                continue;
            }
            $seconds += (int) $break['start']->diffInSeconds($break['end'], true);
        }

        return max(0, $seconds);
    }

    /**
     * @param  list<array{start: CarbonImmutable, end: ?CarbonImmutable, incomplete?: bool}>  $intervals
     */
    private function computeWorkedSecondsFromIntervals(array $intervals, WorkforceWorkday $workday): int
    {
        $seconds = 0;
        $now = $workday->isOpen()
            ? CarbonImmutable::now($workday->timezone ?: 'Europe/Madrid')
            : null;

        foreach ($intervals as $interval) {
            $start = $interval['start'];
            $end = $interval['end'] ?? $now;
            if (! $end || $end->lessThan($start)) {
                continue;
            }
            $seconds += (int) $start->diffInSeconds($end, true);
        }

        return max(0, $seconds);
    }

    /**
     * @param  list<array{start: CarbonImmutable, end: ?CarbonImmutable}>  $breaks
     */
    private function computeWorkedSeconds(
        ?CarbonImmutable $clockIn,
        ?CarbonImmutable $clockOut,
        array $breaks,
        WorkforceWorkday $workday,
    ): int {
        $start = $clockIn
            ?? ($workday->opened_at ? CarbonImmutable::instance($workday->opened_at) : null);
        if (! $start) {
            return 0;
        }

        $end = $clockOut
            ?? ($workday->closed_at ? CarbonImmutable::instance($workday->closed_at) : null)
            ?? ($workday->isOpen() ? CarbonImmutable::now($workday->timezone ?: 'Europe/Madrid') : null);

        if (! $end || $end->lessThan($start)) {
            return 0;
        }

        $seconds = (int) $start->diffInSeconds($end, true);
        foreach ($breaks as $break) {
            if ($break['end'] === null) {
                continue;
            }
            $seconds -= (int) $break['start']->diffInSeconds($break['end'], true);
        }

        return max(0, $seconds);
    }

    /**
     * @param  list<array{start: CarbonImmutable, end: ?CarbonImmutable}>  $breaks
     */
    private function isIncomplete(
        WorkforceWorkday $workday,
        ?CarbonImmutable $clockIn,
        ?CarbonImmutable $clockOut,
        array $breaks,
    ): bool {
        if (in_array($workday->status, [WorkdayStatus::WORKING, WorkdayStatus::ON_BREAK], true)) {
            return true;
        }

        if ($workday->status === WorkdayStatus::CLOSED && $clockIn && ! $clockOut) {
            return true;
        }

        return $this->hasOpenBreak($breaks);
    }

    /**
     * @param  list<array{start: CarbonImmutable, end: ?CarbonImmutable}>  $breaks
     */
    private function hasOpenBreak(array $breaks): bool
    {
        foreach ($breaks as $break) {
            if ($break['end'] === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{start: CarbonImmutable, end: ?CarbonImmutable}>  $breaks
     */
    /**
     * Etiqueta compacta para tablas: solo minutos totales.
     * El desglose por franjas permanece en breaks[] para detalle/tooltip.
     *
     * @param  list<array{start: CarbonImmutable, end: ?CarbonImmutable}>  $breaks
     */
    private function formatBreaksLabel(array $breaks): string
    {
        if ($breaks === []) {
            return '—';
        }

        if ($this->hasOpenBreak($breaks)) {
            $start = $breaks[array_key_last($breaks)]['start'] ?? null;
            $from = $start ? $start->timezone('Europe/Madrid')->format('H:i') : '';

            return $from !== '' ? 'Abierto (desde '.$from.')' : 'Abierto';
        }

        $mins = (int) round($this->computeBreakSeconds($breaks) / 60);

        return $mins > 0 ? $mins.' min' : '0 min';
    }

    /**
     * @return list<string>
     */
    private function buildIncidents(
        WorkforceWorkday $workday,
        ?CarbonImmutable $clockIn,
        ?CarbonImmutable $clockOut,
        bool $hasOpenBreak,
        bool $hasPendingReview,
        bool $hasAnomaly,
        bool $hasRejected,
        bool $isIncomplete,
    ): array {
        $incidents = [];

        if ($hasOpenBreak) {
            $incidents[] = 'Descanso sin finalizar: hay un inicio de descanso sin regreso registrado.';
        }

        if ($workday->status === WorkdayStatus::CLOSED && $clockIn && ! $clockOut) {
            $incidents[] = 'Jornada cerrada sin salida registrada en eventos contables.';
        }

        if ($workday->status === WorkdayStatus::WORKING) {
            $incidents[] = 'Jornada aún en curso (sin salida).';
        }

        if ($workday->status === WorkdayStatus::ON_BREAK) {
            $incidents[] = 'Empleado en descanso ahora mismo.';
        }

        if ($hasPendingReview) {
            $incidents[] = 'Hay fichajes pendientes de revisión; las horas son provisionales.';
        }

        if ($hasAnomaly) {
            $incidents[] = 'Hay eventos con anomalía de reloj.';
        }

        if ($hasRejected) {
            $incidents[] = 'Hay eventos rechazados (no cuentan para el cálculo de horas).';
        }

        if ($isIncomplete && $incidents === []) {
            $incidents[] = 'Jornada incompleta.';
        }

        return $incidents;
    }

    private function formatDuration(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return sprintf('%d:%02d', $hours, $minutes);
    }

    private function statusLabel(WorkforceWorkday $workday, bool $isIncomplete): string
    {
        return match ($workday->status) {
            WorkdayStatus::WORKING => 'En curso',
            WorkdayStatus::ON_BREAK => 'En descanso',
            WorkdayStatus::CLOSED => $isIncomplete ? 'Cerrada (incompleta)' : 'Cerrada',
            default => $workday->status,
        };
    }
}
