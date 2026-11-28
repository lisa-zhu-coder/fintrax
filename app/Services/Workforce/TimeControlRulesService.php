<?php

namespace App\Services\Workforce;

use App\Models\User;
use App\Models\WorkforceTimeControlConfig;
use App\Support\Workforce\WorkforceDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reglas de propuesta administrativa para Validación (no alteran fichajes originales).
 */
final class TimeControlRulesService
{
    public const SOURCE_PLANNED = 'planned';

    public const SOURCE_PUNCHED = 'punched';

    public const SOURCE_MANUAL = 'manual';

    /**
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return [
            'early_arrival' => self::SOURCE_PLANNED,
            'late_arrival' => self::SOURCE_PUNCHED,
            'early_departure' => self::SOURCE_PUNCHED,
            'late_departure' => self::SOURCE_PLANNED,
            'tolerance_early_arrival_minutes' => 5,
            'tolerance_late_arrival_minutes' => 5,
            'tolerance_early_departure_minutes' => 5,
            'tolerance_late_departure_minutes' => 5,
            'rounding_minutes' => 0,
            'breaks_mode' => 'prepare_only',
        ];
    }

    public function resolveActiveConfig(int $companyId, ?int $storeId = null): ?WorkforceTimeControlConfig
    {
        $now = CarbonImmutable::now('UTC');

        if ($storeId) {
            $storeCfg = WorkforceTimeControlConfig::query()
                ->where('company_id', $companyId)
                ->where('store_id', $storeId)
                ->where('is_active', true)
                ->where('effective_from', '<=', $now)
                ->where(function ($q) use ($now) {
                    $q->whereNull('effective_to')->orWhere('effective_to', '>', $now);
                })
                ->orderByDesc('version')
                ->first();
            if ($storeCfg) {
                return $storeCfg;
            }
        }

        return WorkforceTimeControlConfig::query()
            ->where('company_id', $companyId)
            ->whereNull('store_id')
            ->where('is_active', true)
            ->where('effective_from', '<=', $now)
            ->where(function ($q) use ($now) {
                $q->whereNull('effective_to')->orWhere('effective_to', '>', $now);
            })
            ->orderByDesc('version')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function resolvedRules(int $companyId, ?int $storeId = null): array
    {
        $cfg = $this->resolveActiveConfig($companyId, $storeId);
        $rules = array_merge($this->defaults(), is_array($cfg?->rules) ? $cfg->rules : []);

        return [
            'config' => $cfg,
            'config_id' => $cfg?->id,
            'version' => $cfg?->version,
            'scope' => $cfg ? ($cfg->store_id ? 'store' : 'company') : 'defaults',
            'rules' => $rules,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function publish(User $actor, int $companyId, ?int $storeId, array $input, ?string $notes = null): WorkforceTimeControlConfig
    {
        $rules = array_merge($this->defaults(), [
            'early_arrival' => $this->assertSource($input['early_arrival'] ?? self::SOURCE_PLANNED),
            'late_arrival' => $this->assertSource($input['late_arrival'] ?? self::SOURCE_PUNCHED),
            'early_departure' => $this->assertSource($input['early_departure'] ?? self::SOURCE_PUNCHED),
            'late_departure' => $this->assertSource($input['late_departure'] ?? self::SOURCE_PLANNED),
            'tolerance_early_arrival_minutes' => max(0, (int) ($input['tolerance_early_arrival_minutes'] ?? 5)),
            'tolerance_late_arrival_minutes' => max(0, (int) ($input['tolerance_late_arrival_minutes'] ?? 5)),
            'tolerance_early_departure_minutes' => max(0, (int) ($input['tolerance_early_departure_minutes'] ?? 5)),
            'tolerance_late_departure_minutes' => max(0, (int) ($input['tolerance_late_departure_minutes'] ?? 5)),
            'rounding_minutes' => in_array((int) ($input['rounding_minutes'] ?? 0), [0, 5, 10, 15], true)
                ? (int) ($input['rounding_minutes'] ?? 0)
                : 0,
            'breaks_mode' => 'prepare_only',
        ]);

        return DB::transaction(function () use ($actor, $companyId, $storeId, $rules, $notes) {
            $now = CarbonImmutable::now('UTC');
            $q = WorkforceTimeControlConfig::query()
                ->where('company_id', $companyId)
                ->where('is_active', true);
            if ($storeId) {
                $q->where('store_id', $storeId);
            } else {
                $q->whereNull('store_id');
            }
            $current = $q->orderByDesc('version')->first();
            if ($current) {
                $current->effective_to = $now;
                $current->is_active = false;
                $current->save();
            }

            $nextVersion = ((int) ($current?->version ?? 0)) + 1;

            return WorkforceTimeControlConfig::query()->create([
                'uuid' => (string) Str::uuid(),
                'company_id' => $companyId,
                'store_id' => $storeId,
                'version' => $nextVersion,
                'effective_from' => $now,
                'effective_to' => null,
                'is_active' => true,
                'rules' => $rules,
                'created_by' => $actor->id,
                'change_notes' => $notes,
            ]);
        });
    }

    /**
     * Propone intervalo validado a partir de planificado vs fichado.
     *
     * @param  array{starts_at?: mixed, ends_at?: mixed}|null  $planned
     * @param  array{clock_in?: mixed, clock_out?: mixed}|null  $punched
     * @return array{
     *   intervals: list<array>,
     *   meta: array,
     *   warnings: list<string>,
     *   requires_manual: bool,
     *   differs_from_effective: bool
     * }
     */
    public function proposeForInterval(
        int $companyId,
        ?int $storeId,
        ?array $planned,
        ?array $punched,
        ?string $timezone = null,
    ): array {
        $resolved = $this->resolvedRules($companyId, $storeId);
        $rules = $resolved['rules'];
        $tz = WorkforceDateTime::displayTimezone($timezone);

        $plannedIn = isset($planned['starts_at']) ? WorkforceDateTime::civil($planned['starts_at'], $tz) : null;
        $plannedOut = isset($planned['ends_at']) ? WorkforceDateTime::civil($planned['ends_at'], $tz) : null;
        $punchedIn = isset($punched['clock_in']) ? WorkforceDateTime::instant($punched['clock_in']) : null;
        $punchedOut = isset($punched['clock_out']) ? WorkforceDateTime::instant($punched['clock_out']) : null;

        $warnings = [];
        $requiresManual = false;

        if (! $plannedIn || ! $plannedOut) {
            if ($punchedIn && $punchedOut) {
                return [
                    'intervals' => [[
                        'start' => WorkforceDateTime::toIsoUtc($punchedIn),
                        'end' => WorkforceDateTime::toIsoUtc($punchedOut),
                        'source' => self::SOURCE_PUNCHED,
                    ]],
                    'meta' => [
                        'config_id' => $resolved['config_id'],
                        'version' => $resolved['version'],
                        'scope' => $resolved['scope'],
                        'entry_rule' => 'no_plan',
                        'exit_rule' => 'no_plan',
                        'entry_source' => self::SOURCE_PUNCHED,
                        'exit_source' => self::SOURCE_PUNCHED,
                    ],
                    'warnings' => ['Sin planificación publicada: se propone el fichaje.'],
                    'requires_manual' => false,
                    'differs_from_effective' => false,
                ];
            }

            return [
                'intervals' => [],
                'meta' => [
                    'config_id' => $resolved['config_id'],
                    'version' => $resolved['version'],
                    'scope' => $resolved['scope'],
                ],
                'warnings' => ['Sin planificación ni fichaje completo.'],
                'requires_manual' => true,
                'differs_from_effective' => false,
            ];
        }

        if (! $punchedIn || ! $punchedOut) {
            return [
                'intervals' => [],
                'meta' => [
                    'config_id' => $resolved['config_id'],
                    'version' => $resolved['version'],
                    'scope' => $resolved['scope'],
                ],
                'warnings' => ['Fichaje incompleto: revisión manual.'],
                'requires_manual' => true,
                'differs_from_effective' => false,
            ];
        }

        $pInLocal = $punchedIn->timezone($tz);
        $pOutLocal = $punchedOut->timezone($tz);

        $entryDelta = $pInLocal->getTimestamp() - $plannedIn->getTimestamp(); // <0 early
        $exitDelta = $pOutLocal->getTimestamp() - $plannedOut->getTimestamp(); // <0 early leave

        [$entrySource, $entryRule, $entryWarn] = $this->pickEndpoint(
            $entryDelta,
            (int) $rules['tolerance_early_arrival_minutes'],
            (int) $rules['tolerance_late_arrival_minutes'],
            (string) $rules['early_arrival'],
            (string) $rules['late_arrival'],
            'arrival'
        );
        [$exitSource, $exitRule, $exitWarn] = $this->pickEndpoint(
            $exitDelta,
            (int) $rules['tolerance_early_departure_minutes'],
            (int) $rules['tolerance_late_departure_minutes'],
            (string) $rules['early_departure'],
            (string) $rules['late_departure'],
            'departure'
        );
        $warnings = array_values(array_filter([$entryWarn, $exitWarn]));

        if ($entrySource === self::SOURCE_MANUAL || $exitSource === self::SOURCE_MANUAL) {
            $requiresManual = true;
        }

        $proposedIn = $entrySource === self::SOURCE_PLANNED ? $plannedIn->utc() : $punchedIn->utc();
        $proposedOut = $exitSource === self::SOURCE_PLANNED ? $plannedOut->utc() : $punchedOut->utc();

        // Redondeo solo como simulación informativa (no se aplica a totales definitivos).
        $rounding = (int) $rules['rounding_minutes'];
        $roundedNote = null;
        if ($rounding > 0) {
            $roundedIn = $this->roundToNearest($proposedIn->timezone($tz), $rounding);
            $roundedOut = $this->roundToNearest($proposedOut->timezone($tz), $rounding);
            $roundedNote = sprintf(
                'Redondeo %d min (simulación): %s–%s',
                $rounding,
                $roundedIn->format('H:i'),
                $roundedOut->format('H:i')
            );
            $warnings[] = $roundedNote;
        }

        $differs = WorkforceDateTime::formatLocal($proposedIn, 'Y-m-d H:i', $tz) !== WorkforceDateTime::formatLocal($punchedIn, 'Y-m-d H:i', $tz)
            || WorkforceDateTime::formatLocal($proposedOut, 'Y-m-d H:i', $tz) !== WorkforceDateTime::formatLocal($punchedOut, 'Y-m-d H:i', $tz);

        return [
            'intervals' => [[
                'start' => WorkforceDateTime::toIsoUtc($proposedIn),
                'end' => WorkforceDateTime::toIsoUtc($proposedOut),
                'source' => $entrySource === $exitSource ? $entrySource : 'mixed',
                'source_start' => $entrySource,
                'source_end' => $exitSource,
            ]],
            'meta' => [
                'config_id' => $resolved['config_id'],
                'version' => $resolved['version'],
                'scope' => $resolved['scope'],
                'entry_rule' => $entryRule,
                'exit_rule' => $exitRule,
                'entry_source' => $entrySource,
                'exit_source' => $exitSource,
                'entry_delta_seconds' => $entryDelta,
                'exit_delta_seconds' => $exitDelta,
                'rounding_minutes' => $rounding,
                'rounding_simulation' => $roundedNote,
            ],
            'warnings' => $warnings,
            'requires_manual' => $requiresManual,
            'differs_from_effective' => $differs,
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: ?string}
     */
    private function pickEndpoint(
        int $deltaSeconds,
        int $tolEarlyMin,
        int $tolLateMin,
        string $earlyPolicy,
        string $latePolicy,
        string $kind,
    ): array {
        $tolEarly = $tolEarlyMin * 60;
        $tolLate = $tolLateMin * 60;

        if ($deltaSeconds < 0) {
            // Anticipada
            $abs = abs($deltaSeconds);
            $warn = $abs > $tolEarly
                ? ($kind === 'arrival' ? 'Llegada anticipada fuera de tolerancia.' : 'Salida anticipada fuera de tolerancia.')
                : ($abs > 0 ? ($kind === 'arrival' ? 'Llegada anticipada dentro de tolerancia.' : 'Salida anticipada dentro de tolerancia.') : null);
            $rule = $kind === 'arrival' ? 'early_arrival' : 'early_departure';

            return [$earlyPolicy, $rule, $warn];
        }

        if ($deltaSeconds > 0) {
            $warn = $deltaSeconds > $tolLate
                ? ($kind === 'arrival' ? 'Llegada tardía fuera de tolerancia.' : 'Salida tardía fuera de tolerancia.')
                : ($kind === 'arrival' ? 'Llegada tardía dentro de tolerancia.' : 'Salida tardía dentro de tolerancia.');
            $rule = $kind === 'arrival' ? 'late_arrival' : 'late_departure';

            return [$latePolicy, $rule, $warn];
        }

        return [self::SOURCE_PUNCHED, $kind.'_exact', null];
    }

    private function roundToNearest(CarbonImmutable $local, int $minutes): CarbonImmutable
    {
        $ts = $local->getTimestamp();
        $step = $minutes * 60;
        $rounded = (int) (round($ts / $step) * $step);

        return CarbonImmutable::createFromTimestamp($rounded, $local->timezoneName);
    }

    private function assertSource(string $value): string
    {
        return in_array($value, [self::SOURCE_PLANNED, self::SOURCE_PUNCHED, self::SOURCE_MANUAL], true)
            ? $value
            : self::SOURCE_MANUAL;
    }
}
