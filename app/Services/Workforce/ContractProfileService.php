<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceEmployeeContractAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ContractProfileService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, int $companyId, array $data): WorkforceContractProfile
    {
        $name = trim((string) $data['name']);
        $profile = WorkforceContractProfile::create([
            'company_id' => $companyId,
            'store_id' => $data['store_id'] ?? null,
            'name' => $name,
            'code' => $data['code'] ?? $this->uniqueCodeFor($companyId, $name),
            'schedule_type' => $data['schedule_type'] ?? WorkforceContractProfile::TYPE_WEEKLY_HOURS,
            'weekly_hours' => $data['weekly_hours'] ?? null,
            'weekly_distribution' => $data['weekly_distribution'] ?? null,
            'collective_agreement_ref' => $data['collective_agreement_ref'] ?? null,
            'notes' => $data['notes'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_by' => $actor->id,
        ]);

        WorkforceAuditLog::create([
            'company_id' => $companyId,
            'store_id' => $profile->store_id,
            'actor_user_id' => $actor->id,
            'action' => 'contract_profile.created',
            'subject_type' => WorkforceContractProfile::class,
            'subject_id' => $profile->id,
            'before' => null,
            'after' => $profile->toArray(),
        ]);

        return $profile;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, WorkforceContractProfile $profile, array $data): WorkforceContractProfile
    {
        $before = $profile->toArray();
        $profile->fill([
            'store_id' => array_key_exists('store_id', $data) ? $data['store_id'] : $profile->store_id,
            'name' => $data['name'] ?? $profile->name,
            'code' => array_key_exists('code', $data) ? $data['code'] : $profile->code,
            'schedule_type' => $data['schedule_type'] ?? $profile->schedule_type,
            'weekly_hours' => array_key_exists('weekly_hours', $data) ? $data['weekly_hours'] : $profile->weekly_hours,
            'weekly_distribution' => array_key_exists('weekly_distribution', $data) ? $data['weekly_distribution'] : $profile->weekly_distribution,
            'collective_agreement_ref' => array_key_exists('collective_agreement_ref', $data)
                ? $data['collective_agreement_ref']
                : $profile->collective_agreement_ref,
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $profile->notes,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $profile->is_active,
        ])->save();

        WorkforceAuditLog::create([
            'company_id' => $profile->company_id,
            'store_id' => $profile->store_id,
            'actor_user_id' => $actor->id,
            'action' => 'contract_profile.updated',
            'subject_type' => WorkforceContractProfile::class,
            'subject_id' => $profile->id,
            'before' => $before,
            'after' => $profile->fresh()->toArray(),
        ]);

        return $profile->fresh();
    }

    /**
     * Asignación con vigencia: no reescribe historial (cierra la vigente y abre otra).
     *
     * @param  array{valid_from: string, valid_to?: ?string, weekly_hours_override?: ?float, notes?: ?string}  $data
     */
    public function assignToEmployee(
        User $actor,
        Employee $employee,
        WorkforceContractProfile $profile,
        array $data,
    ): WorkforceEmployeeContractAssignment {
        if ((int) $employee->company_id !== (int) $profile->company_id) {
            throw ValidationException::withMessages([
                'contract_profile_id' => 'El perfil no pertenece a la misma empresa que el empleado.',
            ]);
        }

        $from = CarbonImmutable::parse($data['valid_from'])->startOfDay();
        $to = ! empty($data['valid_to'])
            ? CarbonImmutable::parse($data['valid_to'])->startOfDay()
            : null;

        if ($to && $to->lt($from)) {
            throw ValidationException::withMessages([
                'valid_to' => 'La fecha de fin debe ser posterior al inicio.',
            ]);
        }

        return DB::transaction(function () use ($actor, $employee, $profile, $data, $from, $to) {
            $fromStr = $from->toDateString();
            $closeTo = $from->subDay()->toDateString();

            // Cerrar/truncar vigencias anteriores que atraviesan la nueva fecha (sin reescribir filas pasadas).
            WorkforceEmployeeContractAssignment::query()
                ->where('employee_id', $employee->id)
                ->whereDate('valid_from', '<', $fromStr)
                ->where(function ($q) use ($fromStr) {
                    $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $fromStr);
                })
                ->lockForUpdate()
                ->get()
                ->each(function (WorkforceEmployeeContractAssignment $row) use ($closeTo) {
                    $row->valid_to = $closeTo;
                    $row->save();
                });

            // Sustituir cambios futuros pendientes (aún no históricos) por la nueva asignación.
            WorkforceEmployeeContractAssignment::query()
                ->where('employee_id', $employee->id)
                ->whereDate('valid_from', '>=', $fromStr)
                ->lockForUpdate()
                ->get()
                ->each(function (WorkforceEmployeeContractAssignment $row) use ($actor) {
                    WorkforceAuditLog::create([
                        'company_id' => $row->company_id,
                        'store_id' => null,
                        'actor_user_id' => $actor->id,
                        'action' => 'contract_assignment.superseded',
                        'subject_type' => WorkforceEmployeeContractAssignment::class,
                        'subject_id' => $row->id,
                        'before' => $row->toArray(),
                        'after' => null,
                    ]);
                    $row->delete();
                });

            $this->assertNoOverlap((int) $employee->id, $from, $to);

            $assignment = WorkforceEmployeeContractAssignment::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'contract_profile_id' => $profile->id,
                'assignment_kind' => WorkforceEmployeeContractAssignment::KIND_STANDARD,
                'change_group' => null,
                'valid_from' => $fromStr,
                'valid_to' => $to?->toDateString(),
                'weekly_hours_override' => $data['weekly_hours_override'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]);

            WorkforceAuditLog::create([
                'company_id' => $employee->company_id,
                'store_id' => null,
                'actor_user_id' => $actor->id,
                'action' => 'contract_assignment.created',
                'subject_type' => WorkforceEmployeeContractAssignment::class,
                'subject_id' => $assignment->id,
                'before' => null,
                'after' => $assignment->toArray(),
            ]);

            app(MonthlyLaborBalanceService::class)->markOutdatedForEmployeePeriod(
                (int) $employee->company_id,
                (int) $employee->id,
                $from,
                $actor,
                'contract_assignment_changed',
            );

            return $assignment;
        });
    }

    public function resolveForEmployee(Employee $employee, ?CarbonImmutable $on = null): ?WorkforceEmployeeContractAssignment
    {
        $onDate = ($on ?? CarbonImmutable::now())->toDateString();

        // whereDate: SQLite puede persistir columnas date como "Y-m-d H:i:s",
        // y la comparación lexicográfica con "Y-m-d" fallaría el mismo día.
        return WorkforceEmployeeContractAssignment::query()
            ->with(['profile.store'])
            ->where('employee_id', $employee->id)
            ->whereDate('valid_from', '<=', $onDate)
            ->where(function ($q) use ($onDate) {
                $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $onDate);
            })
            ->orderByDesc('valid_from')
            ->first();
    }

    /**
     * Horas semanales efectivas (fuente de verdad Workforce).
     *
     * Precedencia:
     * 1) Personalización vigente de la asignación (`weekly_hours_override`)
     * 2) Horas del perfil contractual vigente
     * 3) `employees.hours` (compatibilidad / transición)
     *
     * No asume 5×8. No reescribe `employees.hours` al consultar.
     */
    public function weeklyHoursFor(Employee $employee, ?CarbonImmutable $on = null): ?float
    {
        $assignment = $this->resolveForEmployee($employee, $on);
        if ($assignment?->weekly_hours_override !== null) {
            return (float) $assignment->weekly_hours_override;
        }
        if ($assignment?->profile?->weekly_hours !== null) {
            return (float) $assignment->profile->weekly_hours;
        }

        return $employee->hours !== null ? (float) $employee->hours : null;
    }

    /**
     * Horas semanales efectivas distintas en [from, to], en orden de aparición.
     * Útil cuando un cambio temporal empieza o termina a mitad de semana.
     *
     * @return list<float>
     */
    public function weeklyHoursAcross(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();
        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }

        $hours = [];
        $seen = [];
        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $value = $this->weeklyHoursFor($employee, $day);
            if ($value === null) {
                continue;
            }
            $key = number_format($value, 2, '.', '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $hours[] = $value;
        }

        return $hours;
    }

    /**
     * Texto de jornada contractual para el calendario (sin el prefijo «Contrato»).
     * Una sola vigencia → «40»; cambio a mitad de periodo → «36 / 40».
     */
    public function contractHoursLabelForRange(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $hours = $this->weeklyHoursAcross($employee, $from, $to);
        if ($hours === []) {
            $fallback = (float) ($employee->hours ?? 0);

            return $this->formatWeeklyHours($fallback);
        }

        return implode(' / ', array_map(fn (float $h) => $this->formatWeeklyHours($h), $hours));
    }

    private function formatWeeklyHours(float $hours): string
    {
        if (abs($hours - round($hours)) < 0.0001) {
            return (string) (int) round($hours);
        }

        return rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.');
    }

    /**
     * Horas contractuales del día civil, solo si el perfil vigente tiene distribución fija.
     * Devuelve null cuando la comparación diaria debe diferirse al período (sin ÷5).
     * Un override semanal sin distribución también difiere (null).
     */
    public function dailyHoursFor(Employee $employee, ?CarbonImmutable $on = null): ?float
    {
        $on = ($on ?? CarbonImmutable::now('UTC'))->setTimezone('Europe/Madrid')->startOfDay();
        $assignment = $this->resolveForEmployee($employee, $on);
        $profile = $assignment?->profile;
        if (! $profile || ! $profile->isFixedDistribution()) {
            return null;
        }

        // Un override semanal sin redistribución diaria explícita no inventa cuota diaria.
        if ($assignment?->weekly_hours_override !== null) {
            return null;
        }

        $dist = is_array($profile->weekly_distribution) ? $profile->weekly_distribution : [];
        $key = match ((int) $on->dayOfWeek) {
            1 => 'mon',
            2 => 'tue',
            3 => 'wed',
            4 => 'thu',
            5 => 'fri',
            6 => 'sat',
            default => 'sun',
        };

        if (! array_key_exists($key, $dist) || $dist[$key] === null || $dist[$key] === '') {
            return 0.0;
        }

        return (float) $dist[$key];
    }

    /**
     * Cambio temporal con retorno automático de la jornada habitual.
     * No depende de cron: weeklyHoursFor() resuelve por fecha con las tres asignaciones.
     *
     * @param  array{
     *     valid_from: string,
     *     valid_to: string,
     *     contract_profile_id?: ?int,
     *     weekly_hours?: ?float,
     *     reason?: ?string
     * }  $data
     * @return array{temporary: WorkforceEmployeeContractAssignment, return: WorkforceEmployeeContractAssignment}
     */
    public function assignTemporaryChange(User $actor, Employee $employee, array $data): array
    {
        $from = CarbonImmutable::parse($data['valid_from'])->startOfDay();
        $to = CarbonImmutable::parse($data['valid_to'])->startOfDay();
        if ($to->lt($from)) {
            throw ValidationException::withMessages([
                'temp_valid_to' => 'La fecha de fin debe ser igual o posterior al inicio.',
            ]);
        }

        $profileId = ! empty($data['contract_profile_id']) ? (int) $data['contract_profile_id'] : null;
        $manualHours = array_key_exists('weekly_hours', $data) && $data['weekly_hours'] !== null && $data['weekly_hours'] !== ''
            ? (float) $data['weekly_hours']
            : null;

        // Instantánea de la jornada habitual el día anterior al cambio.
        $baseline = $this->resolveForEmployee($employee, $from->subDay());
        if (! $baseline || ! $baseline->contract_profile_id) {
            throw ValidationException::withMessages([
                'temp_valid_from' => 'No hay jornada habitual que recuperar. Asigna primero un tipo de jornada estable.',
            ]);
        }
        $baselineProfileId = (int) $baseline->contract_profile_id;
        $baselineOverride = $baseline->weekly_hours_override;

        $profile = null;
        if ($profileId) {
            $profile = WorkforceContractProfile::query()
                ->where('company_id', $employee->company_id)
                ->where('is_active', true)
                ->find($profileId);
            if (! $profile) {
                throw ValidationException::withMessages([
                    'temp_contract_profile_id' => 'El tipo de jornada temporal no es válido para esta empresa.',
                ]);
            }
        }

        // Manual = mismas horas sobre el perfil habitual (override), sin mutar el catálogo.
        if (! $profile) {
            $profile = WorkforceContractProfile::query()->findOrFail($baselineProfileId);
            if ($manualHours === null) {
                throw ValidationException::withMessages([
                    'temp_weekly_hours' => 'Indica las horas semanales del periodo temporal.',
                ]);
            }
        }

        $override = null;
        if ($manualHours !== null && abs((float) ($profile->weekly_hours ?? -1) - $manualHours) >= 0.001) {
            $override = $manualHours;
        } elseif ($manualHours !== null && ! $profileId) {
            $override = $manualHours;
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        $group = (string) Str::uuid();

        return DB::transaction(function () use (
            $actor,
            $employee,
            $from,
            $to,
            $profile,
            $override,
            $baselineProfileId,
            $baselineOverride,
            $reason,
            $group
        ) {
            $fromStr = $from->toDateString();
            $toStr = $to->toDateString();
            $returnFrom = $to->addDay();
            $returnFromStr = $returnFrom->toDateString();
            $closeTo = $from->subDay()->toDateString();

            // Truncar lo que atraviesa el inicio del temporal.
            WorkforceEmployeeContractAssignment::query()
                ->where('employee_id', $employee->id)
                ->whereDate('valid_from', '<', $fromStr)
                ->where(function ($q) use ($fromStr) {
                    $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $fromStr);
                })
                ->lockForUpdate()
                ->get()
                ->each(function (WorkforceEmployeeContractAssignment $row) use ($closeTo) {
                    $row->valid_to = $closeTo;
                    $row->save();
                });

            // No sobrescribir en silencio otros cambios ya programados en el intervalo.
            $conflicting = WorkforceEmployeeContractAssignment::query()
                ->where('employee_id', $employee->id)
                ->whereDate('valid_from', '>=', $fromStr)
                ->whereDate('valid_from', '<=', $returnFromStr)
                ->lockForUpdate()
                ->with('profile')
                ->get();

            if ($conflicting->isNotEmpty()) {
                $first = $conflicting->sortBy('valid_from')->first();
                $label = $first->profile?->name
                    ?? ($first->weekly_hours_override !== null ? ($first->weekly_hours_override.' h') : 'otra jornada');
                $when = $first->valid_from?->format('d/m/Y') ?? $fromStr;
                throw ValidationException::withMessages([
                    'temp_valid_from' => 'Ya hay un cambio programado el '.$when.' ('.$label.'). '
                        .'Cancélalo o elige otras fechas para el cambio temporal.',
                ]);
            }

            $nextAfterReturn = WorkforceEmployeeContractAssignment::query()
                ->where('employee_id', $employee->id)
                ->whereDate('valid_from', '>', $returnFromStr)
                ->orderBy('valid_from')
                ->lockForUpdate()
                ->first();

            $returnTo = $nextAfterReturn
                ? CarbonImmutable::parse($nextAfterReturn->valid_from->toDateString())->subDay()->toDateString()
                : null;

            $this->assertNoOverlap((int) $employee->id, $from, $to);
            $this->assertNoOverlap((int) $employee->id, $returnFrom, $returnTo
                ? CarbonImmutable::parse($returnTo)
                : null);

            $temporary = WorkforceEmployeeContractAssignment::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'contract_profile_id' => $profile->id,
                'assignment_kind' => WorkforceEmployeeContractAssignment::KIND_TEMPORARY,
                'change_group' => $group,
                'valid_from' => $fromStr,
                'valid_to' => $toStr,
                'weekly_hours_override' => $override,
                'notes' => $reason !== '' ? $reason : 'Cambio temporal de jornada',
                'created_by' => $actor->id,
            ]);

            $return = WorkforceEmployeeContractAssignment::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'contract_profile_id' => $baselineProfileId,
                'assignment_kind' => WorkforceEmployeeContractAssignment::KIND_RETURN,
                'change_group' => $group,
                'valid_from' => $returnFromStr,
                'valid_to' => $returnTo,
                'weekly_hours_override' => $baselineOverride,
                'notes' => 'Retorno automático a la jornada habitual',
                'created_by' => $actor->id,
            ]);

            WorkforceAuditLog::create([
                'company_id' => $employee->company_id,
                'store_id' => null,
                'actor_user_id' => $actor->id,
                'action' => 'contract_assignment.temporary_created',
                'subject_type' => WorkforceEmployeeContractAssignment::class,
                'subject_id' => $temporary->id,
                'before' => null,
                'after' => [
                    'temporary' => $temporary->toArray(),
                    'return' => $return->toArray(),
                ],
            ]);

            app(MonthlyLaborBalanceService::class)->markOutdatedForEmployeePeriod(
                (int) $employee->company_id,
                (int) $employee->id,
                $from,
                $actor,
                'contract_temporary_changed',
            );

            return [
                'temporary' => $temporary->load('profile'),
                'return' => $return->load('profile'),
            ];
        });
    }

    /**
     * Cancela un cambio temporal y su retorno vinculado (si sigue programado o vigente).
     * Restaura la vigencia abierta de la jornada habitual previa.
     */
    public function cancelTemporaryChange(User $actor, WorkforceEmployeeContractAssignment $temporary): void
    {
        if (! $temporary->isTemporary() || ! $temporary->change_group) {
            throw ValidationException::withMessages([
                'assignment' => 'Solo se pueden cancelar cambios temporales.',
            ]);
        }

        DB::transaction(function () use ($actor, $temporary) {
            $group = $temporary->change_group;
            $employeeId = (int) $temporary->employee_id;
            $fromStr = $temporary->valid_from?->toDateString();

            $siblings = WorkforceEmployeeContractAssignment::query()
                ->where('employee_id', $employeeId)
                ->where('change_group', $group)
                ->lockForUpdate()
                ->get();

            $before = $siblings->map->toArray()->all();

            // Reabrir la asignación habitual truncada justo antes del temporal.
            if ($fromStr) {
                $previous = WorkforceEmployeeContractAssignment::query()
                    ->where('employee_id', $employeeId)
                    ->whereDate('valid_to', CarbonImmutable::parse($fromStr)->subDay()->toDateString())
                    ->orderByDesc('valid_from')
                    ->lockForUpdate()
                    ->first();
                if ($previous) {
                    $nextKept = WorkforceEmployeeContractAssignment::query()
                        ->where('employee_id', $employeeId)
                        ->where(function ($q) use ($group) {
                            $q->whereNull('change_group')->orWhere('change_group', '!=', $group);
                        })
                        ->whereDate('valid_from', '>', $previous->valid_from->toDateString())
                        ->orderBy('valid_from')
                        ->first();
                    $previous->valid_to = $nextKept
                        ? CarbonImmutable::parse($nextKept->valid_from->toDateString())->subDay()->toDateString()
                        : null;
                    $previous->save();
                }
            }

            foreach ($siblings as $row) {
                $row->delete();
            }

            WorkforceAuditLog::create([
                'company_id' => $temporary->company_id,
                'store_id' => null,
                'actor_user_id' => $actor->id,
                'action' => 'contract_assignment.temporary_cancelled',
                'subject_type' => WorkforceEmployeeContractAssignment::class,
                'subject_id' => $temporary->id,
                'before' => $before,
                'after' => null,
            ]);

            if ($fromStr) {
                app(MonthlyLaborBalanceService::class)->markOutdatedForEmployeePeriod(
                    (int) $temporary->company_id,
                    $employeeId,
                    CarbonImmutable::parse($fromStr),
                    $actor,
                    'contract_temporary_cancelled',
                );
            }
        });
    }

    /**
     * Ajusta las fechas de un cambio temporal programado (aún no finalizado) y su retorno.
     *
     * @param  array{valid_from: string, valid_to: string}  $data
     */
    public function rescheduleTemporaryChange(
        User $actor,
        WorkforceEmployeeContractAssignment $temporary,
        array $data,
    ): array {
        if (! $temporary->isTemporary() || ! $temporary->change_group) {
            throw ValidationException::withMessages([
                'assignment' => 'Solo se pueden reprogramar cambios temporales.',
            ]);
        }

        $from = CarbonImmutable::parse($data['valid_from'])->startOfDay();
        $to = CarbonImmutable::parse($data['valid_to'])->startOfDay();
        if ($to->lt($from)) {
            throw ValidationException::withMessages([
                'temp_valid_to' => 'La fecha de fin debe ser igual o posterior al inicio.',
            ]);
        }

        return DB::transaction(function () use ($actor, $temporary, $from, $to) {
            $return = WorkforceEmployeeContractAssignment::query()
                ->where('employee_id', $temporary->employee_id)
                ->where('change_group', $temporary->change_group)
                ->where('assignment_kind', WorkforceEmployeeContractAssignment::KIND_RETURN)
                ->lockForUpdate()
                ->first();

            if (! $return) {
                throw ValidationException::withMessages([
                    'assignment' => 'No se encontró el retorno vinculado al cambio temporal.',
                ]);
            }

            $before = ['temporary' => $temporary->toArray(), 'return' => $return->toArray()];
            $oldFrom = $temporary->valid_from?->toDateString();

            // Ajustar cierre de la habitual previa al nuevo inicio.
            if ($oldFrom) {
                $previous = WorkforceEmployeeContractAssignment::query()
                    ->where('employee_id', $temporary->employee_id)
                    ->whereDate('valid_to', CarbonImmutable::parse($oldFrom)->subDay()->toDateString())
                    ->orderByDesc('valid_from')
                    ->lockForUpdate()
                    ->first();
                if ($previous) {
                    $previous->valid_to = $from->subDay()->toDateString();
                    $previous->save();
                }
            }

            $temporary->valid_from = $from->toDateString();
            $temporary->valid_to = $to->toDateString();
            $temporary->save();

            $return->valid_from = $to->addDay()->toDateString();
            $return->save();

            WorkforceAuditLog::create([
                'company_id' => $temporary->company_id,
                'store_id' => null,
                'actor_user_id' => $actor->id,
                'action' => 'contract_assignment.temporary_rescheduled',
                'subject_type' => WorkforceEmployeeContractAssignment::class,
                'subject_id' => $temporary->id,
                'before' => $before,
                'after' => [
                    'temporary' => $temporary->fresh()->toArray(),
                    'return' => $return->fresh()->toArray(),
                ],
            ]);

            return [
                'temporary' => $temporary->fresh()->load('profile'),
                'return' => $return->fresh()->load('profile'),
            ];
        });
    }

    /**
     * Etiqueta de estado para historial (programado / vigente / temporal / finalizado / retorno).
     */
    public function assignmentStatusLabel(
        WorkforceEmployeeContractAssignment $row,
        ?CarbonImmutable $on = null,
    ): string {
        $on = ($on ?? CarbonImmutable::now())->startOfDay();
        $from = $row->valid_from?->toDateString();
        $to = $row->valid_to?->toDateString();
        $onStr = $on->toDateString();

        $active = $from && $from <= $onStr && ($to === null || $to >= $onStr);

        if ($row->isTemporary()) {
            if ($active) {
                return 'Temporal vigente';
            }
            if ($from && $from > $onStr) {
                return 'Temporal programado';
            }

            return 'Temporal finalizado';
        }

        if ($row->isReturn()) {
            if ($active) {
                return 'Retorno vigente';
            }
            if ($from && $from > $onStr) {
                return 'Retorno previsto';
            }

            return 'Retorno histórico';
        }

        if ($active) {
            return 'Actual';
        }
        if ($from && $from > $onStr) {
            return 'Programado';
        }

        return 'Histórico';
    }

    public function deactivate(User $actor, WorkforceContractProfile $profile): WorkforceContractProfile
    {
        return $this->update($actor, $profile, ['is_active' => false]);
    }

    public function uniqueCodeFor(int $companyId, string $name): string
    {
        $base = Str::upper(Str::slug($name, '_'));
        if ($base === '') {
            $base = 'PERFIL';
        }
        $base = Str::limit($base, 48, '');
        $code = $base;
        $i = 2;
        while (
            WorkforceContractProfile::query()
                ->where('company_id', $companyId)
                ->where('code', $code)
                ->exists()
        ) {
            $suffix = '_'.$i;
            $code = Str::limit($base, 64 - strlen($suffix), '').$suffix;
            $i++;
        }

        return $code;
    }

    private function assertNoOverlap(int $employeeId, CarbonImmutable $from, ?CarbonImmutable $to): void
    {
        $fromStr = $from->toDateString();
        $toStr = $to?->toDateString();

        $overlap = WorkforceEmployeeContractAssignment::query()
            ->where('employee_id', $employeeId)
            ->where(function ($q) use ($fromStr, $toStr) {
                $q->where(function ($inner) use ($fromStr, $toStr) {
                    $inner->whereDate('valid_from', '<=', $toStr ?? '9999-12-31')
                        ->where(function ($v) use ($fromStr) {
                            $v->whereNull('valid_to')->orWhereDate('valid_to', '>=', $fromStr);
                        });
                });
            })
            ->exists();

        if ($overlap) {
            throw ValidationException::withMessages([
                'valid_from' => 'El rango se solapa con otra asignación contractual del empleado.',
            ]);
        }
    }
}
