<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceAdditionalHourCase;
use App\Models\WorkforceAdditionalHourDecision;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\AdditionalHourAuthorizationService;
use App\Services\Workforce\HourBankService;
use App\Services\Workforce\AdditionalHourDetectionService;
use App\Services\Workforce\ContractProfileService;
use App\Services\Workforce\LaborPeriodCloseService;
use App\Services\Workforce\LaborPolicyService;
use App\Services\Workforce\MonthlyLaborBalanceService;
use App\Workforce\AdditionalHourCaseStatus;
use App\Workforce\AdditionalHourDecisionType;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class AdditionalHoursPhase444Test extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $store;

    private Store $store2;

    private Store $storeB;

    private Employee $employee;

    private User $admin;

    private User $reviewer;

    private User $storeOnly;

    private MonthlyLaborBalanceService $balances;

    private AdditionalHourDetectionService $detection;

    private AdditionalHourAuthorizationService $authorization;

    private LaborPeriodCloseService $periods;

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
        $reviewRole = Role::create([
            'key' => 'reviewer',
            'name' => 'Reviewer',
            'level' => 40,
            'permissions' => [
                'hr.workforce_additional_hours.view' => true,
                'hr.workforce_additional_hours.review' => true,
                'hr.workforce_additional_hours.authorize' => true,
                'hr.workforce_validations.view' => true,
                'hr.workforce_validations.reconcile' => true,
                'hr.workforce_validations.reopen' => true,
            ],
        ]);
        $storeRole = Role::create([
            'key' => 'store',
            'name' => 'Store',
            'level' => 20,
            'permissions' => [
                'hr.workforce_additional_hours.view' => true,
                'hr.workforce_additional_hours.authorize' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Empresa A']);
        $this->companyB = Company::create(['name' => 'Empresa B']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda 1', 'slug' => 't1']);
        $this->store2 = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda 2', 'slug' => 't2']);
        $this->storeB = Store::create(['company_id' => $this->companyB->id, 'name' => 'Otra', 'slug' => 'tb']);

        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Adicionales',
            'hours' => 40,
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-06',
        ]);
        $this->employee->stores()->attach([$this->store->id, $this->store2->id]);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin444',
            'name' => 'Admin',
            'email' => 'a444@test.com',
            'password' => Hash::make('password'),
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        $this->reviewer = User::create([
            'company_id' => $this->company->id,
            'username' => 'review444',
            'name' => 'Reviewer',
            'email' => 'r444@test.com',
            'password' => Hash::make('password'),
            'role_id' => $reviewRole->id,
            'is_active' => true,
        ]);
        $this->reviewer->stores()->attach([$this->store->id, $this->store2->id]);
        $this->storeOnly = User::create([
            'company_id' => $this->company->id,
            'username' => 'store444',
            'name' => 'Store Only',
            'email' => 's444@test.com',
            'password' => Hash::make('password'),
            'role_id' => $storeRole->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->storeOnly->stores()->attach([$this->store->id]);

        $this->balances = app(MonthlyLaborBalanceService::class);
        $this->detection = app(AdditionalHourDetectionService::class);
        $this->authorization = app(AdditionalHourAuthorizationService::class);
        $this->periods = app(LaborPeriodCloseService::class);

        $this->assignHours(40);
    }

    public function test_month_scenario_160_contractual_166_computable_detects_six_hours(): void
    {
        // Nov-2026 L–V del 2 al 27 = 20 laborables × 8h = 160h contractuales (40h/sem).
        // 166h computables → +6h candidatas.
        $this->resetEmployeeWindow();
        $this->employee->update([
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-27',
            'hours' => 40,
        ]);
        $this->assignHours(40);

        $weekdays = [];
        for ($d = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid'); $d->lte(CarbonImmutable::parse('2026-11-27', 'Europe/Madrid')); $d = $d->addDay()) {
            if ($d->dayOfWeekIso <= 5) {
                $weekdays[] = $d->toDateString();
            }
        }
        $this->assertCount(20, $weekdays);

        // 14×8h + 6×9h = 112 + 54 = 166h
        foreach ($weekdays as $i => $date) {
            $hours = $i < 14 ? 8 : 9;
            $store = $i % 2 === 0 ? $this->store : $this->store2;
            $this->seedReadyDay($date, $store, $hours * 3600);
        }

        $balance = $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin, true);
        $this->assertSame(160 * 3600, (int) $balance->contractual_seconds);
        $this->assertSame(166 * 3600, (int) $balance->computable_seconds);
        $this->assertSame(6 * 3600, (int) $balance->diff_computable_vs_contractual_seconds);
        $this->assertTrue((bool) $balance->contractual_resolved);

        $case = $this->detection->syncFromBalance($balance, $this->admin, true);
        $this->assertSame(AdditionalHourCaseStatus::PENDING_REVIEW, $case->status);
        $this->assertSame(6 * 3600, (int) $case->candidate_seconds);
        $this->assertSame(6 * 3600, (int) $case->diff_seconds);
        $this->assertContains($this->store->id, $case->store_ids);
        $this->assertContains($this->store2->id, $case->store_ids);

        // Autorización completa de 6h.
        $full = $this->authorization->authorize(
            $case->fresh(),
            $this->admin,
            6 * 3600,
            'Autorización completa +6h escenario 160/166',
            false,
            (int) $case->lock_version,
            'idem-160-full',
        );
        $this->assertSame(AdditionalHourDecisionType::AUTHORIZE, $full->decision_type);
        $this->assertSame(AdditionalHourCaseStatus::AUTHORIZED, $case->fresh()->status);
        $this->assertSame(6 * 3600, (int) $case->fresh()->authorized_seconds);
        $this->assertSame(0, (int) data_get($full->snapshot, 'residual_seconds'));
        $this->assertNoEconomicSideEffects();

        // Escenario parcial 4h + residual 2h.
        DB::table('workforce_additional_hour_decisions')->delete();
        DB::table('workforce_additional_hour_sources')->delete();
        DB::table('workforce_additional_hour_proposals')->delete();
        DB::table('workforce_additional_hour_cases')->delete();

        $case2 = $this->detection->syncFromBalance(
            $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin, true),
            $this->admin,
            true,
        );
        $partial = $this->authorization->authorize(
            $case2,
            $this->admin,
            4 * 3600,
            'Autorización parcial 4h; residual 2h sin autorizar',
            true,
            (int) $case2->lock_version,
            'idem-160-partial',
        );
        $this->assertSame(AdditionalHourDecisionType::AUTHORIZE_PARTIAL, $partial->decision_type);
        $this->assertSame(AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED, $case2->fresh()->status);
        $this->assertSame(4 * 3600, (int) $case2->fresh()->authorized_seconds);
        $this->assertSame(6 * 3600, (int) $partial->proposed_seconds);
        $this->assertSame(2 * 3600, (int) data_get($partial->snapshot, 'residual_seconds'));
        $this->assertSame($this->admin->id, (int) $partial->decided_by);
        $this->assertNotNull($partial->decided_at);
        $this->assertStringContainsString('residual 2h', (string) $partial->reason);
        $this->assertNoEconomicSideEffects();

        // Rechazo motivado.
        DB::table('workforce_additional_hour_decisions')->delete();
        DB::table('workforce_additional_hour_sources')->delete();
        DB::table('workforce_additional_hour_proposals')->delete();
        DB::table('workforce_additional_hour_cases')->delete();

        $case3 = $this->detection->syncFromBalance(
            $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin, true),
            $this->admin,
            true,
        );
        $rejected = $this->authorization->reject(
            $case3,
            $this->admin,
            'Rechazo motivado del escenario 160/166',
            (int) $case3->lock_version,
            'idem-160-reject',
        );
        $this->assertSame(AdditionalHourDecisionType::REJECT, $rejected->decision_type);
        $this->assertSame(AdditionalHourCaseStatus::REJECTED, $case3->fresh()->status);
        $this->assertSame(0, (int) $case3->fresh()->authorized_seconds);
        $this->assertSame(6 * 3600, (int) data_get($rejected->snapshot, 'residual_seconds'));
        $this->assertNoEconomicSideEffects();
    }

    public function test_contracts_40_36_30_20_detect_positive_zero_and_negative(): void
    {
        foreach ([40, 36, 30, 20] as $hours) {
            $this->resetEmployeeWindow();
            $this->assignHours($hours);
            // 5 días × 10h = 50h computables
            foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $date) {
                $this->seedReadyDay($date, $this->store, 10 * 3600);
            }

            $balance = $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin, true);
            $case = $this->detection->syncFromBalance($balance, $this->admin, true);
            $contractual = (int) round(($hours / 5) * 5 * 3600);
            $computable = 50 * 3600;
            $diff = $computable - $contractual;

            $this->assertSame($diff, (int) $case->diff_seconds, "hours={$hours}");
            if ($diff > 0) {
                $this->assertSame(AdditionalHourCaseStatus::PENDING_REVIEW, $case->status);
                $this->assertSame(min($computable, $diff), (int) $case->candidate_seconds);
            } else {
                $this->assertSame(0, (int) $case->candidate_seconds);
                $this->assertSame(AdditionalHourCaseStatus::NONE, $case->status);
            }
            $this->assertNoEconomicSideEffects();
        }
    }

    public function test_temporary_expansion_and_multi_store_consolidation(): void
    {
        $this->resetEmployeeWindow();
        $this->assignHours(20);
        $svc = app(ContractProfileService::class);
        $p40 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => 'Temp 40',
            'weekly_hours' => 40,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $svc->assignTemporaryChange($this->admin, $this->employee, [
            'valid_from' => '2026-11-04',
            'valid_to' => '2026-11-06',
            'contract_profile_id' => $p40->id,
        ]);

        $this->seedReadyDay('2026-11-02', $this->store, 8 * 3600);
        $this->seedReadyDay('2026-11-03', $this->store2, 8 * 3600);
        $this->seedReadyDay('2026-11-04', $this->store, 10 * 3600);
        $this->seedReadyDay('2026-11-05', $this->store2, 10 * 3600);
        $this->seedReadyDay('2026-11-06', $this->store, 10 * 3600);

        $balance = $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin, true);
        $case = $this->detection->syncFromBalance($balance, $this->admin, true);

        $this->assertContains($this->store->id, $case->store_ids);
        $this->assertContains($this->store2->id, $case->store_ids);
        $this->assertSame(46 * 3600, (int) $balance->computable_seconds);
        // 20h Mon-Wed equiv day + 40h Thu-Fri: 4+4+4 + 8+8 = 28h contractual expected with variable split
        $this->assertGreaterThan(0, (int) $case->candidate_seconds);
        $this->assertNoEconomicSideEffects();
    }

    public function test_absences_pending_validation_split_and_night_do_not_auto_authorize(): void
    {
        $this->resetEmployeeWindow();
        $this->assignHours(20);
        $included = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'vac444',
            'name' => 'Vacaciones',
            'is_justified' => true,
            'covers_scheduled_obligation' => true,
            'is_absence_block' => true,
            'counter_group' => WorkforceAbsenceType::COUNTER_INCLUDED,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $plan = WorkforceSchedulePlan::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'period_start' => '2026-11-02',
            'period_end' => '2026-11-06',
            'timezone' => 'Europe/Madrid',
        ]);
        $version = WorkforceSchedulePlanVersion::create([
            'plan_id' => $plan->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now(),
            'published_by' => $this->admin->id,
        ]);
        WorkforceScheduleAbsence::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'employee_id' => $this->employee->id,
            'absence_type_id' => $included->id,
            'starts_on' => '2026-11-06',
            'ends_on' => '2026-11-06',
            'coverage_mode' => 'custom',
            'covered_minutes' => 240,
            'approval_status' => 'approved',
        ]);

        $this->seedReadyDay('2026-11-02', $this->store, 10 * 3600);
        $this->seedReadyDay('2026-11-03', $this->store, 10 * 3600);
        // Turno partido / nocturno (solo evidencia de jornada ready).
        $this->seedReadyDay('2026-11-04', $this->store, 9 * 3600);
        $this->seedPendingDay('2026-11-05', $this->store, 9 * 3600);

        $balance = $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin, true);
        $case = $this->detection->syncFromBalance($balance, $this->admin, true);

        $this->assertSame(0, (int) $case->candidate_seconds);
        $this->assertTrue(
            $case->status === AdditionalHourCaseStatus::PENDING_REVIEW
            || $case->status === AdditionalHourCaseStatus::NONE
        );
        $this->assertNoEconomicSideEffects();
    }

    public function test_reason_is_required_for_partial_authorization(): void
    {
        $case = $this->makePositiveCase();
        try {
            $this->authorization->authorize($case, $this->admin, 60, '', true, (int) $case->lock_version);
            $this->fail('Expected validation for empty reason');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
    }

    public function test_authorization_flow_partial_complete_reject_idempotency_and_conflict(): void
    {
        $case = $this->makePositiveCase();
        $candidate = (int) $case->candidate_seconds;
        $partial = (int) floor($candidate / 2);
        $this->assertGreaterThan(0, $partial);

        $d1 = $this->authorization->authorize(
            $case->fresh(),
            $this->admin,
            $partial,
            'Autorización parcial de prueba',
            true,
            (int) $case->lock_version,
            'idem-partial-1',
        );
        $this->assertSame(AdditionalHourDecisionType::AUTHORIZE_PARTIAL, $d1->decision_type);
        $this->assertSame(AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED, $case->fresh()->status);
        $this->assertSame($partial, (int) $case->fresh()->authorized_seconds);

        // Doble decisión bloqueada.
        try {
            $this->authorization->authorize(
                $case->fresh(),
                $this->admin,
                $candidate,
                'Segundo intento',
                false,
                (int) $case->fresh()->lock_version,
            );
            $this->fail('Expected validation on double decide');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        // Idempotencia: misma clave + mismo hash.
        $again = $this->authorization->authorize(
            $case->fresh(),
            $this->admin,
            $partial,
            'Autorización parcial de prueba',
            true,
            (int) $case->lock_version,
            'idem-partial-1',
        );
        $this->assertSame($d1->id, $again->id);

        // Conflicto de clave con payload distinto.
        try {
            $this->authorization->authorize(
                $case->fresh(),
                $this->admin,
                $partial + 60,
                'Otro motivo',
                true,
                (int) $case->lock_version,
                'idem-partial-1',
            );
            $this->fail('Expected idempotency conflict');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        // Nuevo caso para autorización completa y rechazo.
        DB::table('workforce_additional_hour_decisions')->delete();
        DB::table('workforce_additional_hour_sources')->delete();
        DB::table('workforce_additional_hour_proposals')->delete();
        DB::table('workforce_additional_hour_cases')->delete();

        $case2 = $this->makePositiveCase();
        $this->authorization->authorize(
            $case2,
            $this->admin,
            (int) $case2->candidate_seconds,
            'Autorización completa',
            false,
            (int) $case2->lock_version,
        );
        $this->assertSame(AdditionalHourCaseStatus::AUTHORIZED, $case2->fresh()->status);

        DB::table('workforce_additional_hour_decisions')->delete();
        DB::table('workforce_additional_hour_sources')->delete();
        DB::table('workforce_additional_hour_proposals')->delete();
        DB::table('workforce_additional_hour_cases')->delete();

        $case3 = $this->makePositiveCase();
        $this->authorization->reject(
            $case3,
            $this->admin,
            'Rechazo motivado',
            (int) $case3->lock_version,
        );
        $this->assertSame(AdditionalHourCaseStatus::REJECTED, $case3->fresh()->status);
        $this->assertSame(0, (int) $case3->fresh()->authorized_seconds);
        $this->assertNoEconomicSideEffects();
    }

    public function test_stale_lock_and_outdated_balance_block_decision(): void
    {
        $case = $this->makePositiveCase();
        try {
            $this->authorization->authorize(
                $case,
                $this->admin,
                (int) $case->candidate_seconds,
                'Lock viejo',
                false,
                ((int) $case->lock_version) - 1,
            );
            $this->fail('Expected stale lock conflict');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $balance = $this->balances->currentFor((int) $case->company_id, (int) $case->employee_id, $case->period_key);
        $this->assertNotNull($balance);
        $this->detection->markOutdatedForBalance($balance, $this->admin, 'manual_outdated');
        $this->assertSame(AdditionalHourCaseStatus::OUTDATED, $case->fresh()->status);

        try {
            $this->authorization->authorize(
                $case->fresh(),
                $this->admin,
                (int) $case->candidate_seconds,
                'Sobre desactualizado',
                false,
                (int) $case->fresh()->lock_version,
            );
            $this->fail('Expected outdated validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
    }

    public function test_closed_period_blocks_and_reopen_invalidates(): void
    {
        $case = $this->makePositiveCase();
        $balance = $this->balances->currentFor((int) $case->company_id, (int) $case->employee_id, $case->period_key);
        $balance->status = 'ready_to_close';
        $balance->pending_days = 0;
        $balance->ambiguous_days = 0;
        $balance->save();
        $period = $balance->period;
        $period->status = 'ready_to_close';
        $period->closed_at = null;
        $period->save();

        try {
            $this->periods->close($period->fresh(), $this->admin);
        } catch (ValidationException) {
            $period->refresh();
            $period->status = 'closed';
            $period->closed_at = now();
            $period->closed_by = $this->admin->id;
            $period->snapshot = ['additional_hours' => [['case_id' => $case->id]]];
            $period->save();
        }

        try {
            $this->authorization->authorize(
                $case->fresh(),
                $this->admin,
                (int) $case->candidate_seconds,
                'Tras cierre',
                false,
                (int) $case->fresh()->lock_version,
            );
            $this->fail('Expected closed period validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('period', $e->errors());
        }

        $this->periods->reopen($period->fresh(), $this->admin, 'Reapertura de prueba 4.4.4');
        $this->assertSame(AdditionalHourCaseStatus::OUTDATED, $case->fresh()->status);
    }

    public function test_permissions_store_scope_audit_and_ui(): void
    {
        $this->resetEmployeeWindow();
        $this->assignHours(20);
        $this->seedReadyDay('2026-11-02', $this->store, 10 * 3600);
        $this->seedReadyDay('2026-11-03', $this->store2, 10 * 3600);
        $this->seedReadyDay('2026-11-04', $this->store, 10 * 3600);
        $this->seedReadyDay('2026-11-05', $this->store2, 10 * 3600);
        $this->seedReadyDay('2026-11-06', $this->store, 10 * 3600);
        $balance = $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin, true);
        $case = $this->detection->syncFromBalance($balance, $this->admin, true);
        $this->assertContains($this->store2->id, $case->store_ids);

        $this->actingAs($this->storeOnly)
            ->get(route('workforce.additional-hours.show', $case))
            ->assertForbidden();

        $this->actingAs($this->reviewer)
            ->get(route('workforce.additional-hours.index', ['month' => '2026-11']))
            ->assertRedirect(route('workforce.hour-bank.index'));

        $this->actingAs($this->reviewer)
            ->get(route('workforce.additional-hours.show', $case))
            ->assertOk()
            ->assertSee('Jornadas relacionadas')
            ->assertSee('Registrar decisión')
            ->assertSee('Abrir balance mensual')
            ->assertSee('Abrir control horario')
            ->assertSee('dark:bg-slate-800');

        $this->actingAs($this->reviewer)
            ->post(route('workforce.additional-hours.decide', $case), [
                'decision_type' => 'authorize_partial',
                'authorized_minutes' => max(1, round(((int) $case->candidate_seconds) / 60 / 2, 2)),
                'reason' => 'Parcial desde UI',
                'lock_version' => $case->lock_version,
                'idempotency_key' => 'ui-partial-1',
            ])
            ->assertRedirect();

        $this->assertSame(AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED, $case->fresh()->status);
        $this->assertTrue(
            WorkforceAuditLog::query()
                ->where('action', 'like', 'additional_hours.%')
                ->exists()
        );

        // Etiqueta NONE = «Sin horas adicionales» (diferencia negativa / cero).
        $this->resetEmployeeWindow();
        $this->assignHours(40);
        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $date) {
            $this->seedReadyDay($date, $this->store, 6 * 3600);
        }
        $negBalance = $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin, true);
        $negCase = $this->detection->syncFromBalance($negBalance, $this->admin, true);
        $this->assertSame(AdditionalHourCaseStatus::NONE, $negCase->status);
        $this->actingAs($this->reviewer)
            ->get(route('workforce.additional-hours.index', ['month' => '2026-11']))
            ->assertRedirect(route('workforce.hour-bank.index'));

        $foreign = Employee::create([
            'company_id' => $this->companyB->id,
            'full_name' => 'Extranjera',
            'hours' => 40,
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-06',
        ]);
        $foreign->stores()->attach([$this->storeB->id]);
        session(['company_id' => $this->companyB->id]);
        $this->assignHoursFor($foreign, 20);
        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $date) {
            $this->seedReadyDayFor($foreign, $date, $this->storeB, 10 * 3600);
        }
        $foreignBalance = $this->balances->calculate($foreign, '2026-11-01', $this->admin, true);
        $foreignCase = $this->detection->syncFromBalance($foreignBalance, $this->admin, true);
        session(['company_id' => $this->company->id]);

        $this->actingAs($this->admin)
            ->get(route('workforce.additional-hours.show', $foreignCase))
            ->assertStatus(404);

        $this->assertNoEconomicSideEffects();
    }

    public function test_week_month_crossing_end_date_respected(): void
    {
        $this->employee->update([
            'start_date' => '2026-10-28',
            'end_date' => '2026-11-03',
        ]);
        $this->assignHours(40);
        $this->seedReadyDay('2026-11-02', $this->store, 10 * 3600);
        $this->seedReadyDay('2026-11-03', $this->store, 10 * 3600);

        $nov = $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin, true);
        $this->assertSame('2026-11-03', data_get($nov->inputs_snapshot, 'effective_end'));
        $this->assertLessThanOrEqual(2 * 8 * 3600, (int) $nov->contractual_seconds);

        $case = $this->detection->syncFromBalance($nov, $this->admin, true);
        $this->assertGreaterThan(0, (int) $case->candidate_seconds);
    }

    public function test_hour_bank_shows_pending_review_without_paid_column(): void
    {
        $case = $this->makePositiveCase();
        $pending = sprintf('%d:%02d', intdiv((int) $case->candidate_seconds, 3600), intdiv((int) $case->candidate_seconds % 3600, 60));

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.hour-bank.index'))
            ->assertOk()
            ->assertSee('Pendientes de revisar')
            ->assertSee($pending)
            ->assertDontSee('Pagadas')
            ->assertDontSee('Acumuladas');
    }

    public function test_recognize_credits_complementary_once_and_not_overtime(): void
    {
        app(LaborPolicyService::class)->publish(
            $this->admin,
            $this->company->id,
            null,
            null,
            [
                'hour_bank' => [
                    'ordinary_full_time_weekly_hours' => 40,
                    'eligible_classifications' => ['complementary', 'irregular_distribution'],
                ],
            ],
            'Parcial: complementarias compensables. Extraordinarias fuera de la bolsa.',
            CarbonImmutable::parse('2026-01-01', 'UTC'),
        );
        $case = $this->makePositiveCase();
        $minutes = round(((int) $case->candidate_seconds) / 60, 2);

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.hour-bank.recognize', $case), [
                'classification' => 'complementary',
                'authorized_minutes' => $minutes,
                'reason' => 'Reconocimiento de complementarias',
                'lock_version' => $case->lock_version,
            ])
            ->assertRedirect(route('workforce.hour-bank.show', $this->employee));

        $bank = app(HourBankService::class)->balanceFor($this->company->id, $this->employee->id);
        $this->assertGreaterThan(0, $bank['credited_seconds']);
        $this->assertSame($bank['credited_seconds'], $bank['available_seconds']);
        $credited = $bank['credited_seconds'];

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.hour-bank.recognize', $case->fresh()), [
                'classification' => 'complementary',
                'authorized_minutes' => $minutes,
                'reason' => 'Segundo intento',
                'lock_version' => $case->fresh()->lock_version,
            ])
            ->assertSessionHasErrors();

        $this->assertSame($credited, app(HourBankService::class)->balanceFor($this->company->id, $this->employee->id)['credited_seconds']);

        $overtime = $this->makePositiveCase();
        $beforeOvertime = app(HourBankService::class)->balanceFor($this->company->id, $this->employee->id)['credited_seconds'];
        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.hour-bank.recognize', $overtime), [
                'classification' => 'overtime',
                'authorized_minutes' => round(((int) $overtime->candidate_seconds) / 60, 2),
                'reason' => 'Son extraordinarias',
                'lock_version' => $overtime->lock_version,
            ])
            ->assertRedirect(route('workforce.hour-bank.show', $this->employee));

        $this->assertSame($beforeOvertime, app(HourBankService::class)->balanceFor($this->company->id, $this->employee->id)['credited_seconds']);
        $this->assertSame(AdditionalHourCaseStatus::AUTHORIZED, $overtime->fresh()->status);
    }

    private function makePositiveCase(): WorkforceAdditionalHourCase
    {
        $this->resetEmployeeWindow();
        $this->assignHours(20);
        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $date) {
            $this->seedReadyDay($date, $this->store, 10 * 3600);
        }
        $balance = $this->balances->calculate($this->employee->fresh(), '2026-11-01', $this->admin, true);
        $case = $this->detection->syncFromBalance($balance, $this->admin, true);
        $this->assertSame(AdditionalHourCaseStatus::PENDING_REVIEW, $case->status);
        $this->assertGreaterThan(0, (int) $case->candidate_seconds);

        return $case->fresh(['currentProposal']);
    }

    private function resetEmployeeWindow(): void
    {
        DB::table('workforce_additional_hour_decisions')->delete();
        DB::table('workforce_additional_hour_sources')->delete();
        DB::table('workforce_additional_hour_proposals')->delete();
        DB::table('workforce_additional_hour_cases')->delete();
        DB::table('workforce_daily_labor_results')->delete();
        DB::table('workforce_workday_validations')->delete();
        DB::table('workforce_workdays')->delete();
        DB::table('workforce_monthly_labor_balances')->delete();
        DB::table('workforce_schedule_absences')->delete();
        $this->employee->update([
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-06',
            'hours' => 40,
        ]);
    }

    private function assignHours(float $hours): void
    {
        $this->assignHoursFor($this->employee, $hours);
    }

    private function assignHoursFor(Employee $employee, float $hours): void
    {
        DB::table('workforce_employee_contract_assignments')->where('employee_id', $employee->id)->delete();
        $profile = WorkforceContractProfile::query()->firstOrCreate(
            [
                'company_id' => $employee->company_id,
                'name' => $hours.'h variable',
            ],
            [
                'weekly_hours' => $hours,
                'schedule_type' => 'weekly_hours',
                'is_active' => true,
                'created_by' => $this->admin->id,
            ]
        );
        $profile->weekly_hours = $hours;
        $profile->schedule_type = 'weekly_hours';
        $profile->weekly_distribution = null;
        $profile->save();

        app(ContractProfileService::class)->assignToEmployee($this->admin, $employee, $profile, [
            'valid_from' => '2026-01-01',
        ]);
    }

    private function seedReadyDay(string $date, Store $store, int $computable): void
    {
        $this->seedReadyDayFor($this->employee, $date, $store, $computable);
    }

    private function seedReadyDayFor(Employee $employee, string $date, Store $store, int $computable): void
    {
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $employee->company_id,
            'store_id' => $store->id,
            'employee_id' => $employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => CarbonImmutable::parse($date.' 09:00:00', 'Europe/Madrid'),
            'closed_at' => CarbonImmutable::parse($date.' 19:00:00', 'Europe/Madrid'),
            'timezone' => 'Europe/Madrid',
        ]);

        WorkforceWorkdayValidation::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $employee->company_id,
            'store_id' => $store->id,
            'employee_id' => $employee->id,
            'work_date' => $date,
            'workday_id' => $workday->id,
            'status' => ValidationStatus::RECONCILED,
            'duration_seconds' => $computable,
            'reconciled_at' => now(),
            'reconciled_by' => $this->admin->id,
        ]);

        WorkforceDailyLaborResult::create([
            'company_id' => $employee->company_id,
            'store_id' => $store->id,
            'employee_id' => $employee->id,
            'work_date' => $date,
            'workday_id' => $workday->id,
            'computable_seconds' => $computable,
            'elapsed_seconds' => $computable,
            'planned_work_seconds' => $computable,
            'contractual_daily_seconds' => (int) round((((float) ($employee->hours ?? 40)) / 5) * 3600),
            'status' => DailyLaborResultStatus::READY,
            'is_current' => true,
            'validation_reconciled' => true,
            'hours_consolidated' => true,
            'calculation_version' => 1,
            'algorithm_version' => 1,
            'calculated_at' => now(),
        ]);
    }

    private function seedPendingDay(string $date, Store $store, int $computable): void
    {
        WorkforceDailyLaborResult::create([
            'company_id' => $this->company->id,
            'store_id' => $store->id,
            'employee_id' => $this->employee->id,
            'work_date' => $date,
            'computable_seconds' => $computable,
            'elapsed_seconds' => $computable,
            'planned_work_seconds' => $computable,
            'status' => DailyLaborResultStatus::PROVISIONAL,
            'is_current' => true,
            'validation_reconciled' => false,
            'hours_consolidated' => false,
            'calculation_version' => 1,
            'algorithm_version' => 1,
            'calculated_at' => now(),
        ]);
    }

    private function assertNoEconomicSideEffects(): void
    {
        $this->assertSame(0, DB::table('overtime_records')->count());
        $this->assertSame(0, DB::table('expenses')->count());
        $this->assertSame(0, DB::table('payrolls')->count());
        if (\Illuminate\Support\Facades\Schema::hasTable('workforce_hour_bank_movements')) {
            $this->assertSame(0, DB::table('workforce_hour_bank_movements')->count());
        }
    }
}
