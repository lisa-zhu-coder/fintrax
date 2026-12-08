<?php

namespace Tests\Feature\Portal;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceHourBankAccount;
use App\Models\WorkforceHourBankMovement;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Workforce\CorrectionAction;
use App\Workforce\CorrectionStatus;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\HourBankDirection;
use App\Workforce\HourBankMovementType;
use App\Workforce\MonthlyLaborBalanceStatus;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class PortalHoursTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $otherCompany;

    private Store $store;

    private Employee $employee;

    private Employee $coworker;

    private User $user;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'http://localhost',
            'app.timezone' => 'Europe/Madrid',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        \Illuminate\Support\Facades\URL::forceRootUrl('http://localhost');
        date_default_timezone_set('Europe/Madrid');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->createWorkforceSchema();
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false);
        });
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-18 12:00:00', 'Europe/Madrid'));

        $this->company = Company::create(['name' => 'Empresa A']);
        $this->otherCompany = Company::create(['name' => 'Empresa B']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Luz del Tajo', 'slug' => 'luz']);
        $portal = Role::create(['key' => 'portal_employee', 'name' => 'Portal', 'level' => 5, 'permissions' => []]);
        $adminRole = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 1, 'permissions' => []]);
        $this->user = User::create([
            'company_id' => $this->company->id,
            'username' => 'ana.portal',
            'name' => 'Ana Portal',
            'email' => 'ana@ejemplo.test',
            'password' => 'clave-segura-1',
            'role_id' => $portal->id,
            'is_active' => true,
        ]);
        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin.portal',
            'name' => 'Admin Portal',
            'email' => 'admin@ejemplo.test',
            'password' => 'clave-segura-1',
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Portal',
            'user_id' => $this->user->id,
        ]);
        $this->coworker = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Nuria Compañera',
            'dni' => '12345678Z',
            'gross_salary' => 4321,
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_month_shows_validated_pending_breaks_night_and_segments_without_inventing_totals(): void
    {
        $validated = $this->workday('2026-11-16 09:00:00', '2026-11-16 17:00:00', [
            [PunchType::CLOCK_IN, '2026-11-16 09:00:00'],
            [PunchType::CLOCK_OUT, '2026-11-16 17:00:00'],
        ]);
        $out = $validated->punchEvents()->where('type', PunchType::CLOCK_OUT)->first();
        WorkforcePunchCorrection::create([
            'company_id' => $this->company->id,
            'workday_id' => $validated->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'punch_event_id' => $out->id,
            'original_type' => PunchType::CLOCK_OUT,
            'corrected_type' => PunchType::CLOCK_OUT,
            'corrected_origin_recorded_at' => CarbonImmutable::parse('2026-11-16 16:45:00', 'Europe/Madrid'),
            'action' => CorrectionAction::AMEND,
            'status' => CorrectionStatus::APPROVED,
            'reason' => 'nota interna de la encargada',
        ]);
        $this->validation($validated, '2026-11-16', ValidationStatus::RECONCILED, 8 * 3600, 'observación interna de validación');
        $this->daily($validated, '2026-11-16', DailyLaborResultStatus::READY, 8 * 3600, true);

        $pending = $this->workday('2026-11-17 10:00:00', '2026-11-17 14:00:00', [
            [PunchType::CLOCK_IN, '2026-11-17 10:00:00'],
            [PunchType::CLOCK_OUT, '2026-11-17 14:00:00'],
        ]);
        $this->validation($pending, '2026-11-17', ValidationStatus::PENDING, null, null);
        $this->daily($pending, '2026-11-17', DailyLaborResultStatus::PROVISIONAL, 4 * 3600, false);

        $broken = $this->workday('2026-11-18 09:00:00', '2026-11-18 17:00:00', [
            [PunchType::CLOCK_IN, '2026-11-18 09:00:00'],
            [PunchType::BREAK_START, '2026-11-18 13:00:00'],
            [PunchType::BREAK_END, '2026-11-18 13:30:00'],
            [PunchType::CLOCK_OUT, '2026-11-18 17:00:00'],
        ]);
        $this->validation($broken, '2026-11-18', ValidationStatus::WITH_INCIDENT, null, 'motivo médico reservado');
        $this->daily($broken, '2026-11-18', DailyLaborResultStatus::NEEDS_REVIEW, (6 * 3600) + (30 * 60), false);

        $this->workday('2026-11-19 08:00:00', '2026-11-19 12:00:00', [
            [PunchType::CLOCK_IN, '2026-11-19 08:00:00'],
            [PunchType::CLOCK_OUT, '2026-11-19 12:00:00'],
        ]);
        $this->workday('2026-11-19 16:00:00', '2026-11-19 20:00:00', [
            [PunchType::CLOCK_IN, '2026-11-19 16:00:00'],
            [PunchType::CLOCK_OUT, '2026-11-19 20:00:00'],
        ]);

        $night = $this->workday('2026-11-30 22:10:00', '2026-12-01 06:20:00', [
            [PunchType::CLOCK_IN, '2026-11-30 22:10:00'],
            [PunchType::CLOCK_OUT, '2026-12-01 06:20:00'],
        ]);
        $this->daily($night, '2026-11-30', DailyLaborResultStatus::READY, 8 * 3600, false);

        $this->balance(MonthlyLaborBalanceStatus::CLOSED, 8 * 3600, 8 * 3600, 40 * 3600);
        $this->draftShift();

        $page = $this->actingAs($this->user)->get(route('portal.horas', ['mes' => '2026-11']));

        $page->assertOk()
            ->assertSee('Mis horas')
            ->assertSee('noviembre 2026')
            ->assertSee('Cierre definitivo')
            ->assertSee('8:00')
            ->assertSee('Validadas 8:00')
            ->assertSee('40:00')
            ->assertSee('Turnos publicados')
            ->assertSee('16:45')
            ->assertSee('Conciliada')
            ->assertSee('Corregida')
            ->assertSee('10:00–14:00')
            ->assertSee('Pendiente')
            ->assertSee('Provisional')
            ->assertSee('4:00')
            ->assertSee('13:00–13:30')
            ->assertSee('Con incidencia')
            ->assertSee('6:30')
            ->assertSee('08:00–12:00')
            ->assertSee('16:00–20:00')
            ->assertSee('22:10–06:20')
            ->assertSee('+1 día')
            ->assertSee('Seleccionar período')
            ->assertSee('<dialog', false)
            ->assertSee('#period-sheet:not([open])', false)
            ->assertSee('data-month="11"', false)
            ->assertSee('data-year="2026"', false)
            ->assertSee('Aceptar')
            ->assertDontSee('Ver mes')
            ->assertDontSee('Mes anterior')
            ->assertDontSee('08:05')
            ->assertDontSee('7:30')
            ->assertDontSee('nota interna de la encargada')
            ->assertDontSee('observación interna de validación')
            ->assertDontSee('motivo médico reservado')
            ->assertDontSee('Nuria Compañera')
            ->assertDontSee('12345678Z')
            ->assertDontSee('method="POST"', false);

        $this->actingAs($this->user)
            ->get(route('portal.horas.show', $broken))
            ->assertOk()
            ->assertSee('6:30')
            ->assertSee('13:00–13:30')
            ->assertSee('Con incidencia')
            ->assertSee('provisional')
            ->assertDontSee('7:30')
            ->assertDontSee('motivo médico reservado');

        $this->actingAs($this->user)
            ->get(route('portal.horas.show', $validated))
            ->assertOk()
            ->assertSee('16:45')
            ->assertSee('Conciliada')
            ->assertSee('Corregida')
            ->assertDontSee('Provisional')
            ->assertDontSee('nota interna de la encargada');

        $this->actingAs($this->user)
            ->get(route('portal.horas', ['mes' => '2026-12']))
            ->assertOk()
            ->assertSee('diciembre 2026')
            ->assertSee('enero')
            ->assertSee('2027')
            ->assertDontSee('22:10');
    }

    public function test_navigation_crosses_years_and_empty_month_does_not_invent_hours(): void
    {
        $this->actingAs($this->user)
            ->get(route('portal.horas', ['mes' => '2026-01']))
            ->assertOk()
            ->assertSee('enero 2026')
            ->assertSee('2025')
            ->assertSee('diciembre')
            ->assertSee('Sin cálculo')
            ->assertSee('Sin turnos')
            ->assertSee('Sin jornadas este mes')
            ->assertSee('Todavía no hay una bolsa de horas.')
            ->assertDontSee('0:00');

        $this->actingAs($this->user)
            ->get(route('portal.horas', ['y' => '2028', 'm' => '2']))
            ->assertOk()
            ->assertSee('febrero 2028');
    }

    public function test_outdated_balance_uses_published_shifts_across_stores_breaks_and_midnight(): void
    {
        $this->balance(MonthlyLaborBalanceStatus::OUTDATED, 0, 0, 0);
        $week = WorkforceSchedulePlan::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'period_start' => '2026-11-16',
            'period_end' => '2026-11-22',
            'timezone' => 'Europe/Madrid',
        ]);
        $published = WorkforceSchedulePlanVersion::create([
            'plan_id' => $week->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => '2026-11-15 09:00:00',
        ]);
        $this->shift($published, [['2026-11-18 09:00:00', '2026-11-18 17:00:00']], 30, null);
        $draft = WorkforceSchedulePlanVersion::create([
            'plan_id' => $week->id,
            'status' => 'draft',
            'version' => 2,
        ]);
        $this->shift($draft, [['2026-11-18 08:05:00', '2026-11-18 17:05:00']], 0, 'borrador secreto');

        $other = Store::create(['company_id' => $this->company->id, 'name' => 'Segundo local', 'slug' => 'segundo']);
        $nightPlan = WorkforceSchedulePlan::create([
            'company_id' => $this->company->id,
            'store_id' => $other->id,
            'period_start' => '2026-11-30',
            'period_end' => '2026-12-06',
            'timezone' => 'Europe/Madrid',
        ]);
        $nightPublished = WorkforceSchedulePlanVersion::create([
            'plan_id' => $nightPlan->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => '2026-11-29 09:00:00',
        ]);
        $this->shift($nightPublished, [['2026-11-30 22:00:00', '2026-12-01 06:00:00']], 0, null, $other);

        $this->actingAs($this->user)
            ->get(route('portal.horas', ['mes' => '2026-11']))
            ->assertOk()
            ->assertSee('15:30')
            ->assertSee('El balance del mes está desactualizado.')
            ->assertDontSee('08:05')
            ->assertDontSee('borrador secreto');

        $this->actingAs($this->user)
            ->get(route('portal.horas', ['mes' => '2026-12']))
            ->assertOk()
            ->assertSee('Sin turnos')
            ->assertDontSee('15:30');
    }

    public function test_session_company_does_not_open_another_companys_balance_or_bank(): void
    {
        $this->ledger($this->employee, 36300, 0, 0, 0);
        $this->balance(MonthlyLaborBalanceStatus::PROVISIONAL, 0, 0, 0);
        session(['company_id' => $this->otherCompany->id]);

        $bank = app(\App\Services\Workforce\HourBankService::class)
            ->balanceFor((int) $this->company->id, (int) $this->employee->id);
        $current = app(\App\Services\Workforce\MonthlyLaborBalanceService::class)
            ->currentFor((int) $this->company->id, (int) $this->employee->id, '2026-11');

        $this->assertSame(0, $bank['available_seconds']);
        $this->assertNull($current);

        $this->actingAs($this->user)
            ->withSession(['company_id' => $this->otherCompany->id])
            ->get(route('portal.horas', ['mes' => '2026-11']))
            ->assertOk()
            ->assertSee('10:05')
            ->assertDontSee('Nuria Compañera');
    }

    public function test_planned_hours_come_from_published_shifts_when_there_is_no_balance(): void
    {
        $plan = WorkforceSchedulePlan::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'period_start' => '2026-11-16',
            'period_end' => '2026-11-22',
            'timezone' => 'Europe/Madrid',
        ]);
        $published = WorkforceSchedulePlanVersion::create([
            'plan_id' => $plan->id,
            'status' => 'published',
            'version' => 2,
            'published_at' => '2026-11-15 09:00:00',
        ]);
        $this->shift($published, [['2026-11-18 11:11:00', '2026-11-18 15:11:00']], 0, null);
        $draft = WorkforceSchedulePlanVersion::create([
            'plan_id' => $plan->id,
            'status' => 'draft',
            'version' => 3,
        ]);
        $this->shift($draft, [['2026-11-18 08:05:00', '2026-11-18 17:05:00']], 0, 'borrador secreto');
        $rest = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'weekly_rest',
            'name' => 'Descanso semanal',
        ]);
        WorkforceScheduleAbsence::create([
            'plan_version_id' => $published->id,
            'employee_id' => $this->employee->id,
            'absence_type_id' => $rest->id,
            'starts_on' => '2026-11-19',
            'ends_on' => '2026-11-19',
            'notes' => 'nota interna de descanso',
        ]);

        $this->actingAs($this->user)
            ->get(route('portal.horas', ['mes' => '2026-11']))
            ->assertOk()
            ->assertSee('Sin cálculo')
            ->assertSee('4:00')
            ->assertSee('Turnos publicados')
            ->assertDontSee('08:05')
            ->assertDontSee('9:00')
            ->assertDontSee('borrador secreto')
            ->assertDontSee('nota interna de descanso');
    }

    public function test_hour_bank_uses_ledger_and_stays_private_to_the_employee(): void
    {
        $this->ledger($this->employee, 36300, 8400, 11400, 4500);
        $this->ledger($this->coworker, 99 * 3600, 0, 0, 0);

        $page = $this->actingAs($this->user)
            ->get(route('portal.horas', ['mes' => '2026-11', 'employee_id' => $this->coworker->id]));

        $page->assertOk()
            ->assertSee('Bolsa de horas')
            ->assertSee('Disponible')
            ->assertSee('3:20')
            ->assertSee('Reconocidas')
            ->assertSee('10:05')
            ->assertSee('Compensadas')
            ->assertSee('3:10')
            ->assertSee('Pagadas')
            ->assertSee('1:15')
            ->assertSee('Reservadas')
            ->assertSee('2:20')
            ->assertDontSee('99:00')
            ->assertDontSee('Nuria Compañera');

        $foreign = Employee::create([
            'company_id' => $this->otherCompany->id,
            'full_name' => 'Ajena Empresa',
            'user_id' => null,
        ]);
        $foreignStore = Store::create(['company_id' => $this->otherCompany->id, 'name' => 'Otra', 'slug' => 'otra']);
        $foreignDay = WorkforceWorkday::create([
            'company_id' => $this->otherCompany->id,
            'store_id' => $foreignStore->id,
            'employee_id' => $foreign->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => CarbonImmutable::parse('2026-11-18 07:07:00', 'Europe/Madrid'),
            'closed_at' => CarbonImmutable::parse('2026-11-18 08:07:00', 'Europe/Madrid'),
            'timezone' => 'Europe/Madrid',
        ]);

        $coworkerDay = $this->workdayFor($this->coworker, '2026-11-18 18:18:00', '2026-11-18 19:18:00');

        $this->actingAs($this->user)->get(route('portal.horas.show', $coworkerDay))->assertNotFound();
        $this->actingAs($this->user)->get(route('portal.horas.show', $foreignDay))->assertNotFound();
        $this->actingAs($this->user)->post('/mi/horas')->assertStatus(405);
        $this->actingAs($this->user)
            ->get(route('portal.horas'))
            ->assertDontSee('07:07')
            ->assertDontSee('18:18')
            ->assertDontSee('Ajena Empresa');
    }

    public function test_shared_admin_account_reads_only_her_employee_record(): void
    {
        $this->employee->user_id = $this->admin->id;
        $this->employee->save();
        $this->ledger($this->employee, 36300, 8400, 11400, 4500);
        $this->balance(MonthlyLaborBalanceStatus::PROVISIONAL, 5 * 3600, 0, 2 * 3600);

        $this->actingAs($this->admin)
            ->withSession(['company_id' => $this->otherCompany->id])
            ->get(route('portal.horas', ['mes' => '2026-11']))
            ->assertOk()
            ->assertSee('No es un cierre definitivo')
            ->assertSee('5:00')
            ->assertSee('2:00')
            ->assertSee('3:20')
            ->assertSee('localStorage.getItem(\'theme\')', false)
            ->assertDontSee('method="POST"', false);
    }

    private function workday(string $opened, string $closed, array $events): WorkforceWorkday
    {
        $workday = $this->workdayFor($this->employee, $opened, $closed);
        foreach ($events as [$type, $at]) {
            WorkforcePunchEvent::create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'employee_id' => $this->employee->id,
                'workday_id' => $workday->id,
                'type' => $type,
                'source' => 'online',
                'sync_status' => PunchSyncStatus::ACCEPTED,
                'idempotency_key' => (string) Str::uuid(),
                'origin_recorded_at' => CarbonImmutable::parse($at, 'Europe/Madrid'),
                'origin_timezone' => 'Europe/Madrid',
                'server_received_at' => CarbonImmutable::parse($at, 'Europe/Madrid'),
                'clock_anomaly' => false,
            ]);
        }

        return $workday->fresh(['punchEvents', 'corrections']);
    }

    private function workdayFor(Employee $employee, string $opened, string $closed): WorkforceWorkday
    {
        return WorkforceWorkday::create([
            'company_id' => $employee->company_id,
            'store_id' => $this->store->id,
            'employee_id' => $employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => CarbonImmutable::parse($opened, 'Europe/Madrid'),
            'closed_at' => CarbonImmutable::parse($closed, 'Europe/Madrid'),
            'timezone' => 'Europe/Madrid',
        ]);
    }

    private function validation(WorkforceWorkday $workday, string $date, string $status, ?int $seconds, ?string $notes): void
    {
        WorkforceWorkdayValidation::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => $date,
            'workday_id' => $workday->id,
            'status' => $status,
            'duration_seconds' => $seconds,
            'notes' => $notes,
        ]);
    }

    private function daily(WorkforceWorkday $workday, string $date, string $status, int $computable, bool $reconciled): void
    {
        WorkforceDailyLaborResult::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => $date,
            'workday_id' => $workday->id,
            'computable_seconds' => $computable,
            'status' => $status,
            'is_current' => true,
            'validation_reconciled' => $reconciled,
            'hours_consolidated' => $reconciled,
            'review_reasons' => ['detalle interno del motor'],
        ]);
    }

    private function balance(string $status, int $computable, int $validated, int $planned): void
    {
        WorkforceMonthlyLaborBalance::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'period_type' => 'calendar_month',
            'period_key' => '2026-11',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-30',
            'computable_seconds' => $computable,
            'validated_seconds' => $validated,
            'planned_seconds' => $planned,
            'status' => $status,
            'is_current' => true,
        ]);
    }

    private function draftShift(): void
    {
        $plan = WorkforceSchedulePlan::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'period_start' => '2026-11-16',
            'period_end' => '2026-11-22',
            'timezone' => 'Europe/Madrid',
        ]);
        $draft = WorkforceSchedulePlanVersion::create([
            'plan_id' => $plan->id,
            'status' => 'draft',
            'version' => 1,
        ]);
        $this->shift($draft, [['2026-11-18 08:05:00', '2026-11-18 17:05:00']], 0, 'borrador secreto');
    }

    /**
     * @param  list<array{0: string, 1: string}>  $slots
     */
    private function shift(WorkforceSchedulePlanVersion $version, array $slots, int $breakMinutes, ?string $notes, ?Store $store = null): void
    {
        $store = $store ?? $this->store;
        $shift = WorkforceScheduleShift::create([
            'plan_version_id' => $version->id,
            'store_id' => $store->id,
            'employee_id' => $this->employee->id,
            'planned_break_minutes' => $breakMinutes,
            'notes' => $notes,
        ]);
        foreach ($slots as $index => [$start, $end]) {
            $shift->slots()->create([
                'starts_at' => $start,
                'ends_at' => $end,
                'sort_order' => $index,
            ]);
        }
    }

    private function ledger(Employee $employee, int $credited, int $reserved, int $compensated, int $paid): void
    {
        $account = WorkforceHourBankAccount::create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'currency_unit' => 'seconds',
            'status' => 'open',
        ]);
        $rows = [
            [HourBankMovementType::CREDIT_FROM_AUTHORIZATION, HourBankDirection::CREDIT, $credited, $credited, 0],
            [HourBankMovementType::RESERVE_FOR_COMPENSATION, HourBankDirection::RESERVE, $reserved, -$reserved, $reserved],
            [HourBankMovementType::CONSUME_COMPENSATION, HourBankDirection::DEBIT, $compensated, -$compensated, 0],
            [HourBankMovementType::SETTLE_PAYMENT, HourBankDirection::DEBIT, $paid, -$paid, 0],
        ];
        foreach ($rows as $index => [$type, $direction, $seconds, $available, $reservedDelta]) {
            if ($seconds === 0) {
                continue;
            }
            WorkforceHourBankMovement::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'account_id' => $account->id,
                'direction' => $direction,
                'movement_type' => $type,
                'seconds' => $seconds,
                'available_delta_seconds' => $available,
                'reserved_delta_seconds' => $reservedDelta,
                'effective_on' => '2026-11-01',
                'idempotency_key' => $employee->id.'-'.$index,
                'reason' => 'movimiento de prueba',
                'recorded_at' => CarbonImmutable::parse('2026-11-01 10:00:00', 'Europe/Madrid'),
            ]);
        }
    }
}
