<?php

namespace App\Services\Workforce;

use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceAbsenceTypeRule;
use App\Models\WorkforceAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Configuración avanzada de tipos de ausencia (contador de cobertura).
 */
final class AbsenceTypeSettingsService
{
    public const GROUP_INCLUDED = 'included';

    public const GROUP_EXCLUDED = 'excluded';

    public const GROUP_NEUTRAL = 'neutral';

    /**
     * Compatibilidad explícita counter_group ↔ covers_scheduled_obligation.
     * Neutral NO se reduce a un booleano: covers=false pero group=neutral.
     */
    public static function syncCoversFlag(string $counterGroup): bool
    {
        return $counterGroup === self::GROUP_INCLUDED;
    }

    public static function deriveCounterGroupFromFlags(bool $covers, bool $justified, bool $absenceBlock, bool $laborReview): array
    {
        if ($covers) {
            return [self::GROUP_INCLUDED, 'ok'];
        }
        if ($absenceBlock && ! $justified) {
            return [self::GROUP_EXCLUDED, 'ok'];
        }
        if ($laborReview) {
            return [self::GROUP_NEUTRAL, 'needs_review'];
        }

        return [self::GROUP_NEUTRAL, 'needs_review'];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateType(User $actor, WorkforceAbsenceType $type, array $data, int $companyId): WorkforceAbsenceType
    {
        $before = $type->toArray();

        if ($type->company_id === null) {
            // Catálogo global: solo activación/orden/requestable visual; flags laborales vía rule empresa.
            $type->is_active = (bool) ($data['is_active'] ?? $type->is_active);
            if (array_key_exists('sort_order', $data)) {
                $type->sort_order = (int) $data['sort_order'];
            }
            $type->save();
        } else {
            abort_unless((int) $type->company_id === $companyId, 404);
            $this->assertUnlocked($type, $data);

            $group = (string) ($data['counter_group'] ?? $type->counter_group ?? self::GROUP_NEUTRAL);
            if (! in_array($group, [self::GROUP_INCLUDED, self::GROUP_EXCLUDED, self::GROUP_NEUTRAL], true)) {
                throw ValidationException::withMessages(['counter_group' => 'Grupo de contador no válido.']);
            }

            $fill = [
                'name' => $data['name'] ?? $type->name,
                'is_active' => (bool) ($data['is_active'] ?? $type->is_active),
                'sort_order' => (int) ($data['sort_order'] ?? $type->sort_order),
                'counter_group' => $group,
                'covers_scheduled_obligation' => self::syncCoversFlag($group),
                'is_justified' => (bool) ($data['is_justified'] ?? $type->is_justified),
                'counts_as_effective_work' => (bool) ($data['counts_as_effective_work'] ?? $type->counts_as_effective_work),
                'coverage_hours_method' => $data['coverage_hours_method'] ?? $type->coverage_hours_method ?? 'day',
                'default_coverage_mode' => $this->legacyCoverageMode($data['coverage_hours_method'] ?? $type->coverage_hours_method ?? 'day'),
                'remuneration_treatment' => $data['remuneration_treatment'] ?? $type->remuneration_treatment ?? 'unknown',
                'is_paid_by_employer' => ($data['remuneration_treatment'] ?? $type->remuneration_treatment) === 'employer_paid',
                'requires_approval' => (bool) ($data['requires_approval'] ?? $type->requires_approval),
                'requires_documentation' => (bool) ($data['requires_documentation'] ?? $type->requires_documentation),
                'review_status' => $data['review_status'] ?? $type->review_status ?? 'ok',
            ];
            if (array_key_exists('accrues_vacation_rights', $data)) {
                $fill['accrues_vacation_rights'] = (bool) $data['accrues_vacation_rights'];
            }
            if (array_key_exists('employee_requestable', $data)) {
                $fill['employee_requestable'] = (bool) $data['employee_requestable'];
            }
            $type->fill($fill)->save();
        }

        WorkforceAuditLog::create([
            'company_id' => $companyId,
            'store_id' => null,
            'actor_user_id' => $actor->id,
            'action' => 'absence_type.updated',
            'subject_type' => WorkforceAbsenceType::class,
            'subject_id' => $type->id,
            'before' => $before,
            'after' => $type->fresh()->toArray(),
        ]);

        return $type->fresh();
    }

    /**
     * Publica override versionado (empresa / store / perfil).
     *
     * @param  array<string, mixed>  $overrides
     */
    public function publishRule(
        User $actor,
        WorkforceAbsenceType $type,
        int $companyId,
        array $overrides,
        ?int $storeId = null,
        ?int $contractProfileId = null,
        ?string $validFrom = null,
        ?string $validTo = null,
        ?string $notes = null,
    ): WorkforceAbsenceTypeRule {
        return DB::transaction(function () use (
            $actor, $type, $companyId, $overrides, $storeId, $contractProfileId, $validFrom, $validTo, $notes
        ) {
            if (isset($overrides['counter_group'])) {
                $overrides['covers_scheduled_obligation'] = self::syncCoversFlag((string) $overrides['counter_group']);
            }

            $rule = WorkforceAbsenceTypeRule::create([
                'absence_type_id' => $type->id,
                'company_id' => $companyId,
                'store_id' => $storeId,
                'contract_profile_id' => $contractProfileId,
                'valid_from' => $validFrom,
                'valid_to' => $validTo,
                'flag_overrides' => $overrides,
                'source_note' => $notes,
                'created_by' => $actor->id,
                'change_notes' => $notes,
            ]);

            WorkforceAuditLog::create([
                'company_id' => $companyId,
                'store_id' => $storeId,
                'actor_user_id' => $actor->id,
                'action' => 'absence_type_rule.published',
                'subject_type' => WorkforceAbsenceTypeRule::class,
                'subject_id' => $rule->id,
                'before' => null,
                'after' => $rule->toArray(),
            ]);

            return $rule;
        });
    }

    private function assertUnlocked(WorkforceAbsenceType $type, array $data): void
    {
        $locked = is_array($type->locked_flags) ? $type->locked_flags : [];
        foreach ($locked as $flag) {
            if (array_key_exists($flag, $data)) {
                $current = $type->{$flag} ?? null;
                if ($data[$flag] != $current) {
                    throw ValidationException::withMessages([
                        $flag => "La propiedad «{$flag}» está protegida y no puede modificarse sin validación jurídica.",
                    ]);
                }
            }
        }
    }

    private function legacyCoverageMode(string $method): string
    {
        return in_array($method, ['day', 'half', 'custom'], true) ? $method : 'day';
    }
}
