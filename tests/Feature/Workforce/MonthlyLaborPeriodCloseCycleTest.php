<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceLaborPeriod;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\ContractProfileService;
use App\Services\Workforce\DailyLaborCalculationService;
use App\Services\Workforce\LaborPeriodCloseService;
use App\Services\Workforce\MonthlyLaborBalanceService;
use App\Services\Workforce\WorkdayValidationService;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\LaborPeriodStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

/**
 * Escenario automatizado aislado (sqlite :memory:) del ciclo de cierre mensual 4.4.3.
 * No toca datos reales: empresa, tienda y empleados son ficticios.
 */
class MonthlyLaborPeriodCloseCycleTest extends TestCase
{
    use CreatesWorkforceSchema;

    private const MONTH = '2026-11';

    private Company $company;

    private Store $store;

    /** @var list<Employee> */
    private array $employees = [];

    private User $admin;

    private User $viewer;

    private WorkforceSchedulePlanVersion $publishedPlan;

    private MonthlyLaborBalanceService $balances;

    private LaborPeriodCloseService $periods;

    private DailyLaborCalculationService $daily;

    private WorkdayValidationService $validations;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.timezone' => 'Europe/Madrid',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        date_default_timezone_set('Europe/Madrid');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->createWorkforceSchema();

        $adminRole = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $viewerRole = Role::create([
            'key' => 'viewer',
            'name' => 'Viewer',
            'level' => 10,
            'permissions' => [
                'hr.workforce_validations.view' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Fintrax Demo Cierre Mensual']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Establecimiento Demo Cierre',
            'slug' => 'demo-cierre-mensual',
        ]);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin-cierre-demo',
            'name' => 'Admin Cierre Demo',
            'email' => 'admin-cierre-demo@test.local',
            'password' => Hash::make('password'),
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        $this->viewer = User::create([
            'company_id' => $this->company->id,
            'username' => 'viewer-cierre-demo',
            'name' => 'Viewer Cierre Demo',
            'email' => 'viewer-cierre-demo@test.local',
            'password' => Hash::make('password'),
            'role_id' => $viewerRole->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);

        $names = ['Ana Demo', 'Bruno Demo', 'Carla Demo', 'Diego Demo'];
        foreach ($names as $name) {
            $employee = Employee::create([
                'company_id' => $this->company->id,
                'full_name' => $name,
                'hours' => 40,
                'start_date' => '2026-01-01',
            ]);
            $employee->stores()->attach($this->store->id);
            $this->employees[] = $employee;
        }

        $profile = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '40h fija demo cierre',
            'weekly_hours' => 40,
            'schedule_type' => 'distributed',
            'weekly_distribution' => [
                'mon' => 8, 'tue' => 8, 'wed' => 8, 'thu' => 8, 'fri' => 8, 'sat' => 0, 'sun' => 0,
            ],
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $contracts = app(ContractProfileService::class);
        foreach ($this->employees as $employee) {
            $contracts->assignToEmployee($this->admin, $employee, $profile, [
                'valid_from' => '2026-01-01',
            ]);
        }

        $this->balances = app(MonthlyLaborBalanceService::class);
        $this->periods = app(LaborPeriodCloseService::class);
        $this->daily = app(DailyLaborCalculationService::class);
        $this->validations = app(WorkdayValidationService::class);

        $this->publishedPlan = $this->publishNovemberSchedule();
    }

    public function test_full_close_protect_reopen_reclose_cycle(): void
    {
        // 1) Preparar período: planificación publicada + jornadas confirmadas por flujo válido.
        $weekdays = $this->novemberWeekdays();
        $this->assertCount(21, $weekdays, 'Noviembre 2026 debe tener 21 días laborables Mon–Vie');

        foreach ($this->employees as $employee) {
            foreach ($weekdays as $date) {
                $this->confirmWeekdayViaValidFlow($employee, $date);
            }
        }

        $this->assertSame(
            0,
            (int) DB::table('workforce_punch_events')->count(),
            'El escenario no debe inventar fichajes'
        );

        // 2) Calcular balances mensuales (sin forzar estados a mano).
        foreach ($this->employees as $employee) {
            $balance = $this->balances->calculate($employee, self::MONTH, $this->admin, true);
            $this->assertSame(MonthlyLaborBalanceStatus::READY_TO_CLOSE, $balance->status, $employee->full_name);
            $this->assertSame(0, (int) $balance->pending_days, $employee->full_name);
            $this->assertSame(0, (int) $balance->ambiguous_days, $employee->full_name);
            $this->assertTrue((bool) $balance->contractual_resolved, $employee->full_name);
            $this->assertSame(21 * 8 * 3600, (int) $balance->contractual_seconds, $employee->full_name);
            $this->assertSame(21 * 8 * 3600, (int) $balance->computable_seconds, $employee->full_name);
        }

        $period = WorkforceLaborPeriod::query()
            ->where('company_id', $this->company->id)
            ->where('period_key', self::MONTH)
            ->firstOrFail();
        $this->balances->refreshPeriodStatus($period);
        $period->refresh();

        $this->assertSame(LaborPeriodStatus::READY_TO_CLOSE, $period->status);
        $blocking = $this->periods->blockingIncidents($period);
        $this->assertTrue(app(\App\Services\Workforce\LaborPeriodBlockingIncidents::class)->isEmpty($blocking));

        // 3) Cierre correcto.
        $closed = $this->periods->close($period->fresh(), $this->admin);
        $this->assertSame(LaborPeriodStatus::CLOSED, $closed->status);
        $this->assertSame(LaborPeriodStatus::label(LaborPeriodStatus::CLOSED), 'Cerrado');
        $this->assertNotNull($closed->closed_at);
        $this->assertSame((int) $this->admin->id, (int) $closed->closed_by);
        $this->assertIsArray($closed->snapshot);
        $this->assertCount(4, $closed->snapshot['balances'] ?? []);
        $this->assertSame(1, (int) $closed->closure_version);

        $this->assertDatabaseHas('workforce_audit_logs', [
            'company_id' => $this->company->id,
            'actor_user_id' => $this->admin->id,
            'action' => 'labor_period.closed',
            'subject_id' => $closed->id,
        ]);

        foreach ($this->employees as $employee) {
            $balance = WorkforceMonthlyLaborBalance::query()
                ->where('employee_id', $employee->id)
                ->where('period_key', self::MONTH)
                ->where('is_current', true)
                ->firstOrFail();
            $this->assertSame(MonthlyLaborBalanceStatus::CLOSED, $balance->status);
        }

        $lockedDailies = WorkforceDailyLaborResult::query()
            ->where('company_id', $this->company->id)
            ->where('is_current', true)
            ->where('status', DailyLaborResultStatus::LOCKED)
            ->count();
        $this->assertSame(4 * 21, $lockedDailies);

        // Persistencia tras volver a consultar.
        $reloaded = WorkforceLaborPeriod::query()->findOrFail($closed->id);
        $this->assertSame(LaborPeriodStatus::CLOSED, $reloaded->status);
        $this->assertSame($closed->snapshot, $reloaded->snapshot);
        $snapshotBeforeProtection = $reloaded->snapshot;
        $balanceFingerprints = WorkforceMonthlyLaborBalance::query()
            ->where('labor_period_id', $reloaded->id)
            ->where('is_current', true)
            ->orderBy('employee_id')
            ->get(['id', 'employee_id', 'status', 'computable_seconds', 'calculation_version'])
            ->toArray();

        // 4) Protección del período cerrado.
        try {
            $this->balances->calculate($this->employees[0], self::MONTH, $this->admin, true);
            $this->fail('El recálculo mensual debía fallar con el período cerrado');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('cerrado', mb_strtolower(implode(' ', $e->errors()['period'] ?? [])));
        }

        $sampleDate = $weekdays[0];
        try {
            $this->daily->calculate($this->employees[0], (int) $this->store->id, $sampleDate, $this->admin, true);
            $this->fail('El recálculo diario debía fallar con resultado LOCKED');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('bloqueado', mb_strtolower(implode(' ', $e->errors()['status'] ?? [])));
        }

        $sampleValidation = WorkforceWorkdayValidation::query()
            ->where('employee_id', $this->employees[0]->id)
            ->whereDate('work_date', $sampleDate)
            ->where('status', ValidationStatus::RECONCILED)
            ->firstOrFail();

        // Reabrir validación: el diario LOCKED y el balance CLOSED no deben mutar.
        $this->validations->reopen($this->admin, $sampleValidation, 'Intento de cambio con período cerrado');
        $dailyAfter = WorkforceDailyLaborResult::query()
            ->where('employee_id', $this->employees[0]->id)
            ->whereDate('work_date', $sampleDate)
            ->where('is_current', true)
            ->firstOrFail();
        $this->assertSame(DailyLaborResultStatus::LOCKED, $dailyAfter->status);

        $absenceType = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'demo_vacation',
            'name' => 'Vacaciones demo',
            'is_justified' => true,
            'covers_scheduled_obligation' => true,
            'is_absence_block' => true,
            'counter_group' => 'included',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        // Ausencia en versión publicada (cambio relevante al período): no debe alterar balances cerrados.
        $demoAbsence = WorkforceScheduleAbsence::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $this->publishedPlan->id,
            'employee_id' => $this->employees[1]->id,
            'absence_type_id' => $absenceType->id,
            'starts_on' => $weekdays[1],
            'ends_on' => $weekdays[1],
            'coverage_mode' => 'day',
            'approval_status' => 'approved',
        ]);
        $this->balances->markOutdatedForEmployeePeriod(
            (int) $this->company->id,
            (int) $this->employees[1]->id,
            self::MONTH,
            $this->admin,
        );

        $periodAfterProtection = $reloaded->fresh();
        $this->assertSame(LaborPeriodStatus::CLOSED, $periodAfterProtection->status);
        $this->assertSame($snapshotBeforeProtection, $periodAfterProtection->snapshot);
        $this->assertEquals(
            $balanceFingerprints,
            WorkforceMonthlyLaborBalance::query()
                ->where('labor_period_id', $periodAfterProtection->id)
                ->where('is_current', true)
                ->orderBy('employee_id')
                ->get(['id', 'employee_id', 'status', 'computable_seconds', 'calculation_version'])
                ->toArray()
        );

        // Quitar la ausencia de prueba para poder re-cerrar limpio tras la reapertura.
        $demoAbsence->delete();

        // HTTP: viewer no puede reabrir; motivo obligatorio.
        $this->actingAs($this->viewer)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.monthly-balances.reopen', $periodAfterProtection), [
                'reopen_reason' => 'Motivo suficiente pero sin permiso',
            ])
            ->assertForbidden();

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->from(route('workforce.monthly-balances.index', ['month' => self::MONTH]))
            ->post(route('workforce.monthly-balances.reopen', $periodAfterProtection), [
                'reopen_reason' => '',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('reopen_reason');

        try {
            $this->periods->reopen($periodAfterProtection->fresh(), $this->admin, '');
            $this->fail('La reapertura sin motivo debía fallar');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reopen_reason', $e->errors());
        }

        // 5) Reapertura autorizada.
        $reopened = $this->periods->reopen(
            $periodAfterProtection->fresh(),
            $this->admin,
            'Corrección de ausencia publicada en escenario demo'
        );
        $this->assertSame(LaborPeriodStatus::REOPENED, $reopened->status);
        $this->assertSame(LaborPeriodStatus::label(LaborPeriodStatus::REOPENED), 'Reabierto');
        $this->assertNotNull($reopened->reopened_at);
        $this->assertSame((int) $this->admin->id, (int) $reopened->reopened_by);
        $this->assertSame('Corrección de ausencia publicada en escenario demo', $reopened->reopen_reason);

        $this->assertDatabaseHas('workforce_audit_logs', [
            'action' => 'labor_period.reopened',
            'subject_id' => $reopened->id,
            'actor_user_id' => $this->admin->id,
        ]);

        foreach ($this->employees as $employee) {
            $this->assertSame(
                MonthlyLaborBalanceStatus::OUTDATED,
                WorkforceMonthlyLaborBalance::query()
                    ->where('employee_id', $employee->id)
                    ->where('period_key', self::MONTH)
                    ->where('is_current', true)
                    ->value('status')
            );
        }

        // Invalidación de diarios LOCKED → OUTDATED; hay que recalcular antes de volver a cerrar.
        $this->assertGreaterThan(
            0,
            WorkforceDailyLaborResult::query()
                ->where('company_id', $this->company->id)
                ->where('is_current', true)
                ->where('status', DailyLaborResultStatus::OUTDATED)
                ->count()
        );

        // Restaurar la validación reabierta durante la prueba de protección.
        $this->confirmWeekdayViaValidFlow($this->employees[0], $sampleDate);

        $this->recalculateAllOutdatedDailies();

        foreach ($this->employees as $employee) {
            $fresh = $this->balances->calculate($employee, self::MONTH, $this->admin, true);
            $this->assertSame(MonthlyLaborBalanceStatus::READY_TO_CLOSE, $fresh->status, $employee->full_name);
        }

        $periodReady = $reopened->fresh();
        $this->balances->refreshPeriodStatus($periodReady);
        $periodReady->refresh();
        $this->assertSame(LaborPeriodStatus::READY_TO_CLOSE, $periodReady->status);

        // 6) Volver a cerrar.
        $closedAgain = $this->periods->close($periodReady->fresh(), $this->admin);
        $this->assertSame(LaborPeriodStatus::CLOSED, $closedAgain->status);
        $this->assertSame(2, (int) $closedAgain->closure_version);
        $this->assertCount(4, $closedAgain->snapshot['balances'] ?? []);
        $this->assertSame(
            2,
            WorkforceAuditLog::query()
                ->where('action', 'labor_period.closed')
                ->where('subject_id', $closedAgain->id)
                ->count()
        );
    }

    public function test_close_blocked_identifies_employee_with_unvalidated_outdated_or_blocking_day(): void
    {
        $weekdays = $this->novemberWeekdays();

        // Tres empleadas OK; la cuarta deja una jornada sin validar + balance desactualizado.
        foreach (array_slice($this->employees, 0, 3) as $employee) {
            foreach ($weekdays as $date) {
                $this->confirmWeekdayViaValidFlow($employee, $date);
            }
            $this->balances->calculate($employee, self::MONTH, $this->admin, true);
        }

        $problemEmployee = $this->employees[3];
        foreach (array_slice($weekdays, 0, -1) as $date) {
            $this->confirmWeekdayViaValidFlow($problemEmployee, $date);
        }
        // Día laboral sin validar → diario provisional / no confirmado.
        $unvalidated = $weekdays[array_key_last($weekdays)];
        $this->daily->calculate($problemEmployee, (int) $this->store->id, $unvalidated, $this->admin, true);

        $balance = $this->balances->calculate($problemEmployee, self::MONTH, $this->admin, true);
        $this->assertNotSame(MonthlyLaborBalanceStatus::READY_TO_CLOSE, $balance->status);

        // Incidencia bloqueante diaria explícita.
        WorkforceDailyLaborResult::query()
            ->where('employee_id', $problemEmployee->id)
            ->whereDate('work_date', $weekdays[0])
            ->where('is_current', true)
            ->update([
                'status' => DailyLaborResultStatus::NEEDS_REVIEW,
                'has_absence_overlap' => true,
            ]);

        $balance = $this->balances->calculate($problemEmployee, self::MONTH, $this->admin, true);
        $balance->status = MonthlyLaborBalanceStatus::OUTDATED;
        $balance->save();

        $period = WorkforceLaborPeriod::query()
            ->where('company_id', $this->company->id)
            ->where('period_key', self::MONTH)
            ->firstOrFail();

        $incidents = $this->periods->blockingIncidents($period);
        $names = collect($incidents['employees'])->pluck('name')->all();
        $this->assertContains($problemEmployee->full_name, $names);
        $problem = collect($incidents['employees'])->firstWhere('name', $problemEmployee->full_name);
        $this->assertNotEmpty($problem['issues']);
        $flatIssues = implode(' ', $problem['issues']);
        $this->assertTrue(
            str_contains($flatIssues, 'desactualizado')
            || str_contains($flatIssues, 'revisión')
            || str_contains($flatIssues, 'provisional')
            || str_contains($flatIssues, 'Pendiente'),
            'Debe identificar la incidencia del empleado afectado'
        );
        $this->assertNotEmpty($incidents['general']);

        try {
            $this->periods->close($period->fresh(), $this->admin);
            $this->fail('El cierre debía rechazarse');
        } catch (ValidationException $e) {
            $msg = implode(' ', $e->errors()['period'] ?? []);
            $this->assertStringContainsString('incidencias pendientes', $msg);
        }

        $period->refresh();
        $this->assertSame(LaborPeriodStatus::PENDING_REVIEW, $period->status);
        $this->assertNull($period->closed_at);
    }

    /**
     * @return list<string>
     */
    private function novemberWeekdays(): array
    {
        $days = [];
        $start = CarbonImmutable::parse('2026-11-01', 'Europe/Madrid');
        $end = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        for ($d = $start; $d->lte($end); $d = $d->addDay()) {
            if ($d->isWeekday()) {
                $days[] = $d->toDateString();
            }
        }

        return $days;
    }

    private function publishNovemberSchedule(): WorkforceSchedulePlanVersion
    {
        $plan = WorkforceSchedulePlan::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'timezone' => 'Europe/Madrid',
        ]);

        $version = WorkforceSchedulePlanVersion::create([
            'plan_id' => $plan->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now(),
            'published_by' => $this->admin->id,
            'created_by' => $this->admin->id,
        ]);

        foreach ($this->employees as $employee) {
            foreach ($this->novemberWeekdays() as $date) {
                $shift = WorkforceScheduleShift::create([
                    'uuid' => (string) Str::uuid(),
                    'plan_version_id' => $version->id,
                    'store_id' => $this->store->id,
                    'employee_id' => $employee->id,
                    'planned_break_minutes' => 0,
                ]);
                WorkforceScheduleShiftSlot::create([
                    'schedule_shift_id' => $shift->id,
                    'starts_at' => $date.' 09:00:00',
                    'ends_at' => $date.' 17:00:00',
                    'sort_order' => 0,
                ]);
            }
        }

        return $version->fresh(['shifts.slots', 'absences']);
    }

    private function confirmWeekdayViaValidFlow(Employee $employee, string $date): void
    {
        $shift = WorkforceScheduleShift::query()
            ->where('plan_version_id', $this->publishedPlan->id)
            ->where('employee_id', $employee->id)
            ->whereHas('slots', fn ($q) => $q->whereDate('starts_at', $date))
            ->firstOrFail();

        $this->validations->confirmManualWithoutPunches($this->admin, [
            'company_id' => (int) $this->company->id,
            'store_id' => (int) $this->store->id,
            'employee_id' => (int) $employee->id,
            'work_date' => $date,
            'proposal_intervals' => [
                ['start' => $date.' 09:00:00', 'end' => $date.' 17:00:00', 'source' => 'planned'],
            ],
            'confirmed_schedule_shift_ids' => [(int) $shift->id],
            'reason' => 'Escenario demo cierre mensual automatizado',
        ]);

        $daily = WorkforceDailyLaborResult::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $date)
            ->where('is_current', true)
            ->first();
        $this->assertNotNull($daily);
        $this->assertSame(DailyLaborResultStatus::READY, $daily->status);
        $this->assertSame(8 * 3600, (int) $daily->computable_seconds);
    }

    private function recalculateAllOutdatedDailies(): void
    {
        $rows = WorkforceDailyLaborResult::query()
            ->where('company_id', $this->company->id)
            ->where('is_current', true)
            ->whereIn('status', [
                DailyLaborResultStatus::OUTDATED,
                DailyLaborResultStatus::NEEDS_REVIEW,
                DailyLaborResultStatus::PROVISIONAL,
            ])
            ->get();

        foreach ($rows as $row) {
            $employee = collect($this->employees)->firstWhere('id', (int) $row->employee_id);
            if (! $employee) {
                continue;
            }
            $this->daily->calculate(
                $employee,
                (int) $row->store_id,
                $row->work_date->toDateString(),
                $this->admin,
                true,
            );
        }
    }
}
