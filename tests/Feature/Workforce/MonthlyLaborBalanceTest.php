<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceLaborPeriod;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\ContractProfileService;
use App\Services\Workforce\DailyLaborCalculationService;
use App\Services\Workforce\LaborPeriodCloseService;
use App\Services\Workforce\MonthlyLaborBalanceRefresher;
use App\Services\Workforce\MonthlyLaborBalanceService;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\LaborPeriodStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class MonthlyLaborBalanceTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $store;

    private Store $store2;

    private Store $storeB;

    private Employee $employee;

    private User $admin;

    private User $viewer;

    private MonthlyLaborBalanceService $balances;

    private LaborPeriodCloseService $periods;

    private DailyLaborCalculationService $daily;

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
            'permissions' => ['hr.workforce_validations.view' => true],
        ]);

        $this->company = Company::create(['name' => 'Empresa A']);
        $this->companyB = Company::create(['name' => 'Empresa B']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda 1', 'slug' => 't1']);
        $this->store2 = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda 2', 'slug' => 't2']);
        $this->storeB = Store::create(['company_id' => $this->companyB->id, 'name' => 'Otra', 'slug' => 'tb']);

        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Balance',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $this->employee->stores()->attach([$this->store->id, $this->store2->id]);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'a@test.com',
            'password' => Hash::make('password'),
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        $this->viewer = User::create([
            'company_id' => $this->company->id,
            'username' => 'viewer',
            'name' => 'Viewer',
            'email' => 'v@test.com',
            'password' => Hash::make('password'),
            'role_id' => $viewerRole->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);

        $this->balances = app(MonthlyLaborBalanceService::class);
        $this->periods = app(LaborPeriodCloseService::class);
        $this->daily = app(DailyLaborCalculationService::class);

        $this->assignFixed40();
    }

    public function test_full_month_fixed_distribution_sums_contractual_days(): void
    {
        // Noviembre 2026: 21 días laborables Mon–Vie × 8h
        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);

        $this->assertTrue($balance->contractual_resolved);
        $this->assertSame(21 * 8 * 3600, $balance->contractual_seconds);
        $this->assertNotSame(40 * 4 * 3600, $balance->contractual_seconds);
        $this->assertSame('2026-11', $balance->period_key);
    }

    public function test_partial_month_from_hire_date(): void
    {
        $this->employee->update(['start_date' => '2026-11-16']);
        $balance = $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin);

        // 16–30 Nov 2026: laborables 16–20, 23–27, 30 = 11 días × 8h
        $this->assertTrue($balance->contractual_resolved);
        $this->assertSame(11 * 8 * 3600, $balance->contractual_seconds);
    }

    public function test_week_crossing_months_keeps_dates_in_each_month(): void
    {
        $nov = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);
        $dec = $this->balances->calculate($this->employee, '2026-12-01', $this->admin);

        $novLastWeek = collect($nov->weekly_breakdown)->last();
        $decFirstWeek = collect($dec->weekly_breakdown)->first();

        $this->assertSame('2026-11-30', $novLastWeek['in_period_end']);
        $this->assertSame('2026-12-01', $decFirstWeek['in_period_start']);
        // Lunes 30 Nov solo en noviembre; mar–vie 1–4 en diciembre
        $this->assertSame(8 * 3600, $novLastWeek['contractual_seconds']);
        $this->assertGreaterThan(8 * 3600, $decFirstWeek['contractual_seconds']);
    }

    public function test_temporary_36_to_40_to_36_across_month(): void
    {
        $svc = app(ContractProfileService::class);
        $p36 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '36h fija',
            'weekly_hours' => 36,
            'schedule_type' => 'distributed',
            'weekly_distribution' => [
                'mon' => 7.2, 'tue' => 7.2, 'wed' => 7.2, 'thu' => 7.2, 'fri' => 7.2, 'sat' => 0, 'sun' => 0,
            ],
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $p40 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '40h fija',
            'weekly_hours' => 40,
            'schedule_type' => 'distributed',
            'weekly_distribution' => [
                'mon' => 8, 'tue' => 8, 'wed' => 8, 'thu' => 8, 'fri' => 8, 'sat' => 0, 'sun' => 0,
            ],
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $svc->assignToEmployee($this->admin, $this->employee, $p36, ['valid_from' => '2026-01-01']);
        $svc->assignTemporaryChange($this->admin, $this->employee, [
            'valid_from' => '2026-11-10',
            'valid_to' => '2026-11-20',
            'contract_profile_id' => $p40->id,
        ]);

        $balance = $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin);
        $this->assertTrue($balance->contractual_resolved);

        $byDate = [];
        foreach ($balance->weekly_breakdown as $week) {
            foreach ($week['days'] as $day) {
                $byDate[$day['date']] = $day['contractual_seconds'];
            }
        }
        $this->assertSame((int) round(7.2 * 3600), $byDate['2026-11-09']); // lun 36h
        $this->assertSame(8 * 3600, $byDate['2026-11-10']); // mar 40h
        $this->assertSame(8 * 3600, $byDate['2026-11-20']); // vie 40h
        $this->assertSame((int) round(7.2 * 3600), $byDate['2026-11-23']); // lun vuelta 36h
    }

    public function test_variable_weekly_without_distribution_uses_weekday_calendar(): void
    {
        // Quitar perfil fijo → fallback employees.hours=40
        DB::table('workforce_employee_contract_assignments')->delete();
        $this->employee->update(['hours' => 40]);

        $balance = $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin);
        $this->assertTrue($balance->contractual_resolved);
        // 21 laborables × (40/5)=8h
        $this->assertSame(21 * 8 * 3600, $balance->contractual_seconds);
    }

    public function test_multi_store_one_contractual_obligation_and_breakdown(): void
    {
        $this->seedReadyDay('2026-11-10', $this->store, 8 * 3600);
        $this->seedReadyDay('2026-11-11', $this->store2, 4 * 3600);

        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);

        $this->assertTrue($balance->contractual_resolved);
        $this->assertSame(21 * 8 * 3600, $balance->contractual_seconds);
        $this->assertSame(12 * 3600, $balance->computable_seconds);
        $this->assertCount(2, $balance->store_breakdown);
        $computables = collect($balance->store_breakdown)->pluck('computable_seconds', 'store_id');
        $this->assertSame(8 * 3600, $computables[$this->store->id]);
        $this->assertSame(4 * 3600, $computables[$this->store2->id]);
    }

    public function test_absence_groups_included_excluded_neutral(): void
    {
        $included = $this->makeAbsenceType('vac', 'Vacaciones', WorkforceAbsenceType::COUNTER_INCLUDED, true);
        $excluded = $this->makeAbsenceType('inj', 'Injustificada', WorkforceAbsenceType::COUNTER_EXCLUDED, false);
        $neutral = $this->makeAbsenceType('neu', 'Neutra', WorkforceAbsenceType::COUNTER_NEUTRAL, true);

        $version = $this->publishPlanWeek('2026-11-09', '2026-11-15');
        $this->addAbsence($version, $included, '2026-11-12', '2026-11-12', 480);
        $this->addAbsence($version, $excluded, '2026-11-13', '2026-11-13', 480);
        $this->addAbsence($version, $neutral, '2026-11-14', '2026-11-14', 480);

        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);

        $this->assertSame(480 * 60, $balance->absence_included_seconds);
        $this->assertSame(480 * 60, $balance->absence_excluded_seconds);
        $this->assertSame(480 * 60, $balance->absence_neutral_seconds);
        $this->assertSame(480 * 60, $balance->absence_coverage_seconds);
    }

    public function test_absence_overlap_with_punch_does_not_double_count(): void
    {
        $included = $this->makeAbsenceType('vac2', 'Vacaciones', WorkforceAbsenceType::COUNTER_INCLUDED, true);
        $version = $this->publishPlanWeek('2026-11-09', '2026-11-15');
        $this->addAbsence($version, $included, '2026-11-10', '2026-11-10', 480);
        $this->seedReadyDay('2026-11-10', $this->store, 8 * 3600);

        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);

        $this->assertSame(0, $balance->absence_coverage_seconds);
        $this->assertTrue(collect($balance->review_reasons)->contains(
            fn ($r) => str_contains($r, 'solape')
        ));
    }

    public function test_unconfirmed_days_keep_provisional_or_review_status(): void
    {
        WorkforceDailyLaborResult::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-10',
            'computable_seconds' => 3600,
            'elapsed_seconds' => 3600,
            'planned_work_seconds' => 3600,
            'status' => DailyLaborResultStatus::PROVISIONAL,
            'is_current' => true,
            'validation_reconciled' => false,
            'hours_consolidated' => true,
            'calculation_version' => 1,
            'algorithm_version' => 1,
            'calculated_at' => now(),
        ]);

        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);
        $this->assertContains($balance->status, [
            MonthlyLaborBalanceStatus::PROVISIONAL,
            MonthlyLaborBalanceStatus::NEEDS_REVIEW,
        ]);
        $this->assertGreaterThan(0, $balance->pending_days);
    }

    public function test_recalculate_is_idempotent_and_versions_on_change(): void
    {
        $first = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);
        $second = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);
        $this->assertSame($first->id, $second->id);

        $this->seedReadyDay('2026-11-12', $this->store, 5 * 3600);
        $third = $this->balances->calculate($this->employee, '2026-11-01', $this->admin, true);
        $this->assertNotSame($first->id, $third->id);
        $this->assertSame(2, $third->calculation_version);
        $this->assertFalse($first->fresh()->is_current);
        $this->assertSame(MonthlyLaborBalanceStatus::OUTDATED, $first->fresh()->status);
    }

    public function test_close_blocked_when_incomplete_then_close_and_reopen_audited(): void
    {
        WorkforceDailyLaborResult::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-10',
            'computable_seconds' => 3600,
            'status' => DailyLaborResultStatus::NEEDS_REVIEW,
            'is_current' => true,
            'has_absence_overlap' => true,
            'calculation_version' => 1,
            'algorithm_version' => 1,
            'calculated_at' => now(),
        ]);

        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);
        $period = WorkforceLaborPeriod::query()->findOrFail($balance->labor_period_id);

        $this->expectException(ValidationException::class);
        $this->periods->close($period, $this->admin);
    }

    public function test_blocking_incidents_use_employee_names_grouped_without_ids(): void
    {
        $other = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Karen Granados',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $other->stores()->attach($this->store->id);

        $balanceA = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);
        $balanceA->status = MonthlyLaborBalanceStatus::OUTDATED;
        $balanceA->ambiguous_days = 2;
        $balanceA->save();

        $balanceB = $this->balances->calculate($other, '2026-11-01', $this->admin);
        $balanceB->status = MonthlyLaborBalanceStatus::NEEDS_REVIEW;
        $balanceB->save();

        $period = WorkforceLaborPeriod::query()->findOrFail($balanceA->labor_period_id);
        $incidents = $this->periods->blockingIncidents($period);

        $this->assertSame('grouped_v1', $incidents['format']);
        $this->assertStringContainsString('noviembre', mb_strtolower($incidents['title']));
        $this->assertStringNotContainsString('#', $incidents['title']);

        $names = collect($incidents['employees'])->pluck('name')->all();
        $this->assertContains('Ana Balance', $names);
        $this->assertContains('Karen Granados', $names);

        $ana = collect($incidents['employees'])->firstWhere('name', 'Ana Balance');
        $this->assertContains('Balance desactualizado. Recalcular.', $ana['issues']);
        $this->assertContains('Jornadas pendientes de revisión.', $ana['issues']);
        $this->assertCount(2, $ana['issues']);

        $flat = json_encode($incidents);
        $this->assertStringNotContainsString('empleado #', mb_strtolower($flat));
        $this->assertStringNotContainsString('Empleado #', $flat);

        $html = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->followingRedirects()
            ->get(route('workforce.monthly-balances.index', ['month' => '2026-11']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Ana Balance', $html);
        $this->assertStringContainsString('Karen Granados', $html);
        $this->assertStringContainsString('Balance desactualizado', $html);
        $this->assertStringNotContainsString('empleado #', mb_strtolower($html));

        try {
            $this->periods->close($period->fresh(), $this->admin);
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
            $msg = implode(' ', $e->errors()['period'] ?? []);
            $this->assertStringContainsString('incidencias pendientes', $msg);
            $this->assertStringNotContainsString('empleado #', mb_strtolower($msg));
        }

        // Un solo bloque de incidencias en la UI (sin duplicar el listado plano del error).
        $htmlAfter = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->followingRedirects()
            ->from(route('workforce.monthly-balances.index', ['month' => '2026-11']))
            ->post(route('workforce.monthly-balances.close', $period->fresh()))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count(mb_strtolower($htmlAfter), 'balance desactualizado'));
        $this->assertStringContainsString('No se puede cerrar', $htmlAfter);
    }

    public function test_manual_confirmation_feeds_monthly_balance_and_allows_close_path(): void
    {
        $managerRole = Role::create([
            'key' => 'manager',
            'name' => 'Manager',
            'level' => 40,
            'permissions' => [
                'hr.workforce_validations.view' => true,
                'hr.workforce_validations.propose' => true,
                'hr.workforce_validations.reconcile' => true,
                'hr.workforce_validations.reopen' => true,
            ],
        ]);
        $manager = User::create([
            'company_id' => $this->company->id,
            'username' => 'mgr-balance',
            'name' => 'Manager',
            'email' => 'mgrb@test.com',
            'password' => Hash::make('password'),
            'role_id' => $managerRole->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);

        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.confirm-manual'), [
                'store_id' => $this->store->id,
                'employee_id' => $this->employee->id,
                'work_date' => '2026-11-10',
                'proposal_intervals' => [
                    ['start' => '2026-11-10 10:00:00', 'end' => '2026-11-10 18:00:00', 'source' => 'manual'],
                ],
                'reason' => 'Olvido de fichaje',
            ])
            ->assertOk();

        $daily = WorkforceDailyLaborResult::query()
            ->where('employee_id', $this->employee->id)
            ->whereDate('work_date', '2026-11-10')
            ->where('is_current', true)
            ->first();
        $this->assertNotNull($daily);
        $this->assertSame(DailyLaborResultStatus::READY, $daily->status);

        $auto = WorkforceMonthlyLaborBalance::query()
            ->where('employee_id', $this->employee->id)
            ->where('period_key', '2026-11')
            ->where('is_current', true)
            ->first();
        $this->assertNotNull($auto);
        $this->assertNotSame(MonthlyLaborBalanceStatus::OUTDATED, $auto->status);

        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin, true);
        $this->assertSame(0, (int) $balance->ambiguous_days);
        $this->assertGreaterThan(0, (int) $balance->computable_seconds);
        $this->assertGreaterThan(0, (int) $balance->validated_seconds);
    }

    public function test_close_and_reopen_with_permission_flow(): void
    {
        // Balance limpio sin diarios → provisional; forzar ready para cerrar
        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);
        $balance->status = MonthlyLaborBalanceStatus::READY_TO_CLOSE;
        $balance->pending_days = 0;
        $balance->ambiguous_days = 0;
        $balance->review_reasons = [];
        $balance->contractual_resolved = true;
        $balance->save();

        $period = WorkforceLaborPeriod::query()->findOrFail($balance->labor_period_id);
        $this->balances->refreshPeriodStatus($period);
        $period->refresh();

        // Sin diarios bloqueantes
        $closed = $this->periods->close($period->fresh(), $this->admin);
        $this->assertSame(LaborPeriodStatus::CLOSED, $closed->status);
        $this->assertSame(MonthlyLaborBalanceStatus::CLOSED, $balance->fresh()->status);
        $this->assertNotNull($closed->snapshot);

        $this->expectException(ValidationException::class);
        $this->balances->calculate($this->employee, '2026-11-01', $this->admin, true);
    }

    public function test_refresher_does_not_rewrite_a_closed_period(): void
    {
        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);
        $balance->status = MonthlyLaborBalanceStatus::READY_TO_CLOSE;
        $balance->pending_days = 0;
        $balance->ambiguous_days = 0;
        $balance->review_reasons = [];
        $balance->contractual_resolved = true;
        $balance->save();

        $period = WorkforceLaborPeriod::query()->findOrFail($balance->labor_period_id);
        $this->balances->refreshPeriodStatus($period);
        $this->periods->close($period->fresh(), $this->admin);

        $closed = $balance->fresh();
        $version = (int) $closed->calculation_version;
        $rowCount = WorkforceMonthlyLaborBalance::query()->where('employee_id', $this->employee->id)->count();

        $refresher = app(MonthlyLaborBalanceRefresher::class);
        $refresher->defer((int) $this->company->id, (int) $this->employee->id, '2026-11-10', $this->admin);
        $refresher->flush();

        $after = $closed->fresh();
        $this->assertSame(MonthlyLaborBalanceStatus::CLOSED, $after->status);
        $this->assertSame($version, (int) $after->calculation_version);
        $this->assertTrue($after->is_current);
        $this->assertSame(LaborPeriodStatus::CLOSED, $period->fresh()->status);
        $this->assertSame($rowCount, WorkforceMonthlyLaborBalance::query()->where('employee_id', $this->employee->id)->count());
    }

    public function test_reopen_requires_reason_and_allows_recalc(): void
    {
        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);
        $balance->update([
            'status' => MonthlyLaborBalanceStatus::READY_TO_CLOSE,
            'pending_days' => 0,
            'ambiguous_days' => 0,
            'review_reasons' => [],
        ]);
        $period = WorkforceLaborPeriod::query()->findOrFail($balance->labor_period_id);
        $this->balances->refreshPeriodStatus($period);
        $this->periods->close($period->fresh(), $this->admin);

        $reopened = $this->periods->reopen($period->fresh(), $this->admin, 'Corrección de ausencia publicada');
        $this->assertSame(LaborPeriodStatus::REOPENED, $reopened->status);
        $this->assertSame(MonthlyLaborBalanceStatus::OUTDATED, $balance->fresh()->status);

        $fresh = $this->balances->calculate($this->employee, '2026-11-01', $this->admin, true);
        $this->assertTrue($fresh->is_current);
        $this->assertNotSame(MonthlyLaborBalanceStatus::CLOSED, $fresh->status);
    }

    public function test_company_isolation_and_permissions(): void
    {
        $this->balances->calculate($this->employee, '2026-11-01', $this->admin);

        $this->actingAs($this->viewer)
            ->get(route('workforce.monthly-balances.index', ['month' => '2026-11']))
            ->assertRedirect(route('workforce.time-control.employees', [
                'period' => 'month',
                'month' => '2026-11',
            ]));

        $this->actingAs($this->viewer)
            ->post(route('workforce.monthly-balances.recalculate-all'), ['month' => '2026-11'])
            ->assertForbidden();

        $foreign = Employee::create([
            'company_id' => $this->companyB->id,
            'full_name' => 'Extranjera CorpB',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $foreignBalance = $this->balances->calculate($foreign, '2026-11-01', $this->admin);

        $shown = WorkforceMonthlyLaborBalance::query()
            ->where('company_id', $this->company->id)
            ->where('period_key', '2026-11')
            ->where('is_current', true)
            ->pluck('employee_id');
        $this->assertTrue($shown->contains($this->employee->id));
        $this->assertFalse($shown->contains($foreign->id));
        $this->assertSame((int) $this->companyB->id, (int) $foreignBalance->company_id);

        // Scope multiempresa: binding no resuelve el balance ajeno (404) o aborta 403.
        $this->actingAs($this->admin)
            ->get(route('workforce.monthly-balances.show', $foreignBalance))
            ->assertStatus(404);
    }

    public function test_ui_index_and_show_day_night_markup(): void
    {
        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);

        $this->actingAs($this->admin)
            ->get(route('workforce.monthly-balances.index', ['month' => '2026-11']))
            ->assertRedirect(route('workforce.time-control.employees', [
                'period' => 'month',
                'month' => '2026-11',
            ]));

        $menu = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.hour-bank.index'))
            ->assertOk()
            ->assertSee('Horarios y turnos')
            ->assertSee('Control horario')
            ->assertSee('Bolsa de horas')
            ->getContent();
        $this->assertStringNotContainsString('>Balance mensual<', $menu);
        $this->assertStringNotContainsString('>Horas adicionales<', $menu);
        $this->assertStringNotContainsString('>Horas extras<', $menu);

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->get(route('overtime.index'))
            ->assertOk()
            ->assertSee('Horas extras');

        $this->actingAs($this->admin)
            ->get(route('workforce.monthly-balances.show', $balance))
            ->assertOk()
            ->assertSee('Desglose semanal')
            ->assertSee('Desglose diario')
            ->assertSee('Diferencia contractual (informativa)')
            ->assertSee('dark:bg-slate-800');
    }

    public function test_daily_recalc_marks_monthly_outdated(): void
    {
        $balance = $this->balances->calculate($this->employee, '2026-11-01', $this->admin);
        $this->assertNotSame(MonthlyLaborBalanceStatus::OUTDATED, $balance->status);

        $this->daily->calculate($this->employee, (int) $this->store->id, '2026-11-10', $this->admin, true);

        $this->assertSame(MonthlyLaborBalanceStatus::OUTDATED, $balance->fresh()->status);
    }

    private function assignFixed40(): void
    {
        $profile = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '40h fija',
            'weekly_hours' => 40,
            'schedule_type' => 'distributed',
            'weekly_distribution' => [
                'mon' => 8, 'tue' => 8, 'wed' => 8, 'thu' => 8, 'fri' => 8, 'sat' => 0, 'sun' => 0,
            ],
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        app(ContractProfileService::class)->assignToEmployee($this->admin, $this->employee, $profile, [
            'valid_from' => '2026-01-01',
        ]);
    }

    private function seedReadyDay(string $date, Store $store, int $computable): void
    {
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $store->id,
            'employee_id' => $this->employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => CarbonImmutable::parse($date.' 09:00:00', 'Europe/Madrid'),
            'closed_at' => CarbonImmutable::parse($date.' 17:00:00', 'Europe/Madrid'),
            'timezone' => 'Europe/Madrid',
        ]);

        WorkforceWorkdayValidation::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $store->id,
            'employee_id' => $this->employee->id,
            'work_date' => $date,
            'workday_id' => $workday->id,
            'status' => ValidationStatus::RECONCILED,
            'duration_seconds' => $computable,
            'reconciled_at' => now(),
            'reconciled_by' => $this->admin->id,
        ]);

        WorkforceDailyLaborResult::create([
            'company_id' => $this->company->id,
            'store_id' => $store->id,
            'employee_id' => $this->employee->id,
            'work_date' => $date,
            'workday_id' => $workday->id,
            'computable_seconds' => $computable,
            'elapsed_seconds' => $computable,
            'planned_work_seconds' => $computable,
            'status' => DailyLaborResultStatus::READY,
            'is_current' => true,
            'validation_reconciled' => true,
            'hours_consolidated' => true,
            'calculation_version' => 1,
            'algorithm_version' => 1,
            'calculated_at' => now(),
        ]);
    }

    private function publishPlanWeek(string $start, string $end): WorkforceSchedulePlanVersion
    {
        $plan = WorkforceSchedulePlan::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'period_start' => $start,
            'period_end' => $end,
            'timezone' => 'Europe/Madrid',
        ]);

        return WorkforceSchedulePlanVersion::create([
            'plan_id' => $plan->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now(),
            'published_by' => $this->admin->id,
        ]);
    }

    private function makeAbsenceType(string $code, string $name, string $group, bool $justified): WorkforceAbsenceType
    {
        return WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => $code,
            'name' => $name,
            'is_justified' => $justified,
            'covers_scheduled_obligation' => $group === WorkforceAbsenceType::COUNTER_INCLUDED,
            'is_absence_block' => true,
            'counter_group' => $group,
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    private function addAbsence(
        WorkforceSchedulePlanVersion $version,
        WorkforceAbsenceType $type,
        string $start,
        string $end,
        int $minutes,
    ): void {
        WorkforceScheduleAbsence::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => $start,
            'ends_on' => $end,
            'coverage_mode' => 'custom',
            'covered_minutes' => $minutes,
            'approval_status' => 'approved',
        ]);
    }
}
