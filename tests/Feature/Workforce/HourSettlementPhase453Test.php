<?php

namespace Tests\Feature\Workforce;

use App\Models\BankAccount;
use App\Models\CashWallet;
use App\Models\CashWalletExpense;
use App\Models\Company;
use App\Models\Employee;
use App\Models\ExpenseCategory;
use App\Models\FinancialEntry;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAdditionalHourCase;
use App\Models\WorkforceAdditionalHourDecision;
use App\Models\WorkforceAdditionalHourProposal;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceHourBankAccount;
use App\Models\WorkforceHourBankMovement;
use App\Models\WorkforceHourSettlement;
use App\Models\WorkforceLaborPeriod;
use App\Services\Workforce\AdditionalHourClassificationService;
use App\Services\Workforce\HourBankService;
use App\Services\Workforce\HourSettlementService;
use App\Services\Workforce\LaborPolicyService;
use App\Workforce\AdditionalHourCaseStatus;
use App\Workforce\AdditionalHourClassification;
use App\Workforce\AdditionalHourDecisionType;
use App\Workforce\HourBankMovementType;
use App\Workforce\HourSettlementMoney;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class HourSettlementPhase453Test extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $store;

    private Store $store2;

    private Employee $employee;

    private User $admin;

    private CashWallet $wallet;

    private BankAccount $bankAccount;

    private HourBankService $hourBank;

    private HourSettlementService $settlements;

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
        $this->createFinanceTables();

        $adminRole = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $this->company = Company::create(['name' => 'Empresa A']);
        $this->companyB = Company::create(['name' => 'Empresa B']);
        session(['company_id' => $this->company->id]);

        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda 1', 'slug' => 't1']);
        $this->store2 = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda 2', 'slug' => 't2']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Bolsa',
            'hours' => 40,
            'gross_salary' => 3000,
            'net_salary' => 2100,
            'start_date' => '2026-11-01',
        ]);
        $this->employee->stores()->attach([$this->store->id, $this->store2->id]);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin453',
            'name' => 'Admin',
            'email' => 'a453@test.com',
            'password' => Hash::make('password'),
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);

        $this->wallet = CashWallet::create(['company_id' => $this->company->id, 'name' => 'Caja tienda']);
        $this->bankAccount = BankAccount::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'bank_name' => 'Banco Demo',
            'iban' => 'ES0000000000000000000000',
        ]);

        $this->hourBank = app(HourBankService::class);
        $this->settlements = app(HourSettlementService::class);
        $this->classification = app(AdditionalHourClassificationService::class);
        app(LaborPolicyService::class)->publish(
            $this->admin,
            $this->company->id,
            null,
            null,
            ['hour_bank' => [
                'ordinary_full_time_weekly_hours' => 40,
                'eligible_classifications' => ['irregular_distribution'],
            ]],
            'Política de prueba',
            CarbonImmutable::now('UTC'),
        );
    }

    public function test_money_rounds_half_up_from_minutes_without_using_salary(): void
    {
        $this->assertSame('0.17', HourSettlementMoney::amountFromSeconds(60, '10'));
        $this->assertSame('6.25', HourSettlementMoney::amountFromSeconds(30 * 60, '12.50'));
        $this->assertSame('18.75', HourSettlementMoney::amountFromSeconds(90 * 60, '12.50'));
        $this->assertSame('25.00', HourSettlementMoney::amountFromSeconds(2 * 3600, '12.50'));
        $this->assertSame('10.00', HourSettlementMoney::amountFromSeconds(3600, '10'));
    }

    public function test_default_rate_is_saved_on_the_employee_and_prefilled(): void
    {
        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->put(route('employees.update', $this->employee), $this->employeePayload(['additional_hour_rate' => '12.50']))
            ->assertRedirect();

        $this->employee->refresh();
        $this->assertSame('12.50', (string) $this->employee->additional_hour_rate);
        $this->assertSame('3000.00', (string) $this->employee->gross_salary);

        $decision = $this->creditBank(2 * 3600);
        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.hour-bank.show', $this->employee))
            ->assertOk()
            ->assertSee('Pagar horas')
            ->assertSee('Guardar pago')
            ->assertSee('value="12.50"', false);

        $settlement = $this->pay($decision, [
            'hourly_rate' => '15.00',
            'minutes' => 60,
            'idempotency_key' => 'rate-once',
        ]);
        $this->assertSame('15.00', (string) $settlement->hourly_rate);
        $this->assertSame('15.00', (string) $settlement->amount);
        $this->assertSame('12.50', (string) $this->employee->fresh()->additional_hour_rate);

        $this->employee->update(['additional_hour_rate' => '20.00']);
        $this->assertSame('15.00', (string) $settlement->fresh()->hourly_rate);
        $this->assertSame('15.00', (string) $settlement->fresh()->amount);
    }

    public function test_rate_is_not_saved_without_salary_permission(): void
    {
        $role = Role::create([
            'key' => 'editor',
            'name' => 'Editor',
            'level' => 30,
            'permissions' => ['hr.employees.edit' => true],
        ]);
        $user = User::create([
            'company_id' => $this->company->id,
            'username' => 'editor453',
            'name' => 'Editor',
            'email' => 'e453@test.com',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'is_active' => true,
        ]);

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->put(route('employees.update', $this->employee), $this->employeePayload(['additional_hour_rate' => '9.00']))
            ->assertRedirect();

        $this->assertNull($this->employee->fresh()->additional_hour_rate);
    }

    public function test_partial_then_total_cash_payment_creates_one_expense_each_time(): void
    {
        $decision = $this->creditBank(2 * 3600);
        $punchBefore = $this->insertPunch();
        $period = WorkforceLaborPeriod::query()->firstOrFail();
        $period->update(['status' => 'closed', 'closure_version' => 3, 'closed_at' => now()]);
        $decisionBefore = $decision->only(['authorized_seconds', 'classification', 'compensation_eligible']);

        $first = $this->pay($decision, ['minutes' => 60, 'idempotency_key' => 'partial-1', 'payment_method' => 'cash']);
        $this->assertSame(3600, (int) $first->seconds);
        $this->assertSame('10.00', (string) $first->amount);
        $this->assertSame(3600, $this->hourBank->balanceFor($this->company->id, $this->employee->id)['available_seconds']);

        $again = $this->pay($decision, ['minutes' => 60, 'idempotency_key' => 'partial-1', 'payment_method' => 'cash']);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, FinancialEntry::query()->count());
        $this->assertSame(1, CashWalletExpense::query()->count());

        $second = $this->pay($decision, ['minutes' => 60, 'idempotency_key' => 'partial-2', 'payment_method' => 'cash']);
        $this->assertSame(0, $this->hourBank->balanceFor($this->company->id, $this->employee->id)['available_seconds']);
        $this->assertSame(2 * 3600, $this->hourBank->balanceFor($this->company->id, $this->employee->id)['credited_seconds']);

        try {
            $this->pay($decision, ['minutes' => 60, 'idempotency_key' => 'partial-3', 'payment_method' => 'cash']);
            $this->fail('Expected exhausted hours to be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        $this->assertSame(2, FinancialEntry::query()->count());
        $this->assertSame(2, CashWalletExpense::query()->count());
        $this->assertSame('20.00', number_format((float) CashWalletExpense::query()->sum('amount'), 2, '.', ''));

        $entry = FinancialEntry::query()->findOrFail($first->financial_entry_id);
        $this->assertSame('expense', $entry->type);
        $this->assertSame('sueldos', $entry->expense_category);
        $this->assertSame('pagado', $entry->status);
        $this->assertSame('cash', $entry->expense_payment_method);
        $this->assertSame('hour_settlement', $entry->expense_source);
        $this->assertSame('Pago de horas adicionales — Ana Bolsa', $entry->expense_concept);
        $this->assertSame('10.00', number_format((float) $entry->paid_amount, 2, '.', ''));
        $this->assertSame(2, FinancialEntry::query()->where('expense_category', 'sueldos')->count());
        $this->assertSame(0, DB::table('bank_movements')->count());
        $this->assertSame(0, DB::table('payrolls')->count());
        $this->assertSame(0, DB::table('overtime_records')->count());
        $this->assertSame(0, DB::table('workforce_monthly_labor_balances')->count());
        $this->assertSame('closed', $period->fresh()->status);
        $this->assertSame(3, (int) $period->fresh()->closure_version);
        $this->assertEquals($punchBefore, (array) DB::table('workforce_punch_events')->first());
        $freshDecision = $decision->fresh();
        $this->assertSame($decisionBefore['authorized_seconds'], $freshDecision->authorized_seconds);
        $this->assertSame($decisionBefore['classification'], $freshDecision->classification);
        $this->assertSame($decisionBefore['compensation_eligible'], $freshDecision->compensation_eligible);
        $this->assertTrue(WorkforceAuditLog::query()->where('action', 'hour_bank.settle')->exists());

        $movement = WorkforceHourBankMovement::query()
            ->where('movement_type', HourBankMovementType::SETTLE_PAYMENT)
            ->firstOrFail();
        $this->expectException(\RuntimeException::class);
        $movement->reason = 'cambio ilegal';
        $movement->save();
    }

    public function test_bank_payment_links_the_account_and_does_not_create_a_bank_movement(): void
    {
        $decision = $this->creditBank(3600);
        $settlement = $this->pay($decision, [
            'minutes' => 60,
            'payment_method' => 'bank',
            'idempotency_key' => 'bank-1',
        ]);

        $this->assertSame($this->bankAccount->id, (int) $settlement->bank_account_id);
        $this->assertNull($settlement->cash_wallet_id);
        $entry = FinancialEntry::query()->findOrFail($settlement->financial_entry_id);
        $this->assertSame('bank', $entry->expense_payment_method);
        $this->assertSame('sueldos', $entry->expense_category);
        $this->assertSame('pagado', $entry->status);
        $notes = json_decode((string) $entry->notes, true);
        $this->assertSame($this->bankAccount->id, (int) $notes['bank_account_id']);
        $this->assertSame($settlement->uuid, $notes['settlement_uuid']);
        $this->assertSame(0, CashWalletExpense::query()->count());
        $this->assertSame(0, DB::table('bank_movements')->count());
        $this->assertSame(1, FinancialEntry::query()->count());
    }

    public function test_pay_form_warns_when_the_cash_wallet_cannot_cover_the_amount(): void
    {
        Schema::create('cash_withdrawals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cash_wallet_id');
            $table->decimal('amount', 10, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('cash_wallet_transfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cash_wallet_id');
            $table->decimal('amount', 10, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('transfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('destination_type')->nullable();
            $table->unsignedBigInteger('destination_id')->nullable();
            $table->string('destination_fund')->nullable();
            $table->string('origin_type')->nullable();
            $table->string('origin_fund')->nullable();
            $table->string('status')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        $this->creditBank(3600);
        $response = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.hour-bank.show', $this->employee));

        $response->assertOk();
        $response->assertSee('El saldo de la cartera no cubre este importe.', false);
        $response->assertSee('"'.$this->wallet->id.'":0', false);
    }

    public function test_two_decisions_share_the_available_bank_balance(): void
    {
        $first = $this->creditBank(2 * 3600, '2026-10');
        $second = $this->creditBank(2 * 3600, '2026-11');
        $this->hourBank->reserve($this->employee, $this->admin, 2 * 3600, 'Reserva de descanso', null, $this->store->id, 'reserve-share');
        $this->assertSame(2 * 3600, $this->hourBank->balanceFor($this->company->id, $this->employee->id)['available_seconds']);

        try {
            $this->payLines([
                ['decision_id' => $first->id, 'minutes' => 120],
                ['decision_id' => $second->id, 'minutes' => 60],
            ], 'share-too-much');
            $this->fail('Expected shared balance to reject the extra hour');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        $this->pay($first, ['minutes' => 120, 'idempotency_key' => 'share-a']);
        $this->assertSame(0, $this->hourBank->balanceFor($this->company->id, $this->employee->id)['available_seconds']);

        try {
            $this->pay($second, ['minutes' => 60, 'idempotency_key' => 'share-b']);
            $this->fail('Expected the second decision to stay unpaid while the balance is reserved');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        $this->assertSame(1, FinancialEntry::query()->count());
        $this->assertSame(0, WorkforceHourSettlement::query()->whereHas('lines', fn ($q) => $q->where('decision_id', $second->id))->count());
    }

    public function test_reserved_and_consumed_hours_cannot_be_paid(): void
    {
        $decision = $this->creditBank(2 * 3600);
        $reservation = $this->hourBank->reserve(
            $this->employee,
            $this->admin,
            2 * 3600,
            'Reserva completa',
            null,
            $this->store->id,
            'reserve-all',
        );

        try {
            $this->pay($decision, ['minutes' => 60, 'idempotency_key' => 'reserved']);
            $this->fail('Expected reserved hours to be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        $this->hourBank->consume($reservation->fresh(), $this->admin, 'Disfrute', ['summary' => 'Descanso disfrutado']);

        try {
            $this->pay($decision, ['minutes' => 60, 'idempotency_key' => 'consumed']);
            $this->fail('Expected consumed hours to be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        $this->assertSame(0, FinancialEntry::query()->count());
        $this->assertSame(0, WorkforceHourSettlement::query()->count());
    }

    public function test_non_compensable_hours_can_be_paid_without_touching_the_bank(): void
    {
        $bank = $this->creditBank(3600, '2026-10');
        $pending = $this->pendingLiquidation(2 * 3600, '2026-11');
        $availableBefore = $this->hourBank->balanceFor($this->company->id, $this->employee->id)['available_seconds'];

        $settlement = $this->pay($pending, ['minutes' => 60, 'idempotency_key' => 'pending-1', 'payment_method' => 'bank']);
        $this->assertSame(HourSettlementService::ORIGIN_PENDING, $settlement->lines->first()->origin);
        $this->assertSame($availableBefore, $this->hourBank->balanceFor($this->company->id, $this->employee->id)['available_seconds']);
        $this->assertSame(0, WorkforceHourBankMovement::query()->where('movement_type', HourBankMovementType::SETTLE_PAYMENT)->count());

        $this->pay($pending, ['minutes' => 60, 'idempotency_key' => 'pending-2', 'payment_method' => 'bank']);
        try {
            $this->pay($pending, ['minutes' => 60, 'idempotency_key' => 'pending-3', 'payment_method' => 'bank']);
            $this->fail('Expected settled pending hours to be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        $this->assertSame(3600, $this->hourBank->balanceFor($this->company->id, $this->employee->id)['available_seconds']);
        $this->assertSame($bank->id, $bank->fresh()->id);
        $this->assertSame(0, DB::table('payrolls')->count());
    }

    public function test_expense_category_uses_the_company_sueldos_name(): void
    {
        ExpenseCategory::query()->create([
            'company_id' => $this->company->id,
            'name' => 'Sueldos',
            'sort_order' => 1,
        ]);
        $decision = $this->creditBank(3600);
        $settlement = $this->pay($decision, ['minutes' => 60, 'idempotency_key' => 'cat-sueldos']);
        $entry = FinancialEntry::query()->findOrFail($settlement->financial_entry_id);
        $this->assertSame('Sueldos', $entry->expense_category);
        $this->assertSame((int) $entry->id, (int) $settlement->financial_entry_id);

        $byCategory = FinancialEntry::query()->where('type', 'expense')->where('expense_category', 'Sueldos')->pluck('id');
        $bySource = FinancialEntry::query()->where('type', 'expense')->where('expense_source', 'hour_settlement')->pluck('id');
        $byCompany = FinancialEntry::query()->where('company_id', $this->company->id)->where('expense_category', 'Sueldos')->pluck('id');
        $this->assertEqualsCanonicalizing([$entry->id], $byCategory->all());
        $this->assertEqualsCanonicalizing([$entry->id], $bySource->all());
        $this->assertEqualsCanonicalizing([$entry->id], $byCompany->all());
        $this->assertSame(0, FinancialEntry::query()->where('company_id', $this->companyB->id)->count());
    }

    public function test_a_financial_failure_rolls_back_hours_settlement_and_wallet(): void
    {
        $decision = $this->creditBank(2 * 3600);
        Schema::drop('financial_entries');

        try {
            $this->pay($decision, ['minutes' => 30, 'hourly_rate' => '12.50', 'idempotency_key' => 'rollback-1']);
            $this->fail('Expected the missing expense table to abort the payment');
        } catch (QueryException $e) {
            $this->assertStringContainsString('financial_entries', $e->getMessage());
        }

        $this->assertSame(0, WorkforceHourSettlement::query()->count());
        $this->assertSame(0, DB::table('workforce_hour_settlement_lines')->count());
        $this->assertSame(0, CashWalletExpense::query()->count());
        $this->assertSame(0, DB::table('bank_movements')->count());
        $this->assertSame(0, WorkforceHourBankMovement::query()->where('movement_type', HourBankMovementType::SETTLE_PAYMENT)->count());
        $this->assertSame(2 * 3600, $this->hourBank->balanceFor($this->company->id, $this->employee->id)['available_seconds']);
        $this->assertSame(0, WorkforceAuditLog::query()->where('action', 'hour_bank.settle')->count());
    }

    public function test_invalid_rate_and_hours_are_rejected(): void
    {
        $decision = $this->creditBank(3600);
        foreach (['0', '-1', '10.555'] as $rate) {
            try {
                $this->pay($decision, ['hourly_rate' => $rate, 'idempotency_key' => 'bad-'.$rate]);
                $this->fail('Expected invalid rate '.$rate);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('hourly_rate', $e->errors());
            }
        }

        try {
            $this->pay($decision, ['minutes' => 120, 'idempotency_key' => 'too-many']);
            $this->fail('Expected extra minutes to be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }
        $this->assertSame(0, FinancialEntry::query()->count());
    }

    public function test_stale_lock_conflicts_and_same_key_does_not_duplicate(): void
    {
        $decision = $this->creditBank(2 * 3600);
        $lock = (int) WorkforceHourBankAccount::query()->where('employee_id', $this->employee->id)->value('lock_version');
        $this->pay($decision, ['minutes' => 60, 'idempotency_key' => 'lock-a', 'lock_version' => $lock]);

        try {
            $this->pay($decision, ['minutes' => 60, 'idempotency_key' => 'lock-b', 'lock_version' => $lock]);
            $this->fail('Expected a stale lock to conflict');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        try {
            $this->pay($decision, ['minutes' => 30, 'hourly_rate' => '8.00', 'idempotency_key' => 'lock-a', 'lock_version' => $lock]);
            $this->fail('Expected a reused key with other data to be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('idempotency_key', $e->errors());
        }

        $this->assertSame(1, FinancialEntry::query()->count());
        $this->assertSame(1, CashWalletExpense::query()->count());
    }

    public function test_company_isolation_and_payment_permissions(): void
    {
        $decision = $this->creditBank(3600);
        $otherWallet = CashWallet::create(['company_id' => $this->companyB->id, 'name' => 'Otra caja']);
        try {
            $this->pay($decision, ['cash_wallet_id' => $otherWallet->id, 'idempotency_key' => 'other-wallet']);
            $this->fail('Expected a foreign wallet to be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cash_wallet_id', $e->errors());
        }

        $foreign = Employee::create([
            'company_id' => $this->companyB->id,
            'full_name' => 'Otra empresa',
            'hours' => 40,
        ]);
        try {
            $this->settlements->settle($this->admin, $foreign, [
                'lines' => [['decision_id' => $decision->id, 'minutes' => 60]],
                'hourly_rate' => '10.00',
                'payment_method' => 'cash',
                'cash_wallet_id' => $this->wallet->id,
                'paid_on' => '2026-11-27',
                'idempotency_key' => 'foreign-employee',
                'lock_version' => 1,
            ]);
            $this->fail('Expected another company to be rejected');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        $limited = Role::create([
            'key' => 'payer',
            'name' => 'Payer',
            'level' => 20,
            'permissions' => [
                'hr.workforce_hour_bank.view' => true,
                'hr.workforce_hour_bank.settle' => true,
            ],
        ]);
        $user = User::create([
            'company_id' => $this->company->id,
            'username' => 'payer453',
            'name' => 'Payer',
            'email' => 'p453@test.com',
            'password' => Hash::make('password'),
            'role_id' => $limited->id,
            'is_active' => true,
        ]);
        $user->stores()->attach([$this->store->id, $this->store2->id]);

        $this->actingAs($user)->withSession(['company_id' => $this->company->id])
            ->post(route('workforce.hour-bank.pay', $this->employee), [
                'lines' => [$decision->id => ['decision_id' => $decision->id, 'minutes' => 60]],
                'hourly_rate' => '10.00',
                'payment_method' => 'cash',
                'cash_wallet_id' => $this->wallet->id,
                'paid_on' => '2026-11-27',
                'idempotency_key' => 'http-denied',
                'lock_version' => 1,
                'store_id' => $this->store->id,
            ])
            ->assertForbidden();

        $this->assertSame(0, FinancialEntry::query()->count());
        $this->assertSame(0, DB::table('payrolls')->count());
    }

    public function test_historical_settlement_blocks_physical_delete_and_keeps_payment_facts(): void
    {
        $decision = $this->creditBank(3600);
        $settlement = $this->pay($decision, [
            'minutes' => 60,
            'payment_method' => 'cash',
            'idempotency_key' => 'history-1',
        ]);

        $settlement->refresh();
        $this->assertSame($this->company->id, (int) $settlement->company_id);
        $this->assertSame($this->employee->id, (int) $settlement->employee_id);
        $this->assertSame(3600, (int) $settlement->seconds);
        $this->assertSame('10.00', $settlement->hourly_rate);
        $this->assertSame('10.00', $settlement->amount);
        $this->assertSame('2026-11-27', $settlement->paid_on->toDateString());
        $this->assertSame('cash', $settlement->payment_method);
        $this->assertNotNull($settlement->financial_entry_id);
        $this->assertSame(1, $settlement->lines()->count());

        $foreignKeys = collect(DB::select("PRAGMA foreign_key_list('workforce_hour_settlements')"))
            ->keyBy('from');
        $this->assertSame('RESTRICT', strtoupper((string) $foreignKeys['company_id']->on_delete));
        $this->assertSame('RESTRICT', strtoupper((string) $foreignKeys['employee_id']->on_delete));

        $this->employee->delete();
        $this->assertNotNull(WorkforceHourSettlement::query()->find($settlement->id));
        $this->assertNotNull(Employee::onlyTrashed()->find($this->employee->id));

        $this->actingAs($this->admin)
            ->withSession(['company_id' => $this->company->id])
            ->delete(route('employees.force-destroy', $this->employee->id))
            ->assertRedirect(route('employees.index', ['archived' => 1]))
            ->assertSessionHas('error');

        $this->assertNotNull(Employee::onlyTrashed()->find($this->employee->id));
        $kept = WorkforceHourSettlement::query()->findOrFail($settlement->id);
        $this->assertSame('10.00', $kept->hourly_rate);
        $this->assertSame('10.00', $kept->amount);
        $this->assertSame(3600, (int) $kept->seconds);
        $this->assertSame($settlement->financial_entry_id, $kept->financial_entry_id);

        try {
            DB::table('employees')->where('id', $this->employee->id)->delete();
            $this->fail('El borrado físico de la empleada debía quedar rechazado por la clave foránea.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('FOREIGN KEY', $exception->getMessage());
        }

        $superRole = Role::create(['key' => 'super_admin', 'name' => 'Super', 'level' => 100, 'permissions' => []]);
        $super = User::create([
            'company_id' => null,
            'username' => 'super453',
            'name' => 'Super',
            'email' => 'super453@test.com',
            'password' => Hash::make('password'),
            'role_id' => $superRole->id,
            'is_active' => true,
        ]);

        $this->actingAs($super)
            ->delete(route('company.force-delete', $this->company->id))
            ->assertRedirect(route('company.select'))
            ->assertSessionHas('error');

        $this->assertNotNull(Company::query()->find($this->company->id));
        $this->assertNotNull(WorkforceHourSettlement::query()->find($settlement->id));

        try {
            DB::table('companies')->where('id', $this->company->id)->delete();
            $this->fail('El borrado físico de la empresa debía quedar rechazado por la clave foránea.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('FOREIGN KEY', $exception->getMessage());
        }

        $other = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Sin liquidaciones',
            'hours' => 40,
            'start_date' => '2026-11-01',
        ]);
        $other->delete();

        $this->actingAs($this->admin)
            ->withSession(['company_id' => $this->company->id])
            ->delete(route('employees.force-destroy', $other->id))
            ->assertRedirect(route('employees.index', ['archived' => 1]))
            ->assertSessionHas('success');

        $this->assertNull(Employee::withTrashed()->find($other->id));
        $this->assertNotNull(WorkforceHourSettlement::query()->find($settlement->id));
        $this->assertSame(1, FinancialEntry::query()->count());
    }

    private function pay(WorkforceAdditionalHourDecision $decision, array $overrides = []): WorkforceHourSettlement
    {
        $minutes = $overrides['minutes'] ?? 60;
        unset($overrides['minutes']);
        $method = $overrides['payment_method'] ?? 'cash';

        return $this->payLines([
            ['decision_id' => $decision->id, 'minutes' => $minutes],
        ], $overrides['idempotency_key'] ?? ('pay-'.Str::uuid()), array_merge([
            'payment_method' => $method,
            'hourly_rate' => '10.00',
        ], $overrides));
    }

    /**
     * @param  list<array{decision_id: int, minutes: int}>  $lines
     */
    private function payLines(array $lines, string $key, array $overrides = []): WorkforceHourSettlement
    {
        $account = WorkforceHourBankAccount::query()->where('employee_id', $this->employee->id)->firstOrFail();
        $method = $overrides['payment_method'] ?? 'cash';

        return $this->settlements->settle($this->admin, $this->employee, array_merge([
            'lines' => $lines,
            'hourly_rate' => '10.00',
            'payment_method' => $method,
            'cash_wallet_id' => $method === 'cash' ? $this->wallet->id : null,
            'bank_account_id' => $method === 'bank' ? $this->bankAccount->id : null,
            'store_id' => $this->store->id,
            'paid_on' => '2026-11-27',
            'idempotency_key' => $key,
            'lock_version' => (int) $account->lock_version,
            'notes' => 'Pago de prueba',
        ], $overrides));
    }

    private function creditBank(int $seconds, string $periodKey = '2026-11'): WorkforceAdditionalHourDecision
    {
        $decision = $this->makeDecision($seconds, $periodKey);
        $this->classification->classify(
            $decision,
            $this->admin,
            AdditionalHourClassification::IRREGULAR_DISTRIBUTION,
            true,
            'Distribución irregular apta',
        );
        $this->hourBank->creditFromDecision($decision->fresh(), $this->admin, $seconds, 'Acreditación de prueba', 'credit-'.$decision->id);

        return $decision->fresh();
    }

    private function pendingLiquidation(int $seconds, string $periodKey = '2026-11'): WorkforceAdditionalHourDecision
    {
        $decision = $this->makeDecision($seconds, $periodKey);
        $this->classification->classify(
            $decision,
            $this->admin,
            AdditionalHourClassification::OVERTIME,
            false,
            'Extraordinarias pendientes de liquidación',
        );

        return $decision->fresh();
    }

    private function makeDecision(int $seconds, string $periodKey = '2026-11'): WorkforceAdditionalHourDecision
    {
        $period = WorkforceLaborPeriod::query()->firstOrCreate(
            [
                'company_id' => $this->company->id,
                'period_type' => 'calendar_month',
                'period_key' => $periodKey,
            ],
            [
                'starts_on' => $periodKey.'-01',
                'ends_on' => CarbonImmutable::parse($periodKey.'-01')->endOfMonth()->toDateString(),
                'status' => 'open',
                'closure_version' => 0,
            ]
        );

        $case = WorkforceAdditionalHourCase::query()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'labor_period_id' => $period->id,
            'period_type' => 'calendar_month',
            'period_key' => $periodKey,
            'status' => AdditionalHourCaseStatus::AUTHORIZED,
            'lock_version' => 1,
            'authorized_seconds' => $seconds,
            'candidate_seconds' => $seconds,
            'diff_seconds' => $seconds,
            'store_ids' => [$this->store->id],
            'detected_at' => now(),
            'decided_at' => now(),
        ]);
        $proposal = WorkforceAdditionalHourProposal::query()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'case_id' => $case->id,
            'labor_period_id' => $period->id,
            'period_type' => 'calendar_month',
            'period_key' => $periodKey,
            'proposal_version' => 1,
            'is_current' => true,
            'contractual_seconds' => 160 * 3600,
            'computable_seconds' => 162 * 3600,
            'candidate_seconds' => $seconds,
            'diff_seconds' => $seconds,
            'status' => AdditionalHourCaseStatus::AUTHORIZED,
            'classification' => AdditionalHourClassification::PENDING,
            'source_fingerprint' => hash('sha256', 'pay-'.$seconds.'-'.Str::uuid()),
            'store_ids' => [$this->store->id],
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
            'proposed_seconds' => $seconds,
            'authorized_seconds' => $seconds,
            'classification' => AdditionalHourClassification::PENDING,
            'reason' => 'Autorización de prueba',
            'decided_by' => $this->admin->id,
            'decided_at' => now(),
            'case_lock_version' => 1,
            'proposal_version' => 1,
            'source_fingerprint' => $proposal->source_fingerprint,
            'snapshot' => ['store_ids' => [$this->store->id]],
        ]);
        $case->current_proposal_id = $proposal->id;
        $case->current_decision_id = $decision->id;
        $case->save();

        return $decision;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function employeePayload(array $extra = []): array
    {
        return array_merge([
            'first_name' => 'Ana',
            'last_name' => 'Bolsa',
            'dni' => '00000000A',
            'hours' => 40,
            'start_date' => '2026-11-01',
            'position' => 'Dependienta',
            'store_ids' => [$this->store->id, $this->store2->id],
            'gross_salary' => '3000',
            'net_salary' => '2100',
        ], $extra);
    }

    /**
     * @return array<string, mixed>
     */
    private function insertPunch(): array
    {
        $id = DB::table('workforce_punch_events')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'type' => 'in',
            'idempotency_key' => 'punch-pay-1',
            'origin_recorded_at' => '2026-11-02 09:00:00',
            'server_received_at' => '2026-11-02 09:00:01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (array) DB::table('workforce_punch_events')->where('id', $id)->first();
    }

    private function createFinanceTables(): void
    {
        Schema::create('cash_wallets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('bank_name');
            $table->string('iban');
            $table->timestamps();
        });
        Schema::create('financial_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->date('date');
            $table->string('reporting_month', 7)->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('type');
            $table->string('concept')->nullable();
            $table->decimal('amount', 10, 2)->nullable();
            $table->text('notes')->nullable();
            $table->decimal('expense_amount', 10, 2)->nullable();
            $table->string('expense_category')->nullable();
            $table->string('expense_source', 50)->nullable();
            $table->string('expense_payment_method')->nullable();
            $table->string('expense_concept')->nullable();
            $table->decimal('total_amount', 10, 2)->nullable();
            $table->decimal('paid_amount', 10, 2)->nullable();
            $table->date('payment_date')->nullable();
            $table->string('status')->nullable();
            $table->json('history')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('cash_wallet_expenses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cash_wallet_id');
            $table->unsignedBigInteger('financial_entry_id');
            $table->decimal('amount', 10, 2);
            $table->timestamps();
        });
        Schema::create('bank_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->unsignedBigInteger('financial_entry_id')->nullable();
            $table->date('date')->nullable();
            $table->decimal('amount', 12, 2)->nullable();
            $table->string('type')->nullable();
            $table->timestamps();
        });
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }
}
