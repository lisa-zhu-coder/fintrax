<?php

namespace App\Services\Workforce;

use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceShift;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SchedulePublishService
{
    public function publish(WorkforceSchedulePlanVersion $draft, User $actor, ?string $notes = null): WorkforceSchedulePlanVersion
    {
        if (! $draft->isDraft()) {
            throw ValidationException::withMessages(['version' => 'Solo se publica un borrador.']);
        }

        $draft->load(['plan', 'shifts.slots']);

        return DB::transaction(function () use ($draft, $actor, $notes) {
            $plan = $draft->plan;

            // Archivar publicadas previas del mismo plan.
            $plan->versions()
                ->where('status', 'published')
                ->update(['status' => 'archived']);

            $draft->status = 'published';
            $draft->published_by = $actor->id;
            $draft->published_at = now();
            $draft->notes = $notes ?? $draft->notes;
            $draft->save();

            // Materializar turnos asignados en capa operativa.
            WorkforceShift::query()
                ->where('plan_version_id', $draft->id)
                ->delete();

            foreach ($draft->shifts as $scheduleShift) {
                if ($scheduleShift->employee_id === null) {
                    continue; // sin asignar no materializa
                }
                foreach ($scheduleShift->slots as $slot) {
                    WorkforceShift::create([
                        'uuid' => (string) Str::uuid(),
                        'company_id' => $plan->company_id,
                        'store_id' => $scheduleShift->store_id,
                        'employee_id' => $scheduleShift->employee_id,
                        'schedule_role_id' => $scheduleShift->schedule_role_id,
                        'plan_version_id' => $draft->id,
                        'schedule_shift_id' => $scheduleShift->id,
                        'starts_at' => $slot->starts_at,
                        'ends_at' => $slot->ends_at,
                        'timezone' => $plan->timezone ?: 'Europe/Madrid',
                        'status' => 'scheduled',
                        'notes' => $scheduleShift->notes,
                        'created_by' => $actor->id,
                    ]);
                }
            }

            // Nuevo borrador vacío clonado para seguir editando.
            $newDraft = WorkforceSchedulePlanVersion::create([
                'plan_id' => $plan->id,
                'status' => 'draft',
                'version' => ((int) $plan->versions()->max('version')) + 1,
                'created_by' => $actor->id,
            ]);

            app(SchedulePlanService::class)->cloneVersionContents($draft, $newDraft);

            WorkforceAuditLog::create([
                'company_id' => $plan->company_id,
                'store_id' => $plan->store_id,
                'actor_user_id' => $actor->id,
                'action' => 'schedule.published',
                'subject_type' => WorkforceSchedulePlanVersion::class,
                'subject_id' => $draft->id,
                'before' => null,
                'after' => ['published_version' => $draft->version, 'new_draft' => $newDraft->id],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            app(WorkdayValidationService::class)->onPlanPublished(
                (int) $plan->company_id,
                (int) $plan->store_id,
                $plan->period_start instanceof \DateTimeInterface
                    ? $plan->period_start->format('Y-m-d')
                    : (string) $plan->period_start,
                $plan->period_end instanceof \DateTimeInterface
                    ? $plan->period_end->format('Y-m-d')
                    : (string) $plan->period_end,
                (int) $draft->id,
                $actor,
            );

            return $draft->fresh();
        });
    }
}
