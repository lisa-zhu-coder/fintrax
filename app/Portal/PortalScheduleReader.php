<?php

namespace App\Portal;

use App\Models\Employee;
use App\Models\Scopes\BelongsToCompanyScope;
use App\Models\Store;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use Carbon\CarbonImmutable;

/**
 * Lee solo la versión publicada, o la archivada más reciente si ya no hay publicada.
 * Es la misma regla que WorkdayShiftMatchingService::resolvePlanVersionForDate.
 * No consulta borradores ni usa la empresa activa de la sesión.
 */
class PortalScheduleReader
{
    /**
     * @return list<array{date: CarbonImmutable, items: list<array<string, mixed>>}>
     */
    public function ownWeek(Employee $employee, CarbonImmutable $weekStart): array
    {
        $weekStart = $this->monday($weekStart);
        $days = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $date = $weekStart->addDays($offset)->locale('es');
            $days[$date->toDateString()] = ['date' => $date, 'items' => []];
        }

        foreach ($this->versionsForWeek($employee, $weekStart) as $version) {
            $this->placeOwnShifts($employee, $version, $days);
            $this->placeOwnAbsences($employee, $version, $days);
        }

        foreach ($days as &$day) {
            usort($day['items'], fn (array $a, array $b) => [$a['sort'], $a['label']] <=> [$b['sort'], $b['label']]);
        }

        return array_values($days);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function teamDay(Employee $employee, ?Store $store, CarbonImmutable $day): array
    {
        if (! $store || (int) $store->company_id !== (int) $employee->company_id) {
            return [];
        }

        $day = $day->timezone('Europe/Madrid')->startOfDay();
        $version = $this->versionForStore($employee, $store, $this->monday($day));
        if (! $version) {
            return [];
        }

        $items = [];
        $shifts = WorkforceScheduleShift::query()
            ->where('plan_version_id', $version->id)
            ->where('store_id', $store->id)
            ->whereNotNull('employee_id')
            ->with(['slots', 'role' => fn ($query) => $query->withoutGlobalScope(BelongsToCompanyScope::class)])
            ->get();

        $people = $this->people($employee, $shifts->pluck('employee_id')->all());
        foreach ($shifts as $shift) {
            $person = $people->get((int) $shift->employee_id);
            $card = $this->shiftCard($shift, $person, $employee);
            if ($card === null || $card['day'] !== $day->toDateString()) {
                continue;
            }
            $card['store'] = $store->name;
            $items[] = $card;
        }

        $absences = WorkforceScheduleAbsence::query()
            ->where('plan_version_id', $version->id)
            ->whereDate('starts_on', '<=', $day->toDateString())
            ->whereDate('ends_on', '>=', $day->toDateString())
            ->with('type')
            ->get();
        $absencePeople = $this->people($employee, $absences->pluck('employee_id')->all());
        foreach ($absences as $absence) {
            $person = $absencePeople->get((int) $absence->employee_id);
            if (! $person) {
                continue;
            }
            $type = $this->authorizedType($absence, $employee);
            $items[] = [
                'kind' => 'absence',
                'sort' => 24 * 60,
                'label' => $type && $type->code === 'weekly_rest' ? 'Descanso' : 'Ausente',
                'name' => $person->full_name,
                'self' => (int) $person->id === (int) $employee->id,
                'store' => $store->name,
                'role' => null,
                'color' => null,
                'bands' => [],
                'duration' => null,
            ];
        }

        usort($items, fn (array $a, array $b) => [$a['sort'], $a['name']] <=> [$b['sort'], $b['name']]);

        return $items;
    }

    /**
     * @param  array<string, array{date: CarbonImmutable, items: list<array<string, mixed>>}>  $days
     */
    private function placeOwnShifts(Employee $employee, WorkforceSchedulePlanVersion $version, array &$days): void
    {
        $store = $version->plan?->store;
        if (! $store || (int) $store->company_id !== (int) $employee->company_id) {
            return;
        }

        $shifts = WorkforceScheduleShift::query()
            ->where('plan_version_id', $version->id)
            ->where('store_id', $store->id)
            ->where('employee_id', $employee->id)
            ->with(['slots', 'role' => fn ($query) => $query->withoutGlobalScope(BelongsToCompanyScope::class)])
            ->get();

        foreach ($shifts as $shift) {
            $card = $this->shiftCard($shift, $employee, $employee);
            if ($card === null || ! isset($days[$card['day']])) {
                continue;
            }
            $card['store'] = $store->name;
            $days[$card['day']]['items'][] = $card;
        }
    }

    /**
     * @param  array<string, array{date: CarbonImmutable, items: list<array<string, mixed>>}>  $days
     */
    private function placeOwnAbsences(Employee $employee, WorkforceSchedulePlanVersion $version, array &$days): void
    {
        $store = $version->plan?->store;
        if (! $store || (int) $store->company_id !== (int) $employee->company_id) {
            return;
        }

        $absences = WorkforceScheduleAbsence::query()
            ->where('plan_version_id', $version->id)
            ->where('employee_id', $employee->id)
            ->with('type')
            ->get();

        foreach ($absences as $absence) {
            $type = $this->authorizedType($absence, $employee);
            $label = $type?->name ?: 'Ausencia';
            $start = CarbonImmutable::parse($absence->starts_on->toDateString(), 'Europe/Madrid')->startOfDay();
            $end = CarbonImmutable::parse(($absence->ends_on ?: $absence->starts_on)->toDateString(), 'Europe/Madrid')->startOfDay();
            for ($cursor = $start; $cursor->lte($end); $cursor = $cursor->addDay()) {
                $key = $cursor->toDateString();
                if (! isset($days[$key])) {
                    continue;
                }
                $days[$key]['items'][] = [
                    'kind' => 'absence',
                    'sort' => 24 * 60,
                    'label' => $label,
                    'name' => $employee->full_name,
                    'self' => true,
                    'store' => $store->name,
                    'role' => null,
                    'color' => null,
                    'bands' => [],
                    'duration' => null,
                ];
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function shiftCard(WorkforceScheduleShift $shift, ?Employee $person, Employee $viewer): ?array
    {
        if (! $person || (int) $person->company_id !== (int) $viewer->company_id) {
            return null;
        }

        $bands = [];
        foreach ($shift->slots as $slot) {
            $band = $this->band($slot);
            if ($band !== null) {
                $bands[] = $band;
            }
        }
        if ($bands === []) {
            return null;
        }

        $role = $shift->role;
        $roleCompany = $role ? (int) $role->company_id : 0;
        $sameCompany = $role && ($roleCompany === (int) $person->company_id);

        return [
            'kind' => 'shift',
            'day' => $bands[0]['date'],
            'sort' => $bands[0]['sort'],
            'label' => $sameCompany ? $role->name : 'Turno',
            'name' => $person->full_name,
            'self' => (int) $person->id === (int) $viewer->id,
            'store' => null,
            'role' => $sameCompany ? $role->name : null,
            'color' => $sameCompany ? $this->color($role->color) : '#64748B',
            'bands' => $bands,
            'duration' => $this->durationLabel($shift->plannedMinutes()),
        ];
    }

    /**
     * @return array{date: string, start: string, end: string, overnight: bool, sort: int}|null
     */
    private function band(WorkforceScheduleShiftSlot $slot): ?array
    {
        $start = $this->wall($slot, 'starts_at');
        $end = $this->wall($slot, 'ends_at');
        if ($start === null || $end === null) {
            return null;
        }

        return [
            'date' => $start['date'],
            'start' => $start['time'],
            'end' => $end['time'],
            'overnight' => $end['date'] > $start['date'] || ($end['date'] === $start['date'] && $end['time'] <= $start['time']),
            'sort' => $start['minutes'],
        ];
    }

    /**
     * @return array{date: string, time: string, minutes: int}|null
     */
    private function wall(WorkforceScheduleShiftSlot $slot, string $field): ?array
    {
        $raw = substr(str_replace('T', ' ', (string) $slot->getRawOriginal($field)), 0, 19);
        if (! preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}):(\d{2})/', $raw, $matches)) {
            return null;
        }

        return [
            'date' => $matches[1],
            'time' => $matches[2].':'.$matches[3],
            'minutes' => ((int) $matches[2]) * 60 + (int) $matches[3],
        ];
    }

    /**
     * Segundos planificados de turnos publicados cuya franja empieza en [from, until).
     * Los descansos planificados ya van restados en plannedMinutes(). Las ausencias no se suman.
     *
     * @return array{seconds: int, has_shifts: bool}
     */
    public function publishedWorkSeconds(Employee $employee, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $from = $from->timezone('Europe/Madrid')->startOfDay();
        $until = $until->timezone('Europe/Madrid')->startOfDay();
        if ($until->lessThanOrEqualTo($from)) {
            return ['seconds' => 0, 'has_shifts' => false];
        }

        $seconds = 0;
        $hasShifts = false;
        $lastWeek = $until->subDay()->startOfWeek(CarbonImmutable::MONDAY);
        for ($week = $from->startOfWeek(CarbonImmutable::MONDAY); $week->lessThanOrEqualTo($lastWeek); $week = $week->addWeek()) {
            foreach ($this->versionsForWeek($employee, $week) as $version) {
                $shifts = WorkforceScheduleShift::query()
                    ->where('plan_version_id', $version->id)
                    ->where('employee_id', $employee->id)
                    ->with('slots')
                    ->get();
                foreach ($shifts as $shift) {
                    $day = $this->shiftStartDate($shift);
                    if ($day === null || $day < $from->toDateString() || $day >= $until->toDateString()) {
                        continue;
                    }
                    $hasShifts = true;
                    $seconds += $shift->plannedMinutes() * 60;
                }
            }
        }

        return ['seconds' => $seconds, 'has_shifts' => $hasShifts];
    }

    private function shiftStartDate(WorkforceScheduleShift $shift): ?string
    {
        $first = null;
        foreach ($shift->slots as $slot) {
            $start = $this->wall($slot, 'starts_at');
            if ($start === null) {
                continue;
            }
            if ($first === null || $start['date'] < $first) {
                $first = $start['date'];
            }
        }

        return $first;
    }

    /**
     * @return list<WorkforceSchedulePlanVersion>
     */
    private function versionsForWeek(Employee $employee, CarbonImmutable $weekStart): array
    {
        $plans = WorkforceSchedulePlan::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('company_id', $employee->company_id)
            ->whereDate('period_start', $weekStart->toDateString())
            ->with([
                'versions',
                'store' => fn ($query) => $query->withoutGlobalScope(BelongsToCompanyScope::class),
            ])
            ->get();

        $versions = [];
        foreach ($plans as $plan) {
            $version = $this->publishedOrLatestArchived($plan);
            if ($version) {
                $version->setRelation('plan', $plan);
                $versions[] = $version;
            }
        }

        return $versions;
    }

    private function versionForStore(Employee $employee, Store $store, CarbonImmutable $weekStart): ?WorkforceSchedulePlanVersion
    {
        $plan = WorkforceSchedulePlan::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('company_id', $employee->company_id)
            ->where('store_id', $store->id)
            ->whereDate('period_start', $weekStart->toDateString())
            ->with('versions')
            ->first();

        if (! $plan) {
            return null;
        }

        $version = $this->publishedOrLatestArchived($plan);
        if ($version) {
            $version->setRelation('plan', $plan);
        }

        return $version;
    }

    private function publishedOrLatestArchived(WorkforceSchedulePlan $plan): ?WorkforceSchedulePlanVersion
    {
        $published = $plan->versions
            ->where('status', 'published')
            ->sortByDesc('version')
            ->first();
        if ($published) {
            return $published;
        }

        return $plan->versions
            ->where('status', 'archived')
            ->filter(fn (WorkforceSchedulePlanVersion $version) => $version->published_at !== null)
            ->sortByDesc(fn (WorkforceSchedulePlanVersion $version) => sprintf('%s-%010d', $version->published_at?->format('Y-m-d H:i:s'), $version->version))
            ->first();
    }

    /**
     * @param  array<int, int|string|null>  $ids
     */
    private function people(Employee $employee, array $ids)
    {
        return Employee::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    private function authorizedType(WorkforceScheduleAbsence $absence, Employee $employee): ?\App\Models\WorkforceAbsenceType
    {
        $type = $absence->type;
        if (! $type) {
            return null;
        }
        if ($type->company_id !== null && (int) $type->company_id !== (int) $employee->company_id) {
            return null;
        }

        return $type;
    }

    private function monday(CarbonImmutable $date): CarbonImmutable
    {
        return $date->timezone('Europe/Madrid')->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
    }

    private function color(?string $color): string
    {
        return is_string($color) && preg_match('/^#[0-9A-Fa-f]{6}$/', $color) === 1 ? $color : '#64748B';
    }

    private function durationLabel(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        if ($hours === 0) {
            return $rest.' min';
        }
        if ($rest === 0) {
            return $hours.' h';
        }

        return $hours.' h '.$rest.' min';
    }
}
