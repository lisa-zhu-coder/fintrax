<?php

/**
 * Datos locales aislados para capturas UX de Control horario (semana 09–15 nov 2026).
 * No tocar fichajes reales previos: usa idempotency_key con prefijo demo-ux-.
 * Ejecutar: php scripts/seed_time_control_ux_demo.php
 */

use App\Models\Employee;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Models\WorkforceWorkdayValidationEvent;
use App\Services\Workforce\DailyLaborCalculationService;
use App\Services\Workforce\WorkdayValidationAssembler;
use App\Services\Workforce\WorkdayValidationService;
use App\Workforce\CorrectionAction;
use App\Workforce\CorrectionStatus;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$store = Store::query()->findOrFail(1);
$companyId = (int) $store->company_id;
$lisa = Employee::query()->findOrFail(1);
$maria = Employee::query()->findOrFail(2);
$actor = User::query()->where('username', 'admin')->first()
    ?? User::query()->where('company_id', $companyId)->orderBy('id')->firstOrFail();

$weekStart = CarbonImmutable::parse('2026-11-09', 'Europe/Madrid')->startOfDay();
$weekEnd = $weekStart->addDays(6);

echo "Seeding demo UX week {$weekStart->toDateString()} … {$weekEnd->toDateString()}\n";

// Limpieza solo de artefactos demo previos (idempotency / notas).
WorkforcePunchEvent::query()
    ->where('store_id', $store->id)
    ->where('idempotency_key', 'like', 'demo-ux-%')
    ->delete();
WorkforceWorkday::query()
    ->where('store_id', $store->id)
    ->whereBetween('opened_at', [$weekStart->utc(), $weekEnd->endOfDay()->utc()])
    ->whereIn('employee_id', [$lisa->id, $maria->id])
    ->whereDoesntHave('punchEvents')
    ->delete();
WorkforceWorkdayValidation::query()
    ->where('store_id', $store->id)
    ->whereBetween('work_date', [$weekStart->toDateString(), $weekEnd->toDateString()])
    ->whereIn('employee_id', [$lisa->id, $maria->id])
    ->where('notes', 'like', 'demo-ux%')
    ->delete();

$plan = WorkforceSchedulePlan::query()
    ->where('store_id', $store->id)
    ->whereDate('period_start', $weekStart->toDateString())
    ->first();
if (! $plan) {
    $plan = WorkforceSchedulePlan::create([
        'uuid' => (string) Str::uuid(),
        'company_id' => $companyId,
        'store_id' => $store->id,
        'period_start' => $weekStart->toDateString(),
        'period_end' => $weekEnd->toDateString(),
        'timezone' => 'Europe/Madrid',
    ]);
}

$version = WorkforceSchedulePlanVersion::query()
    ->where('plan_id', $plan->id)
    ->where('status', 'published')
    ->first();

if (! $version) {
    $version = WorkforceSchedulePlanVersion::create([
        'uuid' => (string) Str::uuid(),
        'plan_id' => $plan->id,
        'status' => 'published',
        'version' => (int) (WorkforceSchedulePlanVersion::query()->where('plan_id', $plan->id)->max('version') ?? 0) + 1,
        'published_at' => now(),
    ]);
}

// Sustituir turnos demo de esta versión (solo empleados Lisa/Maria).
$oldShiftIds = WorkforceScheduleShift::query()
    ->where('plan_version_id', $version->id)
    ->whereIn('employee_id', [$lisa->id, $maria->id])
    ->pluck('id');
if ($oldShiftIds->isNotEmpty()) {
    WorkforceScheduleShiftSlot::query()->whereIn('schedule_shift_id', $oldShiftIds)->delete();
    WorkforceScheduleShift::query()->whereIn('id', $oldShiftIds)->forceDelete();
}

$addShift = function (Employee $emp, string $day, string $startHm, string $endHm, int $breakMins = 30, ?string $start2 = null, ?string $end2 = null) use ($version, $store) {
    $shift = WorkforceScheduleShift::create([
        'uuid' => (string) Str::uuid(),
        'plan_version_id' => $version->id,
        'store_id' => $store->id,
        'employee_id' => $emp->id,
        'planned_break_minutes' => $breakMins,
        'notes' => 'demo-ux',
    ]);
    $start = CarbonImmutable::parse("{$day} {$startHm}", 'Europe/Madrid');
    $end = CarbonImmutable::parse("{$day} {$endHm}", 'Europe/Madrid');
    if ($end->lte($start)) {
        $end = $end->addDay();
    }
    WorkforceScheduleShiftSlot::create([
        'schedule_shift_id' => $shift->id,
        'starts_at' => $start,
        'ends_at' => $end,
        'sort_order' => 0,
    ]);
    if ($start2 && $end2) {
        $s2 = CarbonImmutable::parse("{$day} {$start2}", 'Europe/Madrid');
        $e2 = CarbonImmutable::parse("{$day} {$end2}", 'Europe/Madrid');
        if ($e2->lte($s2)) {
            $e2 = $e2->addDay();
        }
        WorkforceScheduleShiftSlot::create([
            'schedule_shift_id' => $shift->id,
            'starts_at' => $s2,
            'ends_at' => $e2,
            'sort_order' => 1,
        ]);
    }

    return $shift;
};

/** Civil Madrid → UTC instant (app.timezone=UTC / SQLite). */
$madrid = static function (string $day, string $hm): CarbonImmutable {
    return CarbonImmutable::parse($day.' '.$hm, 'Europe/Madrid')->utc();
};

$punch = function (WorkforceWorkday $wd, string $type, CarbonImmutable $atUtc, string $key) use ($companyId, $store) {
    return WorkforcePunchEvent::create([
        'uuid' => (string) Str::uuid(),
        'company_id' => $companyId,
        'store_id' => $store->id,
        'employee_id' => $wd->employee_id,
        'workday_id' => $wd->id,
        'type' => $type,
        'source' => 'online',
        'sync_status' => PunchSyncStatus::ACCEPTED,
        'idempotency_key' => $key,
        'origin_recorded_at' => $atUtc,
        'origin_timezone' => 'Europe/Madrid',
        'server_received_at' => $atUtc,
        'server_accepted_at' => $atUtc,
        'clock_anomaly' => false,
    ]);
};

$makeWorkday = function (Employee $emp, CarbonImmutable $inUtc, ?CarbonImmutable $outUtc, string $status = WorkdayStatus::CLOSED) use ($companyId, $store) {
    return WorkforceWorkday::create([
        'uuid' => (string) Str::uuid(),
        'company_id' => $companyId,
        'store_id' => $store->id,
        'employee_id' => $emp->id,
        'status' => $status,
        'opened_at' => $inUtc,
        'closed_at' => $outUtc,
        'timezone' => 'Europe/Madrid',
    ]);
};

// Lunes 09 — jornada normal Lisa
$addShift($lisa, '2026-11-09', '10:00', '18:00', 30);
$wd = $makeWorkday($lisa, $madrid('2026-11-09', '10:02'), $madrid('2026-11-09', '17:58'));
$punch($wd, PunchType::CLOCK_IN, $madrid('2026-11-09', '10:02'), 'demo-ux-lisa-09-in');
$punch($wd, PunchType::BREAK_START, $madrid('2026-11-09', '14:00'), 'demo-ux-lisa-09-bs');
$punch($wd, PunchType::BREAK_END, $madrid('2026-11-09', '14:30'), 'demo-ux-lisa-09-be');
$punch($wd, PunchType::CLOCK_OUT, $madrid('2026-11-09', '17:58'), 'demo-ux-lisa-09-out');

// Martes 10 — llegada tarde Lisa
$addShift($lisa, '2026-11-10', '10:00', '18:00', 30);
$wd = $makeWorkday($lisa, $madrid('2026-11-10', '10:22'), $madrid('2026-11-10', '18:05'));
$punch($wd, PunchType::CLOCK_IN, $madrid('2026-11-10', '10:22'), 'demo-ux-lisa-10-in');
$punch($wd, PunchType::BREAK_START, $madrid('2026-11-10', '14:05'), 'demo-ux-lisa-10-bs');
$punch($wd, PunchType::BREAK_END, $madrid('2026-11-10', '14:40'), 'demo-ux-lisa-10-be');
$punch($wd, PunchType::CLOCK_OUT, $madrid('2026-11-10', '18:05'), 'demo-ux-lisa-10-out');

// Miércoles 11 — salida tardía + descanso distinto Maria
$addShift($maria, '2026-11-11', '09:00', '17:00', 20);
$wd = $makeWorkday($maria, $madrid('2026-11-11', '09:01'), $madrid('2026-11-11', '17:35'));
$punch($wd, PunchType::CLOCK_IN, $madrid('2026-11-11', '09:01'), 'demo-ux-maria-11-in');
$punch($wd, PunchType::BREAK_START, $madrid('2026-11-11', '13:00'), 'demo-ux-maria-11-bs');
$punch($wd, PunchType::BREAK_END, $madrid('2026-11-11', '13:45'), 'demo-ux-maria-11-be');
$punch($wd, PunchType::CLOCK_OUT, $madrid('2026-11-11', '17:35'), 'demo-ux-maria-11-out');

// Jueves 12 — turno sin fichaje Lisa
$addShift($lisa, '2026-11-12', '11:00', '19:00', 30);

// Viernes 13 — jornada partida Lisa
$addShift($lisa, '2026-11-13', '10:00', '14:00', 0, '17:00', '21:00');
$wd = $makeWorkday($lisa, $madrid('2026-11-13', '10:05'), $madrid('2026-11-13', '21:02'));
$punch($wd, PunchType::CLOCK_IN, $madrid('2026-11-13', '10:05'), 'demo-ux-lisa-13-in1');
$punch($wd, PunchType::CLOCK_OUT, $madrid('2026-11-13', '14:02'), 'demo-ux-lisa-13-out1');
$punch($wd, PunchType::CLOCK_IN, $madrid('2026-11-13', '17:01'), 'demo-ux-lisa-13-in2');
$punch($wd, PunchType::CLOCK_OUT, $madrid('2026-11-13', '21:02'), 'demo-ux-lisa-13-out2');

// Sábado 14 — fichaje sin turno Maria + confirmada
$wd = $makeWorkday($maria, $madrid('2026-11-14', '12:00'), $madrid('2026-11-14', '16:00'));
$punch($wd, PunchType::CLOCK_IN, $madrid('2026-11-14', '12:00'), 'demo-ux-maria-14-in');
$punch($wd, PunchType::CLOCK_OUT, $madrid('2026-11-14', '16:00'), 'demo-ux-maria-14-out');

// Domingo 15 — confirmada Lisa con corrección (evento original + corrección aprobada)
$addShift($lisa, '2026-11-15', '10:00', '18:00', 30);
$wd = $makeWorkday($lisa, $madrid('2026-11-15', '10:30'), $madrid('2026-11-15', '18:00'));
$inEvt = $punch($wd, PunchType::CLOCK_IN, $madrid('2026-11-15', '10:30'), 'demo-ux-lisa-15-in');
$punch($wd, PunchType::CLOCK_OUT, $madrid('2026-11-15', '18:00'), 'demo-ux-lisa-15-out');
WorkforcePunchCorrection::create([
    'uuid' => (string) Str::uuid(),
    'company_id' => $companyId,
    'store_id' => $store->id,
    'employee_id' => $lisa->id,
    'workday_id' => $wd->id,
    'punch_event_id' => $inEvt->id,
    'original_type' => PunchType::CLOCK_IN,
    'original_origin_recorded_at' => $madrid('2026-11-15', '10:30'),
    'corrected_type' => PunchType::CLOCK_IN,
    'corrected_origin_recorded_at' => $madrid('2026-11-15', '10:00'),
    'action' => CorrectionAction::AMEND,
    'status' => CorrectionStatus::APPROVED,
    'requested_by' => $actor->id,
    'reviewed_by' => $actor->id,
    'reviewed_at' => now(),
    'reason' => 'demo-ux: olvido de fichaje a la hora real',
]);

$assembler = app(WorkdayValidationAssembler::class);
$validations = app(WorkdayValidationService::class);
$daily = app(DailyLaborCalculationService::class);

foreach ([$lisa, $maria] as $emp) {
    $payload = $assembler->assembleWeek($companyId, (int) $store->id, $weekStart, $emp->id, null);
    foreach ($payload['rows'] ?? [] as $row) {
        if (empty($row['work_date'])) {
            continue;
        }
        try {
            $daily->calculate($emp, (int) $store->id, $row['work_date'], $actor);
        } catch (Throwable $e) {
            echo "daily skip {$emp->id} {$row['work_date']}: {$e->getMessage()}\n";
        }
    }
}

$confirmDay = function (Employee $emp, string $day) use ($assembler, $validations, $store, $actor, $weekStart, $companyId) {
    $payload = $assembler->assembleWeek($companyId, (int) $store->id, $weekStart, $emp->id, null);
    $row = collect($payload['rows'] ?? [])->firstWhere('work_date', $day);
    if (! $row) {
        echo "no row for {$emp->full_name} {$day}\n";

        return;
    }
    $intervals = $row['proposal']['intervals'] ?? $row['punched']['intervals'] ?? $row['planned']['intervals'] ?? [];
    $proposal = [];
    foreach ($intervals as $interval) {
        $start = $interval['starts_at'] ?? $interval['start'] ?? null;
        $end = $interval['ends_at'] ?? $interval['end'] ?? null;
        if ($start && $end) {
            $proposal[] = ['start' => $start, 'end' => $end];
        }
    }
    if ($proposal === []) {
        echo "no proposal intervals for {$emp->full_name} {$day}\n";

        return;
    }
    try {
        $validation = $validations->propose($actor, [
            'company_id' => $companyId,
            'store_id' => $store->id,
            'employee_id' => $emp->id,
            'work_date' => $day,
            'workday_id' => $row['workday_id'] ?? null,
            'lock_version' => $row['lock_version'] ?? 1,
            'proposal_intervals' => $proposal,
            'notes' => 'demo-ux confirmada',
            'confirmed_schedule_shift_ids' => array_values(array_filter($row['confirmed_schedule_shift_ids'] ?? [])),
        ]);
        $validations->reconcile($actor, $validation);
        echo "confirmed {$emp->full_name} {$day}\n";
    } catch (Throwable $e) {
        echo "confirm fail {$emp->full_name} {$day}: {$e->getMessage()}\n";
    }
};

$confirmDay($maria, '2026-11-14');
$confirmDay($lisa, '2026-11-15');

echo "OK demo UX seeded.\n";
