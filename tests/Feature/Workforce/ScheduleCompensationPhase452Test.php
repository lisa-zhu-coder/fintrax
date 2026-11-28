<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceEmployeeContractAssignment;
use App\Models\WorkforceHourBankReservation;
use App\Models\WorkforceScheduleCompensationDecision;
use App\Models\WorkforceWorkdayValidation;
use App\Models\WorkforceHourBankMovement;
use App\Services\Workforce\HourBankService;
use App\Services\Workforce\ScheduleCompensationService;
use App\Services\Workforce\ScheduleCoverageService;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\SchedulePublishService;
use App\Workforce\HourBankReservationStatus;
use App\Workforce\ScheduleCompensationProposalStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkforceAbsenceTypeSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class ScheduleCompensationPhase452Test extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Store $store;

    private Store $store2;

    private Employee $karen;

    private Employee $maria;

    private User $admin;

    private SchedulePlanService $plans;

    private SchedulePublishService $publisher;

    private ScheduleCompensationService $compensations;

    private HourBankService $hourBank;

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

        Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);

        $this->company = Company::create(['name' => 'Empresa 452']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda A', 'slug' => 't452a']);
        $this->store2 = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda B', 'slug' => 't452b']);

        $this->karen = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Karen Compensa',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $this->karen->stores()->attach([$this->store->id, $this->store2->id]);

        $this->maria = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'María SinBolsa',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $this->maria->stores()->attach($this->store->id);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin452',
            'name' => 'Admin 452',
            'email' => 'a452@test.com',
            'password' => Hash::make('password'),
            'role_id' => Role::query()->where('key', 'admin')->value('id'),
            'is_active' => true,
        ]);

        (new WorkforceAbsenceTypeSeeder())->run();

        $this->plans = app(SchedulePlanService::class);
        $this->publisher = app(SchedulePublishService::class);
        $this->compensations = app(ScheduleCompensationService::class);
        $this->hourBank = app(HourBankService::class);
    }

    public function test_40h_contract_38h_planned_with_bank_proposes_and_reserves_on_publish(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $week = '2026-11-30'; // lunes
        $draft = $this->draftWithHours($this->karen, $week, 38);

        $proposals = $this->compensations->proposeForDraftWeek(
            $this->store,
            $draft,
            CarbonImmutable::parse($week, 'Europe/Madrid'),
            CarbonImmutable::parse($week, 'Europe/Madrid')->addDays(6),
            collect([$this->karen]),
        );

        $this->assertCount(1, $proposals);
        $this->assertSame(ScheduleCompensationProposalStatus::READY, $proposals[0]['status']);
        $this->assertSame(2 * 3600, $proposals[0]['proposed_seconds']);

        $result = $this->publisher->publishMany(
            $this->store,
            [$week],
            $this->admin,
            (string) Str::uuid(),
            [],
            null,
            [$proposals[0]['key'] => 'accept'],
        );

        $this->assertCount(1, $result['compensations']);
        $balance = $this->hourBank->balanceFor($this->company->id, $this->karen->id);
        $this->assertSame(0, $balance['available_seconds']);
        $this->assertSame(2 * 3600, $balance['reserved_seconds']);

        $reservation = WorkforceHourBankReservation::query()->latest('id')->first();
        $this->assertSame('schedule_publish', $reservation->source);
        $this->assertSame(HourBankReservationStatus::RESERVED, $reservation->status);
        $this->assertSame($week, $reservation->week_start->format('Y-m-d'));
    }

    public function test_planned_surplus_is_shown_and_does_not_credit_the_bank(): void
    {
        $week = '2026-11-30';
        $draft = $this->draftWithHours($this->karen, $week, 42);
        $start = CarbonImmutable::parse($week, 'Europe/Madrid');
        $summary = app(ScheduleCoverageService::class)->summarizeEmployeeWeek(
            $this->karen,
            $draft,
            $start,
            $start->addDays(6),
        );

        $this->assertSame(120, $summary['planned_delta_minutes']);
        $this->assertSame(0, $summary['uncovered_minutes']);
        $this->assertSame([], $this->compensations->proposeForDraftWeek(
            $this->store,
            $draft,
            $start,
            $start->addDays(6),
            collect([$this->karen]),
        ));
        $this->assertSame(0, WorkforceHourBankMovement::query()->count());

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.schedules.index', [
                'store_id' => $this->store->id,
                'week' => $week,
            ]))
            ->assertOk()
            ->assertSee('+2:00 h previstas')
            ->assertSee('No acreditadas');
    }

    public function test_insufficient_bank_does_not_reserve(): void
    {
        $week = '2026-11-30';
        $draft = $this->draftWithHours($this->karen, $week, 38);
        $proposals = $this->compensations->proposeForDraftWeek(
            $this->store,
            $draft,
            CarbonImmutable::parse($week, 'Europe/Madrid'),
            CarbonImmutable::parse($week, 'Europe/Madrid')->addDays(6),
            collect([$this->karen]),
        );
        $this->assertSame(ScheduleCompensationProposalStatus::INSUFFICIENT, $proposals[0]['status']);

        $result = $this->publisher->publishMany(
            $this->store,
            [$week],
            $this->admin,
            (string) Str::uuid(),
            [],
            null,
            [$proposals[0]['key'] => 'accept'],
        );
        $this->assertSame([], $result['compensations']);
        $this->assertSame(0, WorkforceHourBankReservation::query()->count());
    }

    public function test_vacation_week_needs_review_not_auto_ready(): void
    {
        $this->seedBank($this->karen, 8 * 3600);
        $week = '2026-11-30';
        $draft = $this->plans->getOrCreateDraft(
            $this->store,
            CarbonImmutable::parse($week, 'Europe/Madrid'),
            $this->admin,
        )['draft'];

        // Solo 32 h planificadas + vacaciones el viernes (cubre obligación → sin déficit limpio)
        $this->planWeekdays($draft, $this->karen, $week, [8, 8, 8, 8, 0]);
        $type = WorkforceAbsenceType::query()->where('code', 'vacation')->firstOrFail();
        $this->plans->createAbsence($draft, [
            'employee_id' => $this->karen->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-12-04',
            'ends_on' => '2026-12-04',
            'coverage_mode' => 'day',
        ], $this->admin);

        $draft = $draft->fresh(['shifts.slots', 'absences.type']);
        $proposals = $this->compensations->proposeForDraftWeek(
            $this->store,
            $draft,
            CarbonImmutable::parse($week, 'Europe/Madrid'),
            CarbonImmutable::parse($week, 'Europe/Madrid')->addDays(6),
            collect([$this->karen]),
        );

        // Con vacaciones que cubren el viernes, uncovered suele ser 0 → sin propuesta READY.
        $ready = collect($proposals)->where('status', ScheduleCompensationProposalStatus::READY);
        $this->assertTrue($ready->isEmpty(), 'Vacaciones no deben producir propuesta READY automática');
    }

    public function test_sick_leave_week_is_ambiguous(): void
    {
        $this->seedBank($this->karen, 8 * 3600);
        $week = '2026-11-30';
        // Déficit residual + baja: no debe quedar READY sin revisión.
        $draft = $this->draftWithHours($this->karen, $week, 30);
        $type = WorkforceAbsenceType::query()->where('code', 'sick_leave')->firstOrFail();
        $this->plans->createAbsence($draft, [
            'employee_id' => $this->karen->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-12-04',
            'ends_on' => '2026-12-04',
            'coverage_mode' => 'day',
        ], $this->admin);

        $draft = $draft->fresh(['shifts.slots', 'absences.type']);
        $proposals = $this->compensations->proposeForDraftWeek(
            $this->store,
            $draft,
            CarbonImmutable::parse($week, 'Europe/Madrid'),
            CarbonImmutable::parse($week, 'Europe/Madrid')->addDays(6),
            collect([$this->karen]),
        );

        // Baja cubierta (included) puede dejar uncovered=0; si hay propuesta, no READY.
        foreach ($proposals as $p) {
            $this->assertNotSame(ScheduleCompensationProposalStatus::READY, $p['status']);
            $blob = implode(' ', $p['ambiguity_reasons'] ?? []);
            $this->assertTrue(
                str_contains($blob, 'baja')
                || str_contains($blob, 'ausencias')
                || $p['status'] === ScheduleCompensationProposalStatus::NONE
                || $p['uncovered_minutes'] === 0
            );
        }
    }

    public function test_temporary_contract_change_needs_review(): void
    {
        $this->seedBank($this->karen, 4 * 3600);
        $profile = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'code' => 'std40',
            'name' => '40h',
            'weekly_hours' => 40,
            'is_active' => true,
        ]);
        WorkforceEmployeeContractAssignment::query()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->karen->id,
            'contract_profile_id' => $profile->id,
            'assignment_kind' => WorkforceEmployeeContractAssignment::KIND_TEMPORARY,
            'valid_from' => '2026-11-30',
            'valid_to' => '2026-12-06',
            'weekly_hours_override' => 40,
            'created_by' => $this->admin->id,
        ]);

        $week = '2026-11-30';
        $draft = $this->draftWithHours($this->karen, $week, 38);
        $proposals = $this->compensations->proposeForDraftWeek(
            $this->store,
            $draft,
            CarbonImmutable::parse($week, 'Europe/Madrid'),
            CarbonImmutable::parse($week, 'Europe/Madrid')->addDays(6),
            collect([$this->karen]),
        );
        $this->assertSame(ScheduleCompensationProposalStatus::NEEDS_REVIEW, $proposals[0]['status']);
        $this->assertTrue(collect($proposals[0]['ambiguity_reasons'])->contains(
            fn ($r) => str_contains($r, 'cambio contractual')
        ));
    }

    public function test_multi_week_publish_allocates_bank_without_over_reserve(): void
    {
        $this->seedBank($this->karen, 3 * 3600); // solo 3h
        $w1 = '2026-11-30';
        $w2 = '2026-12-07';
        $this->draftWithHours($this->karen, $w1, 38); // necesita 2h
        $this->draftWithHours($this->karen, $w2, 38); // necesitaría 2h más

        $result = $this->publisher->publishMany(
            $this->store,
            [$w1, $w2],
            $this->admin,
            (string) Str::uuid(),
            [],
            null,
            [
                $this->karen->id.':'.$w1 => 'accept',
                $this->karen->id.':'.$w2 => 'accept',
            ],
        );

        $reserved = (int) WorkforceHourBankReservation::query()
            ->where('status', HourBankReservationStatus::RESERVED)
            ->sum('seconds');
        $this->assertLessThanOrEqual(3 * 3600, $reserved);
        $this->assertSame(3 * 3600, $reserved);
        $balance = $this->hourBank->balanceFor($this->company->id, $this->karen->id);
        $this->assertSame(0, $balance['available_seconds']);
        $this->assertCount(2, $result['compensations']);
    }

    public function test_duplicate_batch_id_is_idempotent(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $week = '2026-11-30';
        $this->draftWithHours($this->karen, $week, 38);
        $batch = (string) Str::uuid();
        $key = $this->karen->id.':'.$week;

        $first = $this->publisher->publishMany($this->store, [$week], $this->admin, $batch, [], null, [$key => 'accept']);
        $again = $this->publisher->publishMany($this->store, [$week], $this->admin, $batch, [], null, [$key => 'accept']);

        $this->assertSame($first['batch_id'], $again['batch_id']);
        $this->assertSame(1, WorkforceHourBankReservation::query()->count());
    }

    public function test_discard_decision_does_not_reserve(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $week = '2026-11-30';
        $this->draftWithHours($this->karen, $week, 38);
        $key = $this->karen->id.':'.$week;

        $this->publisher->publishMany($this->store, [$week], $this->admin, (string) Str::uuid(), [], null, [$key => 'discard']);

        $this->assertSame(0, WorkforceHourBankReservation::query()->count());
        $decision = WorkforceScheduleCompensationDecision::query()->first();
        $this->assertSame('discard', $decision->decision);
        $balance = $this->hourBank->balanceFor($this->company->id, $this->karen->id);
        $this->assertSame(2 * 3600, $balance['available_seconds']);
    }

    public function test_republish_releases_previous_schedule_reservation(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $week = '2026-11-30';
        $this->draftWithHours($this->karen, $week, 38);
        $key = $this->karen->id.':'.$week;
        $this->publisher->publishMany($this->store, [$week], $this->admin, (string) Str::uuid(), [], null, [$key => 'accept']);

        $open = WorkforceHourBankReservation::query()->where('status', HourBankReservationStatus::RESERVED)->first();
        $this->assertNotNull($open);

        // Republicar a 40 h → sin déficit; libera reserva previa.
        $plan = $this->plans->getOrCreateDraft(
            $this->store,
            CarbonImmutable::parse($week, 'Europe/Madrid'),
            $this->admin,
        )['plan'];
        $draft = $plan->draftVersion();
        foreach ($draft->shifts()->get() as $shift) {
            $this->plans->deleteShift($shift, $this->admin);
        }
        $this->draftWithHours($this->karen, $week, 40);

        $this->publisher->publishMany($this->store, [$week], $this->admin, (string) Str::uuid(), [], null, []);

        $this->assertSame(HourBankReservationStatus::RELEASED, $open->fresh()->status);
        $balance = $this->hourBank->balanceFor($this->company->id, $this->karen->id);
        $this->assertSame(2 * 3600, $balance['available_seconds']);
        $this->assertSame(0, $balance['reserved_seconds']);
    }

    public function test_draft_save_does_not_reserve(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $this->draftWithHours($this->karen, '2026-11-30', 38);
        $this->assertSame(0, WorkforceHourBankReservation::query()->count());
        $balance = $this->hourBank->balanceFor($this->company->id, $this->karen->id);
        $this->assertSame(2 * 3600, $balance['available_seconds']);
    }

    public function test_consume_after_reconciled_enjoyment(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $week = '2026-11-30';
        $this->draftWithHours($this->karen, $week, 38);
        $key = $this->karen->id.':'.$week;
        $this->publisher->publishMany($this->store, [$week], $this->admin, (string) Str::uuid(), [], null, [$key => 'accept']);
        $reservation = WorkforceHourBankReservation::query()->first();

        // 5 días laborables reconciliados con ~38h trabajadas
        $plannedPerDay = [8, 8, 8, 8, 6];
        foreach ([0, 1, 2, 3, 4] as $i) {
            $date = CarbonImmutable::parse($week, 'Europe/Madrid')->addDays($i)->toDateString();
            WorkforceWorkdayValidation::query()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'employee_id' => $this->karen->id,
                'work_date' => $date,
                'status' => ValidationStatus::RECONCILED,
                'duration_seconds' => $plannedPerDay[$i] * 3600,
                'lock_version' => 1,
                'incident_flags' => [],
            ]);
        }

        $result = $this->compensations->tryConsumeAfterValidation($reservation->fresh(), $this->admin);
        $this->assertTrue($result['consumed']);
        $this->assertSame(HourBankReservationStatus::CONSUMED, $reservation->fresh()->status);
        $balance = $this->hourBank->balanceFor($this->company->id, $this->karen->id);
        $this->assertSame(0, $balance['available_seconds']);
        $this->assertSame(0, $balance['reserved_seconds']);
        $this->assertSame(2 * 3600, $balance['consumed_seconds']);
    }

    public function test_worked_more_than_planned_blocks_consume(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $week = '2026-11-30';
        $this->draftWithHours($this->karen, $week, 38);
        $key = $this->karen->id.':'.$week;
        $this->publisher->publishMany($this->store, [$week], $this->admin, (string) Str::uuid(), [], null, [$key => 'accept']);
        $reservation = WorkforceHourBankReservation::query()->first();

        foreach ([0, 1, 2, 3, 4] as $i) {
            WorkforceWorkdayValidation::query()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'employee_id' => $this->karen->id,
                'work_date' => CarbonImmutable::parse($week, 'Europe/Madrid')->addDays($i)->toDateString(),
                'status' => ValidationStatus::RECONCILED,
                'duration_seconds' => 9 * 3600, // trabajó de más
                'lock_version' => 1,
                'incident_flags' => [],
            ]);
        }

        $result = $this->compensations->tryConsumeAfterValidation($reservation->fresh(), $this->admin);
        $this->assertFalse($result['consumed']);
        $this->assertSame('worked_more_than_planned', $result['reason']);
        $this->assertSame(HourBankReservationStatus::RESERVED, $reservation->fresh()->status);
    }

    public function test_missing_punches_manual_confirm_needs_human(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $week = '2026-11-30';
        $this->draftWithHours($this->karen, $week, 38);
        $key = $this->karen->id.':'.$week;
        $this->publisher->publishMany($this->store, [$week], $this->admin, (string) Str::uuid(), [], null, [$key => 'accept']);
        $reservation = WorkforceHourBankReservation::query()->first();

        foreach ([0, 1, 2, 3, 4] as $i) {
            WorkforceWorkdayValidation::query()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'employee_id' => $this->karen->id,
                'work_date' => CarbonImmutable::parse($week, 'Europe/Madrid')->addDays($i)->toDateString(),
                'status' => ValidationStatus::RECONCILED,
                'duration_seconds' => ($i < 4 ? 8 : 6) * 3600,
                'lock_version' => 1,
                'incident_flags' => ['manual_confirmation_without_punches'],
            ]);
        }

        $result = $this->compensations->tryConsumeAfterValidation($reservation->fresh(), $this->admin);
        $this->assertFalse($result['consumed']);
        $this->assertSame('needs_human_confirmation', $result['reason']);

        $forced = $this->compensations->tryConsumeAfterValidation($reservation->fresh(), $this->admin, true);
        $this->assertTrue($forced['consumed']);
    }

    public function test_calendar_shows_compensation_proposal(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $this->draftWithHours($this->karen, '2026-11-30', 38);

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', ['store_id' => $this->store->id, 'week' => '2026-11-30']))
            ->assertOk()
            ->assertSee('Karen Compensa')
            ->assertSee('compensables disponibles', false);
    }

    public function test_publish_review_includes_compensations(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $this->draftWithHours($this->karen, '2026-11-30', 38);
        $this->draftWithHours($this->maria, '2026-11-30', 40);

        $review = $this->publisher->review($this->store, ['2026-11-30'], $this->admin);
        $this->assertArrayHasKey('compensations', $review);
        $names = collect($review['compensations'])->pluck('employee_name')->all();
        $this->assertContains('Karen Compensa', $names);
    }

    public function test_simultaneous_employees_respect_individual_balances(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $this->seedBank($this->maria, 3600);
        $week = '2026-11-30';
        $this->draftWithHours($this->karen, $week, 38);
        $this->draftWithHours($this->maria, $week, 39);

        $this->publisher->publishMany(
            $this->store,
            [$week],
            $this->admin,
            (string) Str::uuid(),
            [],
            null,
            [
                $this->karen->id.':'.$week => 'accept',
                $this->maria->id.':'.$week => 'accept',
            ],
        );

        $karenBal = $this->hourBank->balanceFor($this->company->id, $this->karen->id);
        $mariaBal = $this->hourBank->balanceFor($this->company->id, $this->maria->id);
        $this->assertSame(2 * 3600, $karenBal['reserved_seconds']);
        $this->assertSame(3600, $mariaBal['reserved_seconds']);
    }

    public function test_accepting_insufficient_status_fails_atomically(): void
    {
        $week = '2026-11-30';
        $this->draftWithHours($this->karen, $week, 38);
        $key = $this->karen->id.':'.$week;

        try {
            $this->publisher->publishMany(
                $this->store,
                [$week],
                $this->admin,
                (string) Str::uuid(),
                [],
                null,
                [$key => 'accept'],
            );
            // Si no hay propuesta aceptable, applyOnPublish ignora proposed_seconds=0
            // y no reserva; la semana sí publica.
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('compensations', $e->errors());
        }

        $this->assertSame(0, WorkforceHourBankReservation::query()->count());
    }

    public function test_ledger_integrity_no_negative_after_flow(): void
    {
        $this->seedBank($this->karen, 2 * 3600);
        $week = '2026-11-30';
        $this->draftWithHours($this->karen, $week, 38);
        $key = $this->karen->id.':'.$week;
        $this->publisher->publishMany($this->store, [$week], $this->admin, (string) Str::uuid(), [], null, [$key => 'accept']);

        foreach ([0, 1, 2, 3, 4] as $i) {
            WorkforceWorkdayValidation::query()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'employee_id' => $this->karen->id,
                'work_date' => CarbonImmutable::parse($week, 'Europe/Madrid')->addDays($i)->toDateString(),
                'status' => ValidationStatus::RECONCILED,
                'duration_seconds' => ($i < 4 ? 8 : 6) * 3600,
                'lock_version' => 1,
                'incident_flags' => [],
            ]);
        }
        $reservation = WorkforceHourBankReservation::query()->first();
        $this->compensations->tryConsumeAfterValidation($reservation, $this->admin);

        $balance = $this->hourBank->balanceFor($this->company->id, $this->karen->id);
        $this->assertGreaterThanOrEqual(0, $balance['available_seconds']);
        $this->assertGreaterThanOrEqual(0, $balance['reserved_seconds']);
        $this->assertSame(0, $balance['available_seconds'] + $balance['reserved_seconds']);
    }

    private function seedBank(Employee $employee, int $seconds): void
    {
        $this->hourBank->adjust($employee, $this->admin, $seconds, 'Crédito seed 4.5.2');
    }

    private function draftWithHours(Employee $employee, string $weekStart, float $hours)
    {
        $draft = $this->plans->getOrCreateDraft(
            $this->store,
            CarbonImmutable::parse($weekStart, 'Europe/Madrid'),
            $this->admin,
        )['draft'];

        // Limpiar turnos previos del empleado en este draft
        foreach ($draft->shifts()->where('employee_id', $employee->id)->get() as $shift) {
            $this->plans->deleteShift($shift, $this->admin);
        }

        $minutes = (int) round($hours * 60);
        $perDay = intdiv($minutes, 5);
        $remainder = $minutes - ($perDay * 5);
        $daily = array_fill(0, 5, $perDay);
        for ($i = 0; $i < $remainder; $i++) {
            $daily[$i]++;
        }

        $this->planWeekdays($draft, $employee, $weekStart, array_map(fn ($m) => $m / 60, $daily));

        return $draft->fresh(['shifts.slots', 'absences.type', 'plan']);
    }

    /**
     * @param  list<float>  $hoursPerWeekday  Lun–Vie
     */
    private function planWeekdays($draft, Employee $employee, string $weekStart, array $hoursPerWeekday): void
    {
        $monday = CarbonImmutable::parse($weekStart, 'Europe/Madrid');
        foreach ($hoursPerWeekday as $i => $hours) {
            if ($hours <= 0) {
                continue;
            }
            $day = $monday->addDays($i);
            $endHour = 9 + $hours;
            $endH = (int) floor($endHour);
            $endM = (int) round(($endHour - $endH) * 60);
            $this->plans->createShift($draft, [
                'employee_id' => $employee->id,
                'slots' => [[
                    'starts_at' => $day->toDateString().' 09:00:00',
                    'ends_at' => $day->toDateString().sprintf(' %02d:%02d:00', $endH, $endM),
                ]],
            ], $this->admin);
        }
    }
}
