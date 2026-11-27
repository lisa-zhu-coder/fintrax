<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAdditionalHourCase;
use App\Models\WorkforceAdditionalHourDecision;
use App\Models\WorkforceAdditionalHourProposal;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceHourBankMovement;
use App\Models\WorkforceLaborPeriod;
use App\Services\Workforce\AdditionalHourClassificationService;
use App\Services\Workforce\HourBankService;
use App\Services\Workforce\LaborPolicyService;
use App\Workforce\AdditionalHourCaseStatus;
use App\Workforce\AdditionalHourClassification;
use App\Workforce\AdditionalHourDecisionType;
use App\Workforce\HourBankMovementType;
use App\Workforce\HourBankReservationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class HourBankPhase451Test extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $store;

    private Store $store2;

    private Store $storeB;

    private Employee $employee;

    private User $admin;

    private User $storeOnly;

    private HourBankService $hourBank;

    private AdditionalHourClassificationService $classification;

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
        $storeRole = Role::create([
            'key' => 'store',
            'name' => 'Store',
            'level' => 20,
            'permissions' => [
                'hr.workforce_hour_bank.view' => true,
                'hr.workforce_hour_bank.credit' => true,
                'hr.workforce_hour_bank.reserve' => true,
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
            'full_name' => 'Ana Bolsa',
            'hours' => 40,
            'start_date' => '2026-11-01',
        ]);
        $this->employee->stores()->attach([$this->store->id, $this->store2->id]);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin451',
            'name' => 'Admin',
            'email' => 'a451@test.com',
            'password' => Hash::make('password'),
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        $this->storeOnly = User::create([
            'company_id' => $this->company->id,
            'username' => 'store451',
            'name' => 'Store Only',
            'email' => 's451@test.com',
            'password' => Hash::make('password'),
            'role_id' => $storeRole->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->storeOnly->stores()->attach([$this->store->id]);

        $this->hourBank = app(HourBankService::class);
        $this->classification = app(AdditionalHourClassificationService::class);
        $this->publishPolicy(['complementary', 'irregular_distribution']);
    }

    /**
     * @param  list<string>  $eligible
     */
    private function publishPolicy(array $eligible, array $extra = []): void
    {
        app(LaborPolicyService::class)->publish(
            $this->admin,
            $this->company->id,
            null,
            null,
            [
                'hour_bank' => array_merge([
                    'ordinary_full_time_weekly_hours' => 40,
                    'eligible_classifications' => $eligible,
                ], $extra),
            ],
            'Política de prueba',
            CarbonImmutable::now('UTC'),
        );
    }

    public function test_valid_credit_after_classification(): void
    {
        $decision = $this->makeAuthorizedDecision(6 * 3600, [$this->store->id, $this->store2->id]);
        $this->classification->classify(
            $decision,
            $this->admin,
            AdditionalHourClassification::IRREGULAR_DISTRIBUTION,
            true,
            'Distribución irregular apta por política',
        );

        $movement = $this->hourBank->creditFromDecision(
            $decision->fresh(),
            $this->admin,
            6 * 3600,
            'Acreditación completa 6h',
            'idem-credit-full',
        );

        $this->assertSame(HourBankMovementType::CREDIT_FROM_AUTHORIZATION, $movement->movement_type);
        $this->assertSame(6 * 3600, (int) $movement->seconds);
        $balance = $this->hourBank->balanceFor($this->company->id, $this->employee->id);
        $this->assertSame(6 * 3600, $balance['available_seconds']);
        $this->assertSame(6 * 3600, $balance['credited_seconds']);
        $this->assertSame(0, $balance['reserved_seconds']);
        $this->assertNoEconomicSideEffects();
    }

    public function test_pending_classification_blocks_credit(): void
    {
        $decision = $this->makeAuthorizedDecision(4 * 3600, [$this->store->id]);
        try {
            $this->hourBank->creditFromDecision($decision, $this->admin, 4 * 3600, 'Sin clasificar');
            $this->fail('Expected pending classification validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('classification', $e->errors());
        }
    }

    public function test_non_eligible_classification_blocks_credit(): void
    {
        $decision = $this->makeAuthorizedDecision(4 * 3600, [$this->store->id]);
        $this->classification->classify(
            $decision,
            $this->admin,
            AdditionalHourClassification::OVERTIME,
            false,
            'Extraordinarias no a bolsa',
        );

        try {
            $this->hourBank->creditFromDecision($decision->fresh(), $this->admin, 4 * 3600, 'Intento');
            $this->fail('Expected non-eligible validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('compensation_eligible', $e->errors());
        }
    }

    public function test_policy_rejects_eligible_flag_for_overtime_by_default(): void
    {
        $decision = $this->makeAuthorizedDecision(2 * 3600, [$this->store->id]);
        try {
            $this->classification->classify(
                $decision,
                $this->admin,
                AdditionalHourClassification::OVERTIME,
                true,
                'Intento forzar overtime apta',
            );
            $this->fail('Expected policy eligibility validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('compensation_eligible', $e->errors());
        }
    }

    public function test_full_time_complementary_is_rejected_and_not_credited(): void
    {
        $decision = $this->makeAuthorizedDecision(2 * 3600, [$this->store->id]);
        $before = $decision->only(['classification', 'compensation_eligible', 'classified_at']);

        try {
            $this->classification->classify(
                $decision,
                $this->admin,
                AdditionalHourClassification::COMPLEMENTARY,
                true,
                'Intento complementarias en 40 h',
            );
            $this->fail('Expected complementary rejection on full-time');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('classification', $e->errors());
        }

        $fresh = $decision->fresh();
        $this->assertSame($before['classification'], $fresh->classification);
        $this->assertNull($fresh->classified_at);
        $this->assertSame(0, WorkforceHourBankMovement::query()->count());
    }

    public function test_part_time_complementary_credits_once_when_policy_allows(): void
    {
        $this->employee->update(['hours' => 20]);
        $decision = $this->classifiedAs(AdditionalHourClassification::COMPLEMENTARY, 2 * 3600);
        $movement = $this->hourBank->creditFromDecision($decision, $this->admin, 2 * 3600, 'Complementarias parciales');
        $this->assertSame(2 * 3600, (int) $movement->seconds);
        $this->assertSame(0, DB::table('expenses')->count());
    }

    public function test_overtime_stays_traceable_when_not_compensable(): void
    {
        $decision = $this->makeAuthorizedDecision(2 * 3600, [$this->store->id]);
        $saved = $this->classification->classify(
            $decision,
            $this->admin,
            AdditionalHourClassification::OVERTIME,
            false,
            'Extraordinarias pendientes de liquidación',
        );

        $this->assertFalse((bool) $saved->compensation_eligible);
        $this->assertSame(AdditionalHourClassification::OVERTIME, $saved->classification);

        try {
            $this->hourBank->creditFromDecision($saved->fresh(), $this->admin, 2 * 3600, 'No deben entrar');
            $this->fail('Expected non compensable overtime to stay out of the bank');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('compensation_eligible', $e->errors());
        }

        $this->assertSame(AdditionalHourClassification::OVERTIME, $saved->fresh()->classification);
        $this->assertSame(0, WorkforceHourBankMovement::query()->count());
        $this->assertSame(0, DB::table('expenses')->count());
        $this->assertSame(0, DB::table('overtime_records')->count());
    }

    public function test_overtime_credits_only_when_policy_expressly_allows_rest(): void
    {
        $this->publishPolicy(['overtime', 'irregular_distribution']);
        $decision = $this->classifiedAs(AdditionalHourClassification::OVERTIME, 2 * 3600);
        $movement = $this->hourBank->creditFromDecision($decision, $this->admin, 2 * 3600, 'Extraordinarias compensables con descanso');
        $this->assertSame(2 * 3600, (int) $movement->seconds);
        $this->assertSame(0, DB::table('expenses')->count());
        $this->assertSame(0, DB::table('payrolls')->count());
    }

    public function test_irregular_distribution_credits_for_full_time_when_policy_allows(): void
    {
        $decision = $this->classifiedAs(AdditionalHourClassification::IRREGULAR_DISTRIBUTION, 2 * 3600);
        $movement = $this->hourBank->creditFromDecision($decision, $this->admin, 2 * 3600, 'Distribución irregular', 'idem-irregular');
        $same = $this->hourBank->creditFromDecision($decision->fresh(), $this->admin, 2 * 3600, 'Distribución irregular', 'idem-irregular');
        $this->assertSame($movement->id, $same->id);
        $this->assertSame(2 * 3600, $this->hourBank->balanceFor($this->company->id, $this->employee->id)['credited_seconds']);
    }

    public function test_without_active_policy_hours_are_not_credited(): void
    {
        WorkforceAdditionalHourDecision::query()->delete();
        \App\Models\WorkforceLaborPolicy::query()->where('company_id', $this->company->id)->delete();

        $decision = $this->makeAuthorizedDecision(2 * 3600, [$this->store->id]);
        try {
            $this->classification->classify(
                $decision,
                $this->admin,
                AdditionalHourClassification::IRREGULAR_DISTRIBUTION,
                true,
                'Sin política',
            );
            $this->fail('Expected missing policy');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('compensation_eligible', $e->errors());
        }

        $saved = $this->classification->classify(
            $decision->fresh(),
            $this->admin,
            AdditionalHourClassification::OVERTIME,
            false,
            'Quedan identificadas sin política',
        );
        $this->assertSame(AdditionalHourClassification::OVERTIME, $saved->classification);
        $this->assertSame(0, WorkforceHourBankMovement::query()->count());
    }

    public function test_historical_complementary_decision_is_not_rewritten_and_cannot_be_credited(): void
    {
        $decision = $this->makeAuthorizedDecision(2 * 3600, [$this->store->id]);
        $decision->classification = AdditionalHourClassification::COMPLEMENTARY;
        $decision->compensation_eligible = true;
        $decision->classified_at = now();
        $decision->classified_by = $this->admin->id;
        $decision->classification_reason = 'Decisión histórica incorrecta';
        $decision->save();

        try {
            $this->hourBank->creditFromDecision($decision->fresh(), $this->admin, 2 * 3600, 'No reacreditar');
            $this->fail('Expected historical complementary credit to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('classification', $e->errors());
        }

        $fresh = $decision->fresh();
        $this->assertSame(AdditionalHourClassification::COMPLEMENTARY, $fresh->classification);
        $this->assertTrue((bool) $fresh->compensation_eligible);
        $this->assertSame('Decisión histórica incorrecta', $fresh->classification_reason);
        $this->assertSame(0, WorkforceHourBankMovement::query()->count());
    }

    public function test_closed_period_blocks_credit_when_policy_forbids_it(): void
    {
        $this->publishPolicy(['irregular_distribution'], ['allow_credit_after_period_close' => false]);
        $decision = $this->classifiedAs(AdditionalHourClassification::IRREGULAR_DISTRIBUTION, 3600);
        $period = WorkforceLaborPeriod::query()->findOrFail($decision->labor_period_id);
        $period->status = 'closed';
        $period->closed_at = now();
        $period->closed_by = $this->admin->id;
        $period->save();

        try {
            $this->hourBank->creditFromDecision($decision->fresh(), $this->admin, 3600, 'Tras cierre');
            $this->fail('Expected closed period block');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('period', $e->errors());
        }

        $this->assertSame(AdditionalHourClassification::IRREGULAR_DISTRIBUTION, $decision->fresh()->classification);
        $this->assertSame('closed', $period->fresh()->status);
        $this->assertSame(0, WorkforceHourBankMovement::query()->count());
    }

    public function test_duplicate_credit_blocked_and_idempotent(): void
    {
        $decision = $this->classifiedDecision(3 * 3600);
        $first = $this->hourBank->creditFromDecision($decision, $this->admin, 3 * 3600, 'Primera', 'idem-dup');
        $again = $this->hourBank->creditFromDecision($decision->fresh(), $this->admin, 3 * 3600, 'Primera', 'idem-dup');
        $this->assertSame($first->id, $again->id);

        try {
            $this->hourBank->creditFromDecision($decision->fresh(), $this->admin, 3 * 3600, 'Segunda', 'idem-dup-2');
            $this->fail('Expected duplicate credit validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('decision', $e->errors());
        }
    }

    public function test_partial_and_full_reserve_and_over_balance(): void
    {
        $this->classifiedDecision(5 * 3600);
        $this->hourBank->creditFromDecision(
            WorkforceAdditionalHourDecision::query()->latest('id')->first(),
            $this->admin,
            5 * 3600,
            'Crédito 5h',
        );

        $partial = $this->hourBank->reserve($this->employee, $this->admin, 2 * 3600, 'Reserva parcial', null, $this->store->id);
        $this->assertSame(HourBankReservationStatus::RESERVED, $partial->status);
        $balance = $this->hourBank->balanceFor($this->company->id, $this->employee->id);
        $this->assertSame(3 * 3600, $balance['available_seconds']);
        $this->assertSame(2 * 3600, $balance['reserved_seconds']);

        $full = $this->hourBank->reserve($this->employee, $this->admin, 3 * 3600, 'Reserva resto');
        $this->assertSame(HourBankReservationStatus::RESERVED, $full->status);
        $balance = $this->hourBank->balanceFor($this->company->id, $this->employee->id);
        $this->assertSame(0, $balance['available_seconds']);
        $this->assertSame(5 * 3600, $balance['reserved_seconds']);

        try {
            $this->hourBank->reserve($this->employee, $this->admin, 60, 'Exceso');
            $this->fail('Expected insufficient balance');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('seconds', $e->errors());
        }
    }

    public function test_release_and_consume_with_evidence(): void
    {
        $this->seedCredited(4 * 3600);
        $reservation = $this->hourBank->reserve($this->employee, $this->admin, 2 * 3600, 'Para liberar');
        $this->hourBank->release($reservation, $this->admin, 'Cancelación de plan');
        $this->assertSame(HourBankReservationStatus::RELEASED, $reservation->fresh()->status);
        $this->assertSame(4 * 3600, $this->hourBank->balanceFor($this->company->id, $this->employee->id)['available_seconds']);

        $open = $this->hourBank->reserve($this->employee, $this->admin, 2 * 3600, 'Para consumir');
        try {
            $this->hourBank->consume($open, $this->admin, 'Sin evidencia', []);
            $this->fail('Expected evidence validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('evidence', $e->errors());
        }

        $consume = $this->hourBank->consume(
            $open->fresh(),
            $this->admin,
            'Disfrute confirmado',
            ['summary' => 'Descanso disfrutado el 15/12'],
        );
        $this->assertSame(HourBankMovementType::CONSUME_COMPENSATION, $consume->movement_type);
        $this->assertSame(HourBankReservationStatus::CONSUMED, $open->fresh()->status);

        try {
            $this->hourBank->consume(
                $open->fresh(),
                $this->admin,
                'Doble',
                ['summary' => 'Otra'],
                'consume-duplicate-attempt',
            );
            $this->fail('Expected double consume block');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $balance = $this->hourBank->balanceFor($this->company->id, $this->employee->id);
        $this->assertSame(2 * 3600, $balance['available_seconds']);
        $this->assertSame(0, $balance['reserved_seconds']);
        $this->assertSame(2 * 3600, $balance['consumed_seconds']);
        $this->assertNoEconomicSideEffects();
    }

    public function test_adjust_and_negative_available_forbidden(): void
    {
        $this->seedCredited(3600);
        $this->hourBank->adjust($this->employee, $this->admin, 1800, 'Ajuste positivo auditado');
        $this->assertSame(5400, $this->hourBank->balanceFor($this->company->id, $this->employee->id)['available_seconds']);

        try {
            $this->hourBank->adjust($this->employee, $this->admin, -10000, 'Ajuste imposible');
            $this->fail('Expected negative balance validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('balance', $e->errors());
        }
    }

    public function test_stale_lock_concurrency_and_immutability(): void
    {
        $this->seedCredited(2 * 3600);
        $account = $this->hourBank->ensureAccount($this->company->id, $this->employee->id);
        $lock = (int) $account->lock_version;

        $this->hourBank->reserve($this->employee, $this->admin, 3600, 'Con lock', null, null, 'idem-lock', $lock);

        try {
            $this->hourBank->reserve($this->employee, $this->admin, 600, 'Lock viejo', null, null, 'idem-stale', $lock);
            $this->fail('Expected stale lock 409');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $movement = WorkforceHourBankMovement::query()->first();
        $this->expectException(\RuntimeException::class);
        $movement->reason = 'mutación ilegal';
        $movement->save();
    }

    public function test_company_isolation_and_permissions_ui(): void
    {
        $this->seedCredited(2 * 3600, [$this->store->id, $this->store2->id]);

        $index = $this->actingAs($this->admin)
            ->get(route('workforce.hour-bank.index'))
            ->assertOk()
            ->assertSee('Bolsa de horas')
            ->assertSee('Ana Bolsa')
            ->assertSee('Horas disponibles')
            ->assertSee('Compensación programada')
            ->assertDontSee('Pendientes de revisar')
            ->assertDontSee('Pagadas');
        $this->assertStringNotContainsString('>Horas extras<', $index->getContent());

        $this->actingAs($this->admin)
            ->get(route('workforce.hour-bank.show', $this->employee))
            ->assertOk()
            ->assertSee('Historial de operaciones')
            ->assertSee('Reservas')
            ->assertSee('Acumuladas')
            ->assertSee('Compensadas')
            ->assertDontSee('Pagadas');

        // storeOnly no tiene acceso a store2 del empleado multi-tienda en show (intersect OK - has store1)
        $this->actingAs($this->storeOnly)
            ->get(route('workforce.hour-bank.show', $this->employee))
            ->assertOk();

        $foreign = Employee::create([
            'company_id' => $this->companyB->id,
            'full_name' => 'Extranjera',
            'hours' => 40,
        ]);
        $foreign->stores()->attach([$this->storeB->id]);
        session(['company_id' => $this->company->id]);

        $this->actingAs($this->admin)
            ->get(route('workforce.hour-bank.show', $foreign))
            ->assertNotFound();
    }

    public function test_credit_allowed_after_period_close_by_default(): void
    {
        $decision = $this->classifiedDecision(3600);
        $period = WorkforceLaborPeriod::query()->find($decision->labor_period_id);
        $period->status = 'closed';
        $period->closed_at = now();
        $period->closed_by = $this->admin->id;
        $period->save();

        $movement = $this->hourBank->creditFromDecision(
            $decision->fresh(),
            $this->admin,
            3600,
            'Acreditación post-cierre de autorización válida',
        );
        $this->assertSame(3600, (int) $movement->seconds);
        $this->assertTrue(
            WorkforceAuditLog::query()->where('action', 'hour_bank.credit')->exists()
        );
    }

    public function test_authorization_alone_does_not_create_bank_balance(): void
    {
        $this->makeAuthorizedDecision(6 * 3600, [$this->store->id]);
        $balance = $this->hourBank->balanceFor($this->company->id, $this->employee->id);
        $this->assertSame(0, $balance['available_seconds']);
        $this->assertSame(0, $balance['credited_seconds']);
        $this->assertSame(0, WorkforceHourBankMovement::query()->count());
    }

    private function classifiedAs(string $classification, int $authorizedSeconds): WorkforceAdditionalHourDecision
    {
        $decision = $this->makeAuthorizedDecision($authorizedSeconds, [$this->store->id]);
        $this->classification->classify(
            $decision,
            $this->admin,
            $classification,
            true,
            'Clasificación '.$classification,
        );

        return $decision->fresh();
    }

    private function classifiedDecision(int $authorizedSeconds, array $storeIds = []): WorkforceAdditionalHourDecision
    {
        $decision = $this->makeAuthorizedDecision($authorizedSeconds, $storeIds ?: [$this->store->id]);
        $this->classification->classify(
            $decision,
            $this->admin,
            AdditionalHourClassification::IRREGULAR_DISTRIBUTION,
            true,
            'Clasificación de prueba',
        );

        return $decision->fresh();
    }

    private function seedCredited(int $seconds, array $storeIds = []): WorkforceAdditionalHourDecision
    {
        $decision = $this->classifiedDecision($seconds, $storeIds);
        $this->hourBank->creditFromDecision($decision, $this->admin, $seconds, 'Crédito seed');

        return $decision->fresh();
    }

    private function makeAuthorizedDecision(int $authorizedSeconds, array $storeIds): WorkforceAdditionalHourDecision
    {
        $period = WorkforceLaborPeriod::query()->firstOrCreate(
            [
                'company_id' => $this->company->id,
                'period_type' => 'calendar_month',
                'period_key' => '2026-11',
            ],
            [
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-11-30',
                'status' => 'open',
                'closure_version' => 0,
            ]
        );

        $case = WorkforceAdditionalHourCase::query()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'labor_period_id' => $period->id,
            'period_type' => 'calendar_month',
            'period_key' => '2026-11',
            'status' => AdditionalHourCaseStatus::AUTHORIZED,
            'lock_version' => 1,
            'authorized_seconds' => $authorizedSeconds,
            'candidate_seconds' => $authorizedSeconds,
            'diff_seconds' => $authorizedSeconds,
            'store_ids' => $storeIds,
            'detected_at' => now(),
            'decided_at' => now(),
        ]);

        $proposal = WorkforceAdditionalHourProposal::query()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'case_id' => $case->id,
            'labor_period_id' => $period->id,
            'period_type' => 'calendar_month',
            'period_key' => '2026-11',
            'proposal_version' => 1,
            'is_current' => true,
            'contractual_seconds' => 160 * 3600,
            'computable_seconds' => 166 * 3600,
            'candidate_seconds' => $authorizedSeconds,
            'diff_seconds' => $authorizedSeconds,
            'status' => AdditionalHourCaseStatus::AUTHORIZED,
            'classification' => AdditionalHourClassification::PENDING,
            'source_fingerprint' => hash('sha256', 'test-'.$authorizedSeconds.'-'.uniqid()),
            'store_ids' => $storeIds,
            'attribution_reliable' => true,
            'detected_at' => now(),
        ]);

        $decision = WorkforceAdditionalHourDecision::query()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'case_id' => $case->id,
            'proposal_id' => $proposal->id,
            'labor_period_id' => $period->id,
            'decision_type' => AdditionalHourDecisionType::AUTHORIZE,
            'resulting_status' => AdditionalHourCaseStatus::AUTHORIZED,
            'proposed_seconds' => $authorizedSeconds,
            'authorized_seconds' => $authorizedSeconds,
            'classification' => AdditionalHourClassification::PENDING,
            'reason' => 'Autorización de prueba 4.5.1',
            'decided_by' => $this->admin->id,
            'decided_at' => now(),
            'case_lock_version' => 1,
            'proposal_version' => 1,
            'source_fingerprint' => $proposal->source_fingerprint,
            'snapshot' => [
                'store_ids' => $storeIds,
                'candidate_seconds' => $authorizedSeconds,
            ],
        ]);

        $case->current_proposal_id = $proposal->id;
        $case->current_decision_id = $decision->id;
        $case->save();

        return $decision;
    }

    private function assertNoEconomicSideEffects(): void
    {
        $this->assertSame(0, DB::table('overtime_records')->count());
        $this->assertSame(0, DB::table('expenses')->count());
        $this->assertSame(0, DB::table('payrolls')->count());
    }
}
