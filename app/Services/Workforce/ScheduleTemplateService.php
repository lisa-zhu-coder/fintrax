<?php

namespace App\Services\Workforce;

use App\Models\User;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleTemplate;
use App\Models\WorkforceScheduleTemplateSlot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ScheduleTemplateService
{
    public function __construct(
        private readonly SchedulePlanService $plans,
        private readonly StoreOperatingHoursService $operatingHours,
    ) {}

    public function createTemplate(array $data, User $actor): WorkforceScheduleTemplate
    {
        return DB::transaction(function () use ($data) {
            $template = WorkforceScheduleTemplate::create([
                'company_id' => $data['company_id'],
                'store_id' => $data['store_id'] ?? null,
                'name' => $data['name'],
                'schedule_role_id' => $data['schedule_role_id'] ?? null,
                'planned_break_minutes' => (int) ($data['planned_break_minutes'] ?? 0),
                'notes' => $data['notes'] ?? null,
                'is_active' => true,
            ]);

            foreach (array_values($data['slots'] ?? []) as $i => $slot) {
                WorkforceScheduleTemplateSlot::create([
                    'template_id' => $template->id,
                    'starts_at' => $slot['starts_at'],
                    'ends_at' => $slot['ends_at'],
                    'ends_next_day' => (bool) ($slot['ends_next_day'] ?? false),
                    'sort_order' => $i,
                ]);
            }

            return $template->fresh('slots');
        });
    }

    /**
     * Aplica plantilla a un empleado/día (o sin asignar) en el borrador.
     */
    public function applyToDay(
        WorkforceScheduleTemplate $template,
        WorkforceSchedulePlanVersion $draft,
        CarbonImmutable $day,
        User $actor,
        ?int $employeeId = null,
    ): \App\Models\WorkforceScheduleShift {
        $template->load('slots');
        if ($template->slots->isEmpty()) {
            throw ValidationException::withMessages(['template' => 'La plantilla no tiene franjas.']);
        }

        $draft->loadMissing('plan');
        $companyId = (int) $draft->plan->company_id;
        $storeId = (int) $draft->plan->store_id;
        $planningDate = $day->timezone('Europe/Madrid')->toDateString();

        $slots = [];
        foreach ($template->slots as $slot) {
            $startHm = substr((string) $slot->starts_at, 0, 5);
            $endHm = substr((string) $slot->ends_at, 0, 5);
            $slots[] = $this->operatingHours->reconcileCopiedSlot(
                $planningDate,
                $startHm,
                $endHm,
                $companyId,
                $storeId,
                $slot->ends_next_day ? 1 : null,
            );
        }

        return $this->plans->createShift($draft, [
            'employee_id' => $employeeId,
            'schedule_role_id' => $template->schedule_role_id,
            'source_template_id' => $template->id,
            'planned_break_minutes' => $template->planned_break_minutes,
            'notes' => $template->notes,
            'slots' => $slots,
        ], $actor);
    }

    /**
     * Repite plantilla en días de la semana hasta fecha fin.
     *
     * @param  list<int>  $weekdays  1=lunes … 7=domingo (ISO)
     * @return array{created: int, errors: list<string>}
     */
    public function repeatUntil(
        WorkforceScheduleTemplate $template,
        WorkforceSchedulePlanVersion $draft,
        CarbonImmutable $from,
        CarbonImmutable $until,
        array $weekdays,
        User $actor,
        ?int $employeeId = null,
    ): array {
        $created = 0;
        $errors = [];
        $cursor = $from->startOfDay();
        while ($cursor->lte($until)) {
            if (in_array($cursor->dayOfWeekIso, $weekdays, true)) {
                try {
                    $this->applyToDay($template, $draft, $cursor, $actor, $employeeId);
                    $created++;
                } catch (ValidationException $e) {
                    $errors[] = $cursor->toDateString().': '.$e->getMessage();
                }
            }
            $cursor = $cursor->addDay();
        }

        return compact('created', 'errors');
    }
}
