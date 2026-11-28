<?php

namespace App\Services\Workforce;

use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceStoreOperatingHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Horario habitual y día operativo por establecimiento (no altera fichajes originales).
 */
final class StoreOperatingHoursService
{
    /** Advertencia informativa: duración larga pero aceptable con +1d. */
    public const WARNING_DURATION_MINUTES = 12 * 60;

    /** Por encima de esto, exigir confirmación explícita de salida al día siguiente. */
    public const CONFIRM_DURATION_MINUTES = 14 * 60;

    /** Descanso mínimo sugerido entre jornadas (informativo). */
    public const SUGGESTED_REST_MINUTES = 11 * 60;

    /**
     * @return array{
     *   config: ?WorkforceStoreOperatingHours,
     *   opening_time: ?string,
     *   closing_time: ?string,
     *   closes_next_day: bool,
     *   operational_day_start: ?string,
     *   timezone: string,
     *   version: ?int,
     *   configured: bool
     * }
     */
    public function resolveForStore(int $companyId, int $storeId, ?CarbonImmutable $on = null): array
    {
        $cfg = $this->resolveActiveConfig($companyId, $storeId, $on);
        $tz = $cfg?->timezone ?: 'Europe/Madrid';

        return [
            'config' => $cfg,
            'opening_time' => $cfg?->openingTimeHm(),
            'closing_time' => $cfg?->closingTimeHm(),
            'closes_next_day' => (bool) ($cfg?->closes_next_day ?? false),
            'operational_day_start' => $cfg?->operationalDayStartHm(),
            'timezone' => $tz,
            'version' => $cfg?->version,
            'configured' => $cfg !== null,
        ];
    }

    public function resolveActiveConfig(int $companyId, int $storeId, ?CarbonImmutable $on = null): ?WorkforceStoreOperatingHours
    {
        $at = ($on ?? CarbonImmutable::now('UTC'))->utc();

        // Vigencia por effective_from/to: permite interpretar histórico aunque is_active=false.
        return WorkforceStoreOperatingHours::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('effective_from', '<=', $at)
            ->where(function ($q) use ($at) {
                $q->whereNull('effective_to')->orWhere('effective_to', '>', $at);
            })
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Reconcilia apertura/cierre con el indicador de día siguiente.
     * - cierre < apertura → fuerza +1 día
     * - cierre > apertura → mismo día
     * - iguales → exige equal_hours_intent: full_day | clear
     *
     * @return array{opening_time:?string,closing_time:?string,closes_next_day:bool}
     */
    public function reconcileStoreHours(
        ?string $openingTime,
        ?string $closingTime,
        ?bool $closesNextDayInput = null,
        ?string $equalHoursIntent = null,
    ): array {
        $opening = $this->normalizeTime($openingTime);
        $closing = $this->normalizeTime($closingTime);

        if ($opening === null && $closing === null) {
            return [
                'opening_time' => null,
                'closing_time' => null,
                'closes_next_day' => false,
            ];
        }

        if ($opening === null || $closing === null) {
            throw ValidationException::withMessages([
                'closing_time' => 'Indica apertura y cierre, o deja ambos vacíos.',
            ]);
        }

        $o = CarbonImmutable::parse('2000-01-01 '.$opening.':00');
        $c = CarbonImmutable::parse('2000-01-01 '.$closing.':00');

        if ($c->equalTo($o)) {
            $intent = is_string($equalHoursIntent) ? trim($equalHoursIntent) : '';
            if ($intent === 'clear') {
                return [
                    'opening_time' => null,
                    'closing_time' => null,
                    'closes_next_day' => false,
                ];
            }
            if ($intent === 'full_day') {
                return [
                    'opening_time' => $opening,
                    'closing_time' => $closing,
                    'closes_next_day' => true,
                ];
            }
            throw ValidationException::withMessages([
                'equal_hours_intent' => 'Apertura y cierre son iguales. Elige si son 24 horas (+1 día) o un horario vacío.',
            ]);
        }

        if ($c->lt($o)) {
            // Cierre anterior a apertura → cierra al día siguiente (no se puede contradecir).
            return [
                'opening_time' => $opening,
                'closing_time' => $closing,
                'closes_next_day' => true,
            ];
        }

        // Cierre posterior a apertura → mismo día civil (ignora un +1d contradictorio).
        return [
            'opening_time' => $opening,
            'closing_time' => $closing,
            'closes_next_day' => false,
        ];
    }

    /**
     * Publica una nueva versión y cierra la vigencia anterior (histórico intacto).
     *
     * @param  array{
     *   opening_time?: string|null,
     *   closing_time?: string|null,
     *   closes_next_day?: bool,
     *   equal_hours_intent?: string|null,
     *   operational_day_start?: string|null,
     *   timezone?: string|null,
     *   change_notes?: string|null
     * }  $input
     */
    public function publish(User $actor, int $companyId, int $storeId, array $input): WorkforceStoreOperatingHours
    {
        $reconciled = $this->reconcileStoreHours(
            $input['opening_time'] ?? null,
            $input['closing_time'] ?? null,
            isset($input['closes_next_day']) ? (bool) $input['closes_next_day'] : null,
            isset($input['equal_hours_intent']) ? (string) $input['equal_hours_intent'] : null,
        );
        $opening = $reconciled['opening_time'];
        $closing = $reconciled['closing_time'];
        $closesNextDay = $reconciled['closes_next_day'];
        $opStart = $this->normalizeTime($input['operational_day_start'] ?? null);
        $timezone = trim((string) ($input['timezone'] ?? 'Europe/Madrid')) ?: 'Europe/Madrid';

        return DB::transaction(function () use ($actor, $companyId, $storeId, $opening, $closing, $opStart, $closesNextDay, $timezone, $input) {
            $now = CarbonImmutable::now('UTC');
            $current = WorkforceStoreOperatingHours::query()
                ->where('company_id', $companyId)
                ->where('store_id', $storeId)
                ->where('is_active', true)
                ->orderByDesc('version')
                ->first();

            $before = $current?->toArray();
            if ($current) {
                $current->effective_to = $now;
                $current->is_active = false;
                $current->save();
            }

            $created = WorkforceStoreOperatingHours::query()->create([
                'uuid' => (string) Str::uuid(),
                'company_id' => $companyId,
                'store_id' => $storeId,
                'version' => ((int) ($current?->version ?? 0)) + 1,
                'effective_from' => $now,
                'effective_to' => null,
                'is_active' => true,
                'opening_time' => $opening ? $opening.':00' : null,
                'closing_time' => $closing ? $closing.':00' : null,
                'closes_next_day' => $closesNextDay,
                'operational_day_start' => $opStart ? $opStart.':00' : null,
                'timezone' => $timezone,
                'created_by' => $actor->id,
                'change_notes' => $input['change_notes'] ?? null,
            ]);

            WorkforceAuditLog::query()->create([
                'company_id' => $companyId,
                'store_id' => $storeId,
                'actor_user_id' => $actor->id,
                'action' => 'store_operating_hours.published',
                'subject_type' => WorkforceStoreOperatingHours::class,
                'subject_id' => $created->id,
                'before' => $before,
                'after' => $created->toArray(),
            ]);

            return $created;
        });
    }

    /**
     * Interpreta inicio/fin civiles de un turno (posiblemente nocturno).
     *
     * @param  int|null  $endDayOffset  null=auto; 0=mismo día; 1=día siguiente
     * @param  array{
     *   start_offset?: string|null,
     *   end_offset?: string|null,
     *   start_instant?: string|null,
     *   end_instant?: string|null
     * }  $options  Offset ISO (±HH:MM) o instante real si la hora local es ambigua (DST).
     * @return array{
     *   starts_at: string,
     *   ends_at: string,
     *   crosses_midnight: bool,
     *   duration_minutes: int,
     *   end_label: string,
     *   warnings: list<array{code:string,level:string,message:string}>,
     *   requires_end_day_confirmation: bool,
     *   requires_dst_clarification: bool,
     *   ambiguous_local_times: list<string>,
     *   blocked: bool,
     *   block_message: ?string
     * }
     */
    public function resolveSlot(
        string $date,
        string $startTime,
        string $endTime,
        int $companyId,
        int $storeId,
        ?int $endDayOffset = null,
        ?CarbonImmutable $asOf = null,
        array $options = [],
    ): array {
        $resolved = $this->resolveForStore($companyId, $storeId, $asOf);
        $tz = $resolved['timezone'];
        $startHm = $this->normalizeTime($startTime);
        $endHm = $this->normalizeTime($endTime);
        if (! $startHm || ! $endHm) {
            throw ValidationException::withMessages([
                'slots' => 'Indica hora de inicio y fin válidas.',
            ]);
        }

        $warnings = [];
        $requiresConfirm = false;
        $requiresDst = false;
        $requiresValidLocal = false;
        $ambiguousLocals = [];
        $nonexistentLocals = [];
        $blocked = false;
        $blockMessage = null;

        $startParsed = $this->parseLocalCivilTime(
            $date,
            $startHm,
            $tz,
            $options['start_instant'] ?? null,
            $options['start_offset'] ?? null,
        );
        if (! empty($startParsed['nonexistent'])) {
            $requiresValidLocal = true;
            $nonexistentLocals[] = $startHm;
            $blocked = true;
            $blockMessage = sprintf(
                'La hora de entrada %s no existe ese día (cambio al horario de verano). Elige una hora válida; no se desplaza automáticamente.',
                $startHm
            );
        } elseif ($startParsed['ambiguous'] && ! $startParsed['resolved']) {
            $requiresDst = true;
            $ambiguousLocals[] = $startHm;
            $blocked = true;
            $blockMessage = sprintf(
                'Esa noche el reloj se atrasa y hay dos horas %s. Elige la primera o la segunda antes de guardar.',
                $startHm
            );
        }

        // Decidir +1d por reloj civil (no por instante DST).
        $crosses = false;
        $endDate = $date;
        $startMins = $this->hmToMinutes($startHm);
        $endMins = $this->hmToMinutes($endHm);

        if ($endDayOffset === 0) {
            $crosses = false;
            $endDate = $date;
        } elseif ($endDayOffset === 1) {
            $crosses = true;
            $endDate = CarbonImmutable::parse($date, $tz)->addDay()->toDateString();
        } elseif ($endMins <= $startMins) {
            $crosses = true;
            $endDate = CarbonImmutable::parse($date, $tz)->addDay()->toDateString();
        }

        $endParsed = $this->parseLocalCivilTime(
            $endDate,
            $endHm,
            $tz,
            $options['end_instant'] ?? null,
            $options['end_offset'] ?? null,
        );
        if (! empty($endParsed['nonexistent'])) {
            $requiresValidLocal = true;
            $nonexistentLocals[] = $endHm;
            $blocked = true;
            $blockMessage = sprintf(
                'La hora de salida %s no existe ese día (cambio al horario de verano). Elige una hora válida; no se desplaza automáticamente.',
                $endHm
            );
        } elseif ($endParsed['ambiguous'] && ! $endParsed['resolved']) {
            $requiresDst = true;
            $ambiguousLocals[] = $endHm;
            $blocked = true;
            $blockMessage = sprintf(
                'Esa noche el reloj se atrasa y hay dos horas %s. Elige la primera o la segunda antes de guardar.',
                $endHm
            );
        }

        $starts = $startParsed['carbon'];
        $ends = $endParsed['carbon'];
        if ($starts === null && ! $blocked) {
            $starts = CarbonImmutable::parse($date.' '.$startHm.':00', $tz);
        }
        if ($ends === null && ! $blocked) {
            $ends = CarbonImmutable::parse($endDate.' '.$endHm.':00', $tz);
        }
        // Placeholders solo para estructura cuando falta aclaración DST/hora inválida.
        $starts ??= CarbonImmutable::parse($date.' '.$startHm.':00', $tz);
        $ends ??= CarbonImmutable::parse($endDate.' '.$endHm.':00', $tz);

        if ($endDayOffset === 0 && $ends->lte($starts) && ! $blocked) {
            $blocked = true;
            $blockMessage = 'Si la salida es el mismo día, debe ser posterior a la entrada.';
        }

        if ($crosses && $endDayOffset === null && ! $blocked) {
            $durationProbe = $ends->gt($starts) ? (int) $starts->diffInMinutes($ends) : 0;
            if ($durationProbe >= self::CONFIRM_DURATION_MINUTES) {
                $requiresConfirm = true;
                $blocked = true;
                $blockMessage = sprintf(
                    'Salida %s implica %s h (+1 día). Confirma explícitamente que termina al día siguiente (o corrige la hora).',
                    $endHm,
                    $this->formatHoursLabel($durationProbe)
                );
            } elseif ($durationProbe >= self::WARNING_DURATION_MINUTES) {
                $warnings[] = $this->warning(
                    'exceptional_duration',
                    'warning',
                    sprintf('Duración excepcional: %s (%s–%s +1 día).', $this->formatHoursLabel($durationProbe), $startHm, $endHm)
                );
            }
        }

        $duration = (! $requiresDst && ! $requiresValidLocal && $ends->gt($starts))
            ? (int) $starts->diffInMinutes($ends)
            : 0;

        if (! $blocked && $duration >= self::WARNING_DURATION_MINUTES) {
            $hasExceptional = collect($warnings)->contains(fn ($w) => $w['code'] === 'exceptional_duration');
            if (! $hasExceptional) {
                $warnings[] = $this->warning(
                    'exceptional_duration',
                    'warning',
                    sprintf('Duración excepcional: %s.', $this->formatHoursLabel($duration))
                );
            }
        }

        if ($resolved['configured'] && $resolved['opening_time'] && $resolved['closing_time'] && ! $blocked) {
            if ($this->isOutsideHabitualHours($starts, $ends, $resolved)) {
                $warnings[] = $this->warning(
                    'outside_opening_hours',
                    'info',
                    sprintf(
                        'Fuera del horario habitual del establecimiento (%s–%s%s).',
                        $resolved['opening_time'],
                        $resolved['closing_time'],
                        $resolved['closes_next_day'] ? ' +1d' : ''
                    )
                );
            }
        }

        $endLabel = $endHm.($crosses ? ' (+1 día)' : '');
        $startOffset = $startParsed['resolved'] && $startParsed['carbon']
            ? $startParsed['carbon']->format('P')
            : null;
        $endOffset = $endParsed['resolved'] && $endParsed['carbon']
            ? $endParsed['carbon']->format('P')
            : null;

        return [
            'starts_at' => $starts->format('Y-m-d H:i:s'),
            'ends_at' => $ends->format('Y-m-d H:i:s'),
            'crosses_midnight' => $crosses,
            'duration_minutes' => $duration,
            'duration_label' => $this->formatHoursLabel($duration),
            'end_label' => $endLabel,
            'warnings' => $warnings,
            'requires_end_day_confirmation' => $requiresConfirm,
            'requires_dst_clarification' => $requiresDst,
            'requires_valid_local_time' => $requiresValidLocal,
            'ambiguous_local_times' => array_values(array_unique($ambiguousLocals)),
            'nonexistent_local_times' => array_values(array_unique($nonexistentLocals)),
            'start_dst' => $this->dstUiPayload($date, $startHm, $startParsed),
            'end_dst' => $this->dstUiPayload($endDate, $endHm, $endParsed),
            'start_offset' => $startOffset,
            'end_offset' => $endOffset,
            'starts_utc_offset_minutes' => $startOffset ? $this->offsetToMinutes($startOffset) : null,
            'ends_utc_offset_minutes' => $endOffset ? $this->offsetToMinutes($endOffset) : null,
            'blocked' => $blocked,
            'block_message' => $blockMessage,
        ];
    }

    /**
     * @param  array{carbon:?CarbonImmutable,ambiguous:bool,nonexistent?:bool,resolved:bool,offsets:list<string>}  $parsed
     * @return array{
     *   date:string,
     *   time:string,
     *   ambiguous:bool,
     *   nonexistent:bool,
     *   resolved:bool,
     *   offsets:list<string>,
     *   choices:list<array{offset:string,label:string,occurrence:int}>
     * }
     */
    public function dstUiPayload(string $date, string $hm, array $parsed): array
    {
        $offsets = $parsed['offsets'] ?? [];
        $choices = [];
        foreach (array_values($offsets) as $i => $offset) {
            $occurrence = $i + 1;
            $word = $occurrence === 1 ? 'Primera' : ($occurrence === 2 ? 'Segunda' : $occurrence.'ª');
            $choices[] = [
                'offset' => $offset,
                'occurrence' => $occurrence,
                'label' => sprintf('%s %s — UTC%s', $word, $hm, $offset),
            ];
        }

        return [
            'date' => $date,
            'time' => $hm,
            'ambiguous' => (bool) ($parsed['ambiguous'] ?? false),
            'nonexistent' => (bool) ($parsed['nonexistent'] ?? false),
            'resolved' => (bool) ($parsed['resolved'] ?? false),
            'offsets' => $offsets,
            'choices' => $choices,
        ];
    }

    /**
     * @return array{carbon:?CarbonImmutable,ambiguous:bool,nonexistent:bool,resolved:bool,offsets:list<string>}
     */
    public function parseLocalCivilTime(
        string $date,
        string $hm,
        string $timezone,
        ?string $instant = null,
        ?string $offset = null,
    ): array {
        $hm = $this->normalizeTime($hm) ?? $hm;
        $offsets = $this->ambiguousOffsetsForLocal($date, $hm, $timezone);
        $ambiguous = count($offsets) > 1;
        $nonexistent = $this->isNonexistentLocalTime($date, $hm, $timezone);

        if (is_string($instant) && trim($instant) !== '') {
            $carbon = CarbonImmutable::parse(trim($instant))->timezone($timezone);

            return [
                'carbon' => $carbon,
                'ambiguous' => $ambiguous,
                'nonexistent' => false,
                'resolved' => true,
                'offsets' => $offsets,
            ];
        }

        if (is_string($offset) && preg_match('/^([+-])(\d{2}):?(\d{2})$/', trim($offset), $m)) {
            $signed = $m[1].$m[2].':'.$m[3];
            if ($nonexistent && ! $ambiguous) {
                return [
                    'carbon' => null,
                    'ambiguous' => false,
                    'nonexistent' => true,
                    'resolved' => false,
                    'offsets' => [],
                ];
            }
            $carbon = CarbonImmutable::parse($date.' '.$hm.':00'.$signed)->timezone($timezone);

            return [
                'carbon' => $carbon,
                'ambiguous' => $ambiguous,
                'nonexistent' => false,
                'resolved' => true,
                'offsets' => $offsets,
            ];
        }

        if ($nonexistent) {
            return [
                'carbon' => null,
                'ambiguous' => false,
                'nonexistent' => true,
                'resolved' => false,
                'offsets' => [],
            ];
        }

        if ($ambiguous) {
            return [
                'carbon' => null,
                'ambiguous' => true,
                'nonexistent' => false,
                'resolved' => false,
                'offsets' => $offsets,
            ];
        }

        return [
            'carbon' => CarbonImmutable::parse($date.' '.$hm.':00', $timezone),
            'ambiguous' => false,
            'nonexistent' => false,
            'resolved' => true,
            'offsets' => $offsets,
        ];
    }

    public function isNonexistentLocalTime(string $date, string $hm, string $timezone): bool
    {
        $hm = $this->normalizeTime($hm);
        if (! $hm) {
            return false;
        }
        if (count($this->ambiguousOffsetsForLocal($date, $hm, $timezone)) > 1) {
            return false;
        }
        $parsed = CarbonImmutable::parse($date.' '.$hm.':00', $timezone);

        return $parsed->format('Y-m-d H:i') !== ($date.' '.$hm);
    }

    public function offsetToMinutes(string $offset): int
    {
        if (! preg_match('/^([+-])(\d{2}):?(\d{2})$/', trim($offset), $m)) {
            return 0;
        }
        $minutes = ((int) $m[2] * 60) + (int) $m[3];

        return $m[1] === '-' ? -$minutes : $minutes;
    }

    /**
     * Mueve una fecha civil sin pasar por Europe/Madrid, para no desplazar
     * horas que no existen o que se repiten en el cambio de horario.
     *
     * @return array{date:string,time:string}
     */
    public function shiftWallClock(string $rawDateTime, int $deltaDays = 0): array
    {
        $raw = str_replace('T', ' ', trim($rawDateTime));
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})[ ](\d{2}):(\d{2})/', $raw, $m)) {
            throw ValidationException::withMessages([
                'slots' => 'Franja horaria con fecha u hora no válida.',
            ]);
        }
        $date = CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3], 12, 0, 0, 'UTC')
            ->addDays($deltaDays);

        return [
            'date' => $date->toDateString(),
            'time' => $m[4].':'.$m[5],
        ];
    }

    public function minutesToOffset(int $minutes): string
    {
        $sign = $minutes < 0 ? '-' : '+';
        $abs = abs($minutes);

        return sprintf('%s%02d:%02d', $sign, intdiv($abs, 60), $abs % 60);
    }

    /**
     * @return list<string> offsets ISO (±HH:MM) que corresponden a esa hora civil
     */
    public function ambiguousOffsetsForLocal(string $date, string $hm, string $timezone): array
    {
        $hm = $this->normalizeTime($hm);
        if (! $hm) {
            return [];
        }
        $tz = new \DateTimeZone($timezone);
        $probe = CarbonImmutable::parse($date.' '.$hm.':00', $timezone);
        $found = [];
        $target = $date.' '.$hm;
        for ($delta = -4 * 3600; $delta <= 4 * 3600; $delta += 60) {
            $candidate = CarbonImmutable::createFromTimestampUTC($probe->getTimestamp() + $delta)->timezone($timezone);
            if ($candidate->format('Y-m-d H:i') === $target) {
                $found[$candidate->format('P')] = true;
            }
        }

        return array_keys($found);
    }

    /**
     * @param  list<array{starts_at:string,ends_at:string}>  $previousSlots
     * @return list<array{code:string,level:string,message:string}>
     */
    public function restWarningsBetween(array $previousSlots, string $nextStartsAt, string $timezone = 'Europe/Madrid'): array
    {
        if ($previousSlots === []) {
            return [];
        }
        $next = CarbonImmutable::parse($nextStartsAt, $timezone);
        $lastEnd = null;
        foreach ($previousSlots as $slot) {
            $end = CarbonImmutable::parse($slot['ends_at'], $timezone);
            if ($lastEnd === null || $end->gt($lastEnd)) {
                $lastEnd = $end;
            }
        }
        if (! $lastEnd || $next->lte($lastEnd)) {
            return [];
        }
        $gap = (int) $lastEnd->diffInMinutes($next);
        if ($gap < self::SUGGESTED_REST_MINUTES) {
            return [[
                'code' => 'insufficient_rest',
                'level' => 'warning',
                'message' => sprintf(
                    'Descanso corto entre jornadas: %s (sugerido ≥ %s).',
                    $this->formatHoursLabel($gap),
                    $this->formatHoursLabel(self::SUGGESTED_REST_MINUTES)
                ),
            ]];
        }

        return [];
    }

    /**
     * Reinterpreta horas civiles en una fecha de destino (copiar/pegar/semana/plantilla).
     * Un día normal se resuelve con el offset real de esa fecha. Una hora repetida
     * no se elige sola: solo se acepta un offset preferido si el llamador confirma
     * que esa elección pertenece a la fecha de destino (pegar el mismo día).
     *
     * @return array{
     *   starts_at: string,
     *   ends_at: string,
     *   starts_utc_offset_minutes: ?int,
     *   ends_utc_offset_minutes: ?int,
     *   duration_minutes: int,
     *   crosses_midnight: bool
     * }
     */
    public function reconcileCopiedSlot(
        string $planningDate,
        string $startTime,
        string $endTime,
        int $companyId,
        int $storeId,
        ?int $endDayOffset = null,
        ?string $preferredStartOffset = null,
        ?string $preferredEndOffset = null,
        bool $honorAmbiguousPreference = false,
    ): array {
        $probe = $this->resolveSlot(
            $planningDate,
            $startTime,
            $endTime,
            $companyId,
            $storeId,
            $endDayOffset,
        );

        if (! $probe['blocked']) {
            return $this->slotPersistPayload($probe);
        }

        if (! empty($probe['requires_valid_local_time'])) {
            throw ValidationException::withMessages([
                'slots' => $probe['block_message']
                    ?: 'La hora no existe en la fecha de destino (cambio al horario de verano). Corrígela antes de copiar.',
            ]);
        }

        $startOff = $honorAmbiguousPreference
            ? $this->preferredOffsetIfValid($preferredStartOffset, $probe['start_dst'] ?? null)
            : null;
        $endOff = $honorAmbiguousPreference
            ? $this->preferredOffsetIfValid($preferredEndOffset, $probe['end_dst'] ?? null)
            : null;

        $needsStart = ! empty($probe['start_dst']['ambiguous']) && empty($probe['start_dst']['resolved']);
        $needsEnd = ! empty($probe['end_dst']['ambiguous']) && empty($probe['end_dst']['resolved']);

        if (($needsStart && $startOff === null) || ($needsEnd && $endOff === null)) {
            throw ValidationException::withMessages([
                'slots' => $probe['block_message']
                    ?: 'La fecha de destino tiene una hora repetida por el cambio de horario. Ábrela en el editor y elige la primera o la segunda ocurrencia.',
            ]);
        }

        $resolved = $this->resolveSlot(
            $planningDate,
            $startTime,
            $endTime,
            $companyId,
            $storeId,
            $endDayOffset,
            null,
            [
                'start_offset' => $startOff,
                'end_offset' => $endOff,
            ],
        );

        if ($resolved['blocked']) {
            throw ValidationException::withMessages([
                'slots' => $resolved['block_message']
                    ?: 'No se pudo reinterpretar el turno en la fecha de destino.',
            ]);
        }

        return $this->slotPersistPayload($resolved);
    }

    /**
     * @param  array<string, mixed>  $resolved
     * @return array{
     *   starts_at: string,
     *   ends_at: string,
     *   starts_utc_offset_minutes: ?int,
     *   ends_utc_offset_minutes: ?int,
     *   duration_minutes: int,
     *   crosses_midnight: bool
     * }
     */
    public function slotPersistPayload(array $resolved): array
    {
        return [
            'starts_at' => $resolved['starts_at'],
            'ends_at' => $resolved['ends_at'],
            'starts_utc_offset_minutes' => $resolved['starts_utc_offset_minutes'] ?? null,
            'ends_utc_offset_minutes' => $resolved['ends_utc_offset_minutes'] ?? null,
            'duration_minutes' => (int) ($resolved['duration_minutes'] ?? 0),
            'crosses_midnight' => (bool) ($resolved['crosses_midnight'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $dst
     */
    private function preferredOffsetIfValid(?string $preferred, ?array $dst): ?string
    {
        if ($preferred === null || trim($preferred) === '' || ! is_array($dst)) {
            return null;
        }
        $preferred = trim($preferred);
        $offsets = $dst['offsets'] ?? [];
        foreach ($offsets as $offset) {
            if ($offset === $preferred) {
                return $preferred;
            }
        }

        return null;
    }

    private function isOutsideHabitualHours(CarbonImmutable $starts, CarbonImmutable $ends, array $resolved): bool
    {
        $tz = $resolved['timezone'];
        $open = CarbonImmutable::parse($starts->toDateString().' '.$resolved['opening_time'].':00', $tz);
        $close = CarbonImmutable::parse($starts->toDateString().' '.$resolved['closing_time'].':00', $tz);
        if ($resolved['closes_next_day'] || $close->lte($open)) {
            $close = $close->addDay();
        }
        // Margen: inicio antes de apertura o fin después de cierre habitual.
        return $starts->lt($open) || $ends->gt($close);
    }

    /**
     * @return array{code:string,level:string,message:string}
     */
    private function warning(string $code, string $level, string $message): array
    {
        return compact('code', 'level', 'message');
    }

    private function formatHoursLabel(int $minutes): string
    {
        $h = intdiv(max(0, $minutes), 60);
        $m = max(0, $minutes) % 60;

        return sprintf('%d:%02d', $h, $m);
    }

    private function hmToMinutes(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hm));

        return ($h * 60) + $m;
    }

    private function normalizeTime(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $value, $m)) {
            $h = (int) $m[1];
            $min = (int) $m[2];
            if ($h > 23 || $min > 59) {
                return null;
            }

            return sprintf('%02d:%02d', $h, $min);
        }

        return null;
    }
}
