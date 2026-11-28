<?php

namespace App\Services\Workforce;

use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Workforce\SchedulePlanUiStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class ScheduleVersionDiffService
{
    /**
     * @return array{
     *     status: string,
     *     label: string,
     *     fingerprint_draft: ?string,
     *     fingerprint_published: ?string,
     *     is_empty: bool,
     *     has_published: bool,
     * }
     */
    public function statusForPlan(?WorkforceSchedulePlan $plan): array
    {
        if (! $plan) {
            return $this->statusPayload(SchedulePlanUiStatus::UNPLANNED, null, null, true, false);
        }

        $plan->loadMissing([
            'versions' => fn ($q) => $q->orderByDesc('version'),
        ]);

        $draft = $plan->versions->firstWhere('status', 'draft');
        $published = $plan->versions->firstWhere('status', 'published');

        if ($draft) {
            $draft->loadMissing(['shifts.slots', 'absences.type', 'absences.employee', 'shifts.employee', 'shifts.role']);
        }
        if ($published) {
            $published->loadMissing(['shifts.slots', 'absences.type', 'absences.employee', 'shifts.employee', 'shifts.role']);
        }

        $fpDraft = $draft ? $this->fingerprint($draft) : null;
        $fpPublished = $published ? $this->fingerprint($published) : null;
        $empty = ! $draft || $this->isEmpty($draft);

        if (! $published && $empty) {
            return $this->statusPayload(SchedulePlanUiStatus::UNPLANNED, $fpDraft, $fpPublished, true, false);
        }
        if (! $published) {
            return $this->statusPayload(SchedulePlanUiStatus::DRAFT, $fpDraft, $fpPublished, false, false);
        }
        if ($fpDraft === $fpPublished) {
            return $this->statusPayload(SchedulePlanUiStatus::PUBLISHED, $fpDraft, $fpPublished, $empty, true);
        }

        return $this->statusPayload(SchedulePlanUiStatus::UNPUBLISHED_CHANGES, $fpDraft, $fpPublished, $empty, true);
    }

    /**
     * @return array{
     *     status: string,
     *     label: string,
     *     fingerprint_draft: ?string,
     *     fingerprint_published: ?string,
     *     is_empty: bool,
     *     has_published: bool,
     * }
     */
    public function statusForVersions(?WorkforceSchedulePlanVersion $draft, ?WorkforceSchedulePlanVersion $published): array
    {
        if ($draft) {
            $draft->loadMissing(['shifts.slots', 'absences']);
        }
        if ($published) {
            $published->loadMissing(['shifts.slots', 'absences']);
        }

        $fpDraft = $draft ? $this->fingerprint($draft) : null;
        $fpPublished = $published ? $this->fingerprint($published) : null;
        $empty = ! $draft || $this->isEmpty($draft);

        if (! $published && $empty) {
            return $this->statusPayload(SchedulePlanUiStatus::UNPLANNED, $fpDraft, $fpPublished, true, false);
        }
        if (! $published) {
            return $this->statusPayload(SchedulePlanUiStatus::DRAFT, $fpDraft, $fpPublished, false, false);
        }
        if ($fpDraft === $fpPublished) {
            return $this->statusPayload(SchedulePlanUiStatus::PUBLISHED, $fpDraft, $fpPublished, $empty, true);
        }

        return $this->statusPayload(SchedulePlanUiStatus::UNPUBLISHED_CHANGES, $fpDraft, $fpPublished, $empty, true);
    }

    public function fingerprint(WorkforceSchedulePlanVersion $version): string
    {
        $version->loadMissing(['shifts.slots', 'absences']);

        $payload = [
            'shifts' => $this->canonicalShifts($version->shifts),
            'absences' => $this->canonicalAbsences($version->absences),
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function isEmpty(WorkforceSchedulePlanVersion $version): bool
    {
        $version->loadMissing(['shifts', 'absences']);

        return $version->shifts->isEmpty() && $version->absences->isEmpty();
    }

    /**
     * @return array{
     *     summary: array{
     *         employees_affected: int,
     *         shifts_added: int,
     *         shifts_modified: int,
     *         shifts_removed: int,
     *         absences_added: int,
     *         absences_modified: int,
     *         absences_removed: int,
     *     },
     *     shifts: list<array{change: string, label: string, employee: ?string, date: ?string}>,
     *     absences: list<array{change: string, label: string, employee: ?string, date: ?string}>,
     * }
     */
    public function diff(?WorkforceSchedulePlanVersion $draft, ?WorkforceSchedulePlanVersion $published): array
    {
        if ($draft) {
            $draft->loadMissing(['shifts.slots', 'shifts.employee', 'shifts.role', 'absences.type', 'absences.employee']);
        }
        if ($published) {
            $published->loadMissing(['shifts.slots', 'shifts.employee', 'shifts.role', 'absences.type', 'absences.employee']);
        }

        $draftShifts = $this->shiftMap($draft?->shifts ?? collect());
        $pubShifts = $this->shiftMap($published?->shifts ?? collect());
        $draftAbs = $this->absenceMap($draft?->absences ?? collect());
        $pubAbs = $this->absenceMap($published?->absences ?? collect());

        $shiftChanges = [];
        $absenceChanges = [];
        $employees = [];

        foreach ($draftShifts as $key => $row) {
            if (! isset($pubShifts[$key])) {
                $shiftChanges[] = [
                    'change' => 'added',
                    'label' => $this->shiftHumanLabel($row, null),
                    'employee' => $row['employee_name'],
                    'date' => $row['date'],
                ];
                if ($row['employee_id']) {
                    $employees[$row['employee_id']] = true;
                }
            } elseif ($pubShifts[$key]['canonical'] !== $row['canonical']) {
                $shiftChanges[] = [
                    'change' => 'modified',
                    'label' => $this->shiftHumanLabel($row, $pubShifts[$key]),
                    'employee' => $row['employee_name'],
                    'date' => $row['date'],
                ];
                if ($row['employee_id']) {
                    $employees[$row['employee_id']] = true;
                }
            }
        }
        foreach ($pubShifts as $key => $row) {
            if (! isset($draftShifts[$key])) {
                $shiftChanges[] = [
                    'change' => 'removed',
                    'label' => $this->shiftHumanLabel($row, null),
                    'employee' => $row['employee_name'],
                    'date' => $row['date'],
                ];
                if ($row['employee_id']) {
                    $employees[$row['employee_id']] = true;
                }
            }
        }

        foreach ($draftAbs as $key => $row) {
            if (! isset($pubAbs[$key])) {
                $absenceChanges[] = [
                    'change' => 'added',
                    'label' => $this->absenceHumanLabel($row),
                    'employee' => $row['employee_name'],
                    'date' => $row['starts_on'],
                ];
                if ($row['employee_id']) {
                    $employees[$row['employee_id']] = true;
                }
            } elseif ($pubAbs[$key]['canonical'] !== $row['canonical']) {
                $absenceChanges[] = [
                    'change' => 'modified',
                    'label' => $this->absenceHumanLabel($row).' (modificada)',
                    'employee' => $row['employee_name'],
                    'date' => $row['starts_on'],
                ];
                if ($row['employee_id']) {
                    $employees[$row['employee_id']] = true;
                }
            }
        }
        foreach ($pubAbs as $key => $row) {
            if (! isset($draftAbs[$key])) {
                $absenceChanges[] = [
                    'change' => 'removed',
                    'label' => $this->absenceHumanLabel($row),
                    'employee' => $row['employee_name'],
                    'date' => $row['starts_on'],
                ];
                if ($row['employee_id']) {
                    $employees[$row['employee_id']] = true;
                }
            }
        }

        $count = fn (array $rows, string $change) => count(array_filter($rows, fn ($r) => $r['change'] === $change));

        return [
            'summary' => [
                'employees_affected' => count($employees),
                'shifts_added' => $count($shiftChanges, 'added'),
                'shifts_modified' => $count($shiftChanges, 'modified'),
                'shifts_removed' => $count($shiftChanges, 'removed'),
                'absences_added' => $count($absenceChanges, 'added'),
                'absences_modified' => $count($absenceChanges, 'modified'),
                'absences_removed' => $count($absenceChanges, 'removed'),
            ],
            'shifts' => array_values($shiftChanges),
            'absences' => array_values($absenceChanges),
        ];
    }

    /**
     * @param  Collection<int, WorkforceScheduleShift>  $shifts
     * @return list<array<string, mixed>>
     */
    private function canonicalShifts(Collection $shifts): array
    {
        $rows = [];
        foreach ($shifts as $shift) {
            $slots = $shift->slots
                ->sortBy(fn ($s) => [(int) $s->sort_order, $s->starts_at?->format('c') ?? ''])
                ->values()
                ->map(fn ($s) => [
                    'starts_at' => $s->starts_at?->timezone('Europe/Madrid')->format('Y-m-d H:i'),
                    'ends_at' => $s->ends_at?->timezone('Europe/Madrid')->format('Y-m-d H:i'),
                ])
                ->all();
            $rows[] = [
                'employee_id' => $shift->employee_id !== null ? (int) $shift->employee_id : null,
                'schedule_role_id' => $shift->schedule_role_id !== null ? (int) $shift->schedule_role_id : null,
                'planned_break_minutes' => (int) ($shift->planned_break_minutes ?? 0),
                'notes' => (string) ($shift->notes ?? ''),
                'slots' => $slots,
            ];
        }
        usort($rows, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));

        return $rows;
    }

    /**
     * @param  Collection<int, WorkforceScheduleAbsence>  $absences
     * @return list<array<string, mixed>>
     */
    private function canonicalAbsences(Collection $absences): array
    {
        $rows = [];
        foreach ($absences as $absence) {
            $rows[] = [
                'employee_id' => (int) $absence->employee_id,
                'absence_type_id' => (int) ($absence->absence_type_id ?? 0),
                'starts_on' => $this->dateString($absence->starts_on),
                'ends_on' => $this->dateString($absence->ends_on),
                'coverage_mode' => (string) $absence->coverage_mode,
                'covered_minutes' => $absence->covered_minutes !== null ? (int) $absence->covered_minutes : null,
                'notes' => (string) ($absence->notes ?? ''),
            ];
        }
        usort($rows, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));

        return $rows;
    }

    /**
     * @param  Collection<int, WorkforceScheduleShift>  $shifts
     * @return array<string, array<string, mixed>>
     */
    private function shiftMap(Collection $shifts): array
    {
        $map = [];
        foreach ($shifts as $shift) {
            $slots = $shift->slots
                ->sortBy(fn ($s) => [(int) $s->sort_order, $s->starts_at?->format('c') ?? ''])
                ->values();
            $first = $slots->first();
            $date = $first?->starts_at
                ? $first->starts_at->timezone('Europe/Madrid')->toDateString()
                : null;
            $slotLabel = $slots->map(function ($s) {
                $a = $s->starts_at?->timezone('Europe/Madrid')->format('H:i') ?? '??';
                $b = $s->ends_at?->timezone('Europe/Madrid')->format('H:i') ?? '??';

                return $a.'–'.$b;
            })->implode(' / ');
            $canonical = json_encode([
                'employee_id' => $shift->employee_id,
                'schedule_role_id' => $shift->schedule_role_id,
                'planned_break_minutes' => (int) ($shift->planned_break_minutes ?? 0),
                'notes' => (string) ($shift->notes ?? ''),
                'slots' => $slots->map(fn ($s) => [
                    'starts_at' => $s->starts_at?->timezone('Europe/Madrid')->format('Y-m-d H:i'),
                    'ends_at' => $s->ends_at?->timezone('Europe/Madrid')->format('Y-m-d H:i'),
                ])->all(),
            ], JSON_UNESCAPED_UNICODE);
            // Identity key: employee + first slot start (stable across clone IDs).
            $key = implode(':', [
                $shift->employee_id ?? 'u',
                $date ?? '',
                $slots->map(fn ($s) => ($s->starts_at?->timezone('Europe/Madrid')->format('Y-m-d H:i') ?? '').'-'.($s->ends_at?->timezone('Europe/Madrid')->format('Y-m-d H:i') ?? ''))->implode('|'),
                (int) ($shift->schedule_role_id ?? 0),
            ]);
            // Prefer content-based identity for matching modified slots: employee+date+role.
            $identity = implode(':', [
                $shift->employee_id ?? 'u',
                $date ?? '',
                (int) ($shift->schedule_role_id ?? 0),
                (int) ($shift->planned_break_minutes ?? 0),
            ]);
            // Use identity for map; if collision with different slots, treat as separate via key suffix.
            $mapKey = $identity;
            if (isset($map[$mapKey]) && $map[$mapKey]['canonical'] !== $canonical) {
                $mapKey = $key;
            }
            $map[$mapKey] = [
                'canonical' => $canonical,
                'employee_id' => $shift->employee_id ? (int) $shift->employee_id : null,
                'employee_name' => $shift->employee?->full_name ?? ($shift->employee_id ? 'Empleado' : 'Sin asignar'),
                'date' => $date,
                'slot_label' => $slotLabel,
                'role' => $shift->role?->name,
            ];
        }

        return $map;
    }

    /**
     * @param  Collection<int, WorkforceScheduleAbsence>  $absences
     * @return array<string, array<string, mixed>>
     */
    private function absenceMap(Collection $absences): array
    {
        $map = [];
        foreach ($absences as $absence) {
            $starts = $this->dateString($absence->starts_on);
            $ends = $this->dateString($absence->ends_on);
            $key = implode(':', [
                (int) $absence->employee_id,
                (int) ($absence->absence_type_id ?? 0),
                $starts,
                $ends,
            ]);
            $canonical = json_encode([
                'employee_id' => (int) $absence->employee_id,
                'absence_type_id' => (int) ($absence->absence_type_id ?? 0),
                'starts_on' => $starts,
                'ends_on' => $ends,
                'coverage_mode' => (string) $absence->coverage_mode,
                'covered_minutes' => $absence->covered_minutes !== null ? (int) $absence->covered_minutes : null,
                'notes' => (string) ($absence->notes ?? ''),
            ], JSON_UNESCAPED_UNICODE);
            $map[$key] = [
                'canonical' => $canonical,
                'employee_id' => (int) $absence->employee_id,
                'employee_name' => $absence->employee?->full_name ?? 'Empleado',
                'starts_on' => $starts,
                'ends_on' => $ends,
                'type' => $absence->type?->name ?? 'Ausencia',
                'coverage_mode' => (string) $absence->coverage_mode,
            ];
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>|null  $previous
     */
    private function shiftHumanLabel(array $current, ?array $previous): string
    {
        $who = $current['employee_name'] ?? 'Sin asignar';
        $day = $current['date']
            ? CarbonImmutable::parse($current['date'])->locale('es')->isoFormat('dddd D/MM')
            : 'día';
        $slots = $current['slot_label'] ?? '';
        if ($previous) {
            return sprintf('%s — %s: %s → %s', $who, $day, $previous['slot_label'] ?? '—', $slots);
        }

        return sprintf('%s — %s: %s', $who, $day, $slots);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function absenceHumanLabel(array $row): string
    {
        $range = $row['starts_on'] === $row['ends_on']
            ? CarbonImmutable::parse($row['starts_on'])->format('d/m/Y')
            : CarbonImmutable::parse($row['starts_on'])->format('d/m/Y').'–'.CarbonImmutable::parse($row['ends_on'])->format('d/m/Y');

        return sprintf('%s — %s (%s)', $row['employee_name'] ?? 'Empleado', $row['type'] ?? 'Ausencia', $range);
    }

    private function dateString(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr((string) $value, 0, 10);
    }

    /**
     * @return array{
     *     status: string,
     *     label: string,
     *     fingerprint_draft: ?string,
     *     fingerprint_published: ?string,
     *     is_empty: bool,
     *     has_published: bool,
     * }
     */
    private function statusPayload(
        string $status,
        ?string $fpDraft,
        ?string $fpPublished,
        bool $empty,
        bool $hasPublished,
    ): array {
        return [
            'status' => $status,
            'label' => SchedulePlanUiStatus::label($status),
            'fingerprint_draft' => $fpDraft,
            'fingerprint_published' => $fpPublished,
            'is_empty' => $empty,
            'has_published' => $hasPublished,
        ];
    }
}
