<?php

namespace App\Services\Workforce;

use App\Models\BankAccount;
use App\Models\CashWallet;
use App\Models\CashWalletExpense;
use App\Models\Employee;
use App\Models\ExpenseCategory;
use App\Models\FinancialEntry;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAdditionalHourDecision;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceHourBankMovement;
use App\Models\WorkforceHourSettlement;
use App\Models\WorkforceHourSettlementLine;
use App\Models\WorkforceLaborPeriod;
use App\Workforce\AdditionalHourClassification;
use App\Workforce\AdditionalHourDecisionType;
use App\Workforce\HourSettlementMoney;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Liquidación de horas adicionales: un desembolso, un gasto en Sueldos.
 * No calcula el precio, no genera nóminas y no anula pagos.
 */
final class HourSettlementService
{
    public const ORIGIN_BANK = 'bank_available';

    public const ORIGIN_PENDING = 'pending_liquidation';

    public function __construct(
        private readonly HourBankService $hourBank,
    ) {}

    /**
     * @return list<array{
     *   decision_id: int,
     *   origin: string,
     *   seconds: int,
     *   classification: string,
     *   period_key: ?string,
     *   labor_period_id: ?int
     * }>
     */
    public function payableLines(int $companyId, int $employeeId): array
    {
        $decisions = WorkforceAdditionalHourDecision::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereIn('decision_type', [
                AdditionalHourDecisionType::AUTHORIZE,
                AdditionalHourDecisionType::AUTHORIZE_PARTIAL,
            ])
            ->where('authorized_seconds', '>', 0)
            ->whereNotNull('classified_at')
            ->where('classification', '!=', AdditionalHourClassification::PENDING)
            ->whereNotNull('compensation_eligible')
            ->orderBy('decided_at')
            ->orderBy('id')
            ->get();

        $lines = [];
        foreach ($decisions as $decision) {
            $payable = $this->payableSeconds($decision);
            if ($payable < 60) {
                continue;
            }
            $periodKey = null;
            if ($decision->labor_period_id) {
                $periodKey = WorkforceLaborPeriod::query()->whereKey($decision->labor_period_id)->value('period_key');
            }
            $lines[] = [
                'decision_id' => (int) $decision->id,
                'origin' => $decision->compensation_eligible ? self::ORIGIN_BANK : self::ORIGIN_PENDING,
                'seconds' => $payable,
                'classification' => (string) $decision->classification,
                'period_key' => $periodKey ? (string) $periodKey : null,
                'labor_period_id' => $decision->labor_period_id ? (int) $decision->labor_period_id : null,
            ];
        }

        return $lines;
    }

    /**
     * @param  array{
     *   lines: list<array{decision_id: int, minutes: int}>,
     *   hourly_rate: string,
     *   payment_method: string,
     *   cash_wallet_id?: int|null,
     *   bank_account_id?: int|null,
     *   store_id?: int|null,
     *   paid_on: string,
     *   notes?: string|null,
     *   idempotency_key: string,
     *   lock_version: int
     * }  $input
     */
    public function settle(User $actor, Employee $employee, array $input): WorkforceHourSettlement
    {
        if (! $actor->hasPermission('hr.workforce_hour_bank.settle')
            || ! $actor->hasPermission('financial.expenses.create')) {
            throw new HttpException(403, 'No tiene permiso para registrar este pago.');
        }

        $companyId = (int) $employee->company_id;
        $sessionCompany = (int) (session('company_id') ?? 0);
        if ($sessionCompany > 0 && $sessionCompany !== $companyId) {
            throw new HttpException(404);
        }

        $rate = HourSettlementMoney::normalizeRate((string) ($input['hourly_rate'] ?? ''));
        $method = (string) ($input['payment_method'] ?? '');
        if (! in_array($method, ['cash', 'bank'], true)) {
            throw ValidationException::withMessages([
                'payment_method' => 'El método de pago debe ser efectivo o banco.',
            ]);
        }

        $paidOn = CarbonImmutable::parse((string) $input['paid_on'])->toDateString();
        $notes = trim((string) ($input['notes'] ?? ''));
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        if ($key === '' || strlen($key) > 80) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'La referencia del pago no es válida.',
            ]);
        }

        $requested = $this->normalizeRequestedLines($input['lines'] ?? []);
        $storeId = $this->resolveStoreId($employee, isset($input['store_id']) ? (int) $input['store_id'] : null);
        $walletId = $method === 'cash' ? (int) ($input['cash_wallet_id'] ?? 0) : null;
        $bankAccountId = $method === 'bank' ? (int) ($input['bank_account_id'] ?? 0) : null;
        $this->assertPaymentTarget($companyId, $method, $walletId, $bankAccountId);

        $hash = $this->requestHash($employee->id, $requested, $rate, $method, $walletId, $bankAccountId, $storeId, $paidOn);

        $existing = $this->findByKey($companyId, $key);
        if ($existing) {
            return $this->assertSameRequest($existing, (int) $employee->id, $hash);
        }

        try {
            return DB::transaction(function () use (
                $actor, $employee, $companyId, $requested, $rate, $method, $walletId,
                $bankAccountId, $storeId, $paidOn, $notes, $key, $hash, $input
            ) {
                $again = WorkforceHourSettlement::query()
                    ->where('company_id', $companyId)
                    ->where('idempotency_key', $key)
                    ->lockForUpdate()
                    ->first();
                if ($again) {
                    return $this->assertSameRequest($again, (int) $employee->id, $hash);
                }

                $account = $this->hourBank->lockOpenAccount(
                    $companyId,
                    (int) $employee->id,
                    (int) $input['lock_version'],
                );
                $balance = $this->hourBank->balanceForAccount($account);

                $prepared = [];
                $bankSeconds = 0;
                $seen = [];
                foreach ($requested as $row) {
                    if (isset($seen[$row['decision_id']])) {
                        throw ValidationException::withMessages([
                            'lines' => 'Una decisión no puede repetirse en el mismo pago.',
                        ]);
                    }
                    $seen[$row['decision_id']] = true;

                    $decision = WorkforceAdditionalHourDecision::query()
                        ->whereKey($row['decision_id'])
                        ->lockForUpdate()
                        ->first();
                    $this->assertDecisionPayable($decision, $companyId, (int) $employee->id);

                    $origin = $decision->compensation_eligible ? self::ORIGIN_BANK : self::ORIGIN_PENDING;
                    $payable = $this->payableSeconds($decision);
                    if ($row['seconds'] > $payable) {
                        throw ValidationException::withMessages([
                            'lines' => 'Las horas superan lo que queda pendiente de esa decisión.',
                        ]);
                    }
                    if ($origin === self::ORIGIN_BANK) {
                        $bankSeconds += $row['seconds'];
                    }

                    $periodKey = null;
                    if ($decision->labor_period_id) {
                        $periodKey = WorkforceLaborPeriod::query()->whereKey($decision->labor_period_id)->value('period_key');
                    }
                    $prepared[] = [
                        'decision' => $decision,
                        'seconds' => $row['seconds'],
                        'origin' => $origin,
                        'period_key' => $periodKey ? (string) $periodKey : null,
                    ];
                }

                if ($bankSeconds > $balance['available_seconds']) {
                    throw ValidationException::withMessages([
                        'lines' => 'Las horas superan el saldo disponible de la bolsa. Las reservadas o ya compensadas no se pueden pagar.',
                    ]);
                }

                $totalSeconds = array_sum(array_column($prepared, 'seconds'));
                $amount = HourSettlementMoney::amountFromSeconds($totalSeconds, $rate);

                $settlement = WorkforceHourSettlement::query()->create([
                    'company_id' => $companyId,
                    'employee_id' => $employee->id,
                    'store_id' => $storeId,
                    'seconds' => $totalSeconds,
                    'hourly_rate' => $rate,
                    'amount' => $amount,
                    'payment_method' => $method,
                    'paid_on' => $paidOn,
                    'cash_wallet_id' => $walletId,
                    'bank_account_id' => $bankAccountId,
                    'idempotency_key' => $key,
                    'request_hash' => $hash,
                    'notes' => $notes !== '' ? $notes : null,
                    'actor_user_id' => $actor->id,
                ]);

                foreach ($prepared as $line) {
                    WorkforceHourSettlementLine::query()->create([
                        'settlement_id' => $settlement->id,
                        'decision_id' => $line['decision']->id,
                        'seconds' => $line['seconds'],
                        'origin' => $line['origin'],
                        'labor_period_id' => $line['decision']->labor_period_id,
                        'period_key' => $line['period_key'],
                    ]);
                }

                if ($bankSeconds > 0) {
                    $this->hourBank->appendSettlementDebit(
                        $account,
                        $actor,
                        $bankSeconds,
                        $key.':settle',
                        $paidOn,
                        $storeId,
                        'Liquidación de horas adicionales',
                        [
                            'kind' => 'settlement',
                            'settlement_id' => $settlement->id,
                            'settlement_uuid' => $settlement->uuid,
                            'hourly_rate' => $rate,
                            'amount' => $amount,
                        ],
                        $settlement->id,
                    );
                }

                $entry = $this->createExpense(
                    $actor,
                    $employee,
                    $settlement,
                    $storeId,
                    $method,
                    $walletId,
                    $bankAccountId,
                    $paidOn,
                    $amount,
                    $notes,
                );
                $settlement->financial_entry_id = $entry->id;
                $settlement->save();

                WorkforceAuditLog::query()->create([
                    'company_id' => $companyId,
                    'store_id' => $storeId,
                    'actor_user_id' => $actor->id,
                    'action' => 'hour_bank.settle',
                    'subject_type' => WorkforceHourSettlement::class,
                    'subject_id' => $settlement->id,
                    'before' => null,
                    'after' => [
                        'seconds' => $totalSeconds,
                        'hourly_rate' => $rate,
                        'amount' => $amount,
                        'payment_method' => $method,
                        'financial_entry_id' => $entry->id,
                    ],
                ]);

                return $settlement->load('lines');
            });
        } catch (UniqueConstraintViolationException|QueryException $e) {
            $winner = $this->findByKey($companyId, $key);
            if ($winner && hash_equals((string) $winner->request_hash, $hash)) {
                return $winner->load('lines');
            }
            if ($e instanceof UniqueConstraintViolationException || $this->isUniqueViolation($e)) {
                throw ValidationException::withMessages([
                    'idempotency_key' => 'Esta referencia ya se usó en otro pago.',
                ]);
            }
            throw $e;
        }
    }

    public function settledSeconds(int $decisionId, string $origin): int
    {
        return (int) WorkforceHourSettlementLine::query()
            ->where('decision_id', $decisionId)
            ->where('origin', $origin)
            ->sum('seconds');
    }

    private function payableSeconds(WorkforceAdditionalHourDecision $decision): int
    {
        if ($decision->compensation_eligible) {
            $credited = $this->hourBank->creditedSecondsForDecision((int) $decision->id);
            $settled = $this->settledSeconds((int) $decision->id, self::ORIGIN_BANK);

            return max(0, $credited - $settled);
        }

        $settled = $this->settledSeconds((int) $decision->id, self::ORIGIN_PENDING);

        return max(0, (int) $decision->authorized_seconds - $settled);
    }

    /**
     * @param  array<int|string, mixed>  $lines
     * @return list<array{decision_id: int, seconds: int}>
     */
    private function normalizeRequestedLines(array $lines): array
    {
        $requested = [];
        foreach ($lines as $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages(['lines' => 'Las horas seleccionadas no son válidas.']);
            }
            $minutes = (int) ($row['minutes'] ?? 0);
            if ($minutes === 0) {
                continue;
            }
            if ($minutes < 0) {
                throw ValidationException::withMessages([
                    'lines' => 'Las horas a pagar no pueden ser negativas.',
                ]);
            }
            $decisionId = (int) ($row['decision_id'] ?? 0);
            if ($decisionId <= 0) {
                throw ValidationException::withMessages(['lines' => 'Falta la decisión de las horas.']);
            }
            $requested[] = ['decision_id' => $decisionId, 'seconds' => $minutes * 60];
        }

        if ($requested === []) {
            throw ValidationException::withMessages([
                'lines' => 'Indica los minutos que quieres pagar.',
            ]);
        }

        return $requested;
    }

    private function assertDecisionPayable(
        ?WorkforceAdditionalHourDecision $decision,
        int $companyId,
        int $employeeId,
    ): void {
        if (! $decision
            || (int) $decision->company_id !== $companyId
            || (int) $decision->employee_id !== $employeeId) {
            throw ValidationException::withMessages([
                'lines' => 'Las horas no pertenecen a esta empleada.',
            ]);
        }

        if (! in_array($decision->decision_type, [
            AdditionalHourDecisionType::AUTHORIZE,
            AdditionalHourDecisionType::AUTHORIZE_PARTIAL,
        ], true)) {
            throw ValidationException::withMessages([
                'lines' => 'Esas horas no tienen un reconocimiento válido.',
            ]);
        }

        if ($decision->classified_at === null
            || (string) $decision->classification === AdditionalHourClassification::PENDING
            || $decision->compensation_eligible === null) {
            throw ValidationException::withMessages([
                'lines' => 'Esas horas no tienen un reconocimiento válido.',
            ]);
        }

        if ($decision->compensation_eligible && $this->hourBank->creditedSecondsForDecision((int) $decision->id) <= 0) {
            throw ValidationException::withMessages([
                'lines' => 'Esas horas todavía no están reconocidas en la bolsa.',
            ]);
        }
    }

    private function resolveStoreId(Employee $employee, ?int $requested): int
    {
        $storeIds = $employee->stores()->pluck('stores.id')->map(fn ($id) => (int) $id)->unique()->values();
        if ($storeIds->isEmpty()) {
            throw ValidationException::withMessages([
                'store_id' => 'La empleada no tiene un establecimiento.',
            ]);
        }
        if ($requested && $storeIds->contains($requested)) {
            return $requested;
        }
        if ($storeIds->count() === 1) {
            return (int) $storeIds->first();
        }

        throw ValidationException::withMessages([
            'store_id' => 'Elige el establecimiento del gasto.',
        ]);
    }

    private function assertPaymentTarget(int $companyId, string $method, ?int $walletId, ?int $bankAccountId): void
    {
        if ($method === 'cash') {
            $wallet = $walletId ? CashWallet::query()->whereKey($walletId)->first() : null;
            if (! $wallet || (int) $wallet->company_id !== $companyId) {
                throw ValidationException::withMessages([
                    'cash_wallet_id' => 'Elige una cartera de efectivo de la empresa.',
                ]);
            }

            return;
        }

        $account = $bankAccountId ? BankAccount::query()->whereKey($bankAccountId)->first() : null;
        if (! $account || (int) $account->company_id !== $companyId) {
            throw ValidationException::withMessages([
                'bank_account_id' => 'Elige una cuenta bancaria de la empresa.',
            ]);
        }
        if ($account->store_id) {
            $storeCompany = (int) Store::query()->whereKey($account->store_id)->value('company_id');
            if ($storeCompany !== $companyId) {
                throw ValidationException::withMessages([
                    'bank_account_id' => 'Elige una cuenta bancaria de la empresa.',
                ]);
            }
        }
    }

    private function createExpense(
        User $actor,
        Employee $employee,
        WorkforceHourSettlement $settlement,
        int $storeId,
        string $method,
        ?int $walletId,
        ?int $bankAccountId,
        string $paidOn,
        string $amount,
        string $notes,
    ): FinancialEntry {
        $concept = 'Pago de horas adicionales — '.$employee->full_name;
        $entry = FinancialEntry::query()->create([
            'company_id' => $employee->company_id,
            'date' => $paidOn,
            'reporting_month' => substr($paidOn, 0, 7),
            'store_id' => $storeId,
            'type' => 'expense',
            'concept' => $concept,
            'amount' => $amount,
            'expense_amount' => $amount,
            'total_amount' => $amount,
            'paid_amount' => $amount,
            'payment_date' => $paidOn,
            'status' => 'pagado',
            'expense_category' => $this->sueldosCategory((int) $employee->company_id),
            'expense_source' => 'hour_settlement',
            'expense_payment_method' => $method,
            'expense_concept' => $concept,
            'notes' => json_encode([
                'source' => 'hour_settlement',
                'settlement_id' => $settlement->id,
                'settlement_uuid' => $settlement->uuid,
                'employee_id' => $employee->id,
                'seconds' => $settlement->seconds,
                'hourly_rate' => $settlement->hourly_rate,
                'cash_wallet_id' => $walletId,
                'bank_account_id' => $bankAccountId,
                'notes' => $notes !== '' ? $notes : null,
            ], JSON_UNESCAPED_UNICODE),
            'created_by' => $actor->id,
        ]);

        if ($method === 'cash') {
            CashWalletExpense::query()->create([
                'cash_wallet_id' => $walletId,
                'financial_entry_id' => $entry->id,
                'amount' => $amount,
            ]);
        }

        return $entry;
    }

    private function sueldosCategory(int $companyId): string
    {
        if (! Schema::hasTable('expense_categories')) {
            return 'sueldos';
        }

        $name = ExpenseCategory::query()
            ->where('company_id', $companyId)
            ->whereRaw('lower(name) = ?', ['sueldos'])
            ->value('name');

        return $name ? (string) $name : 'sueldos';
    }

    private function findByKey(int $companyId, string $key): ?WorkforceHourSettlement
    {
        return WorkforceHourSettlement::query()
            ->where('company_id', $companyId)
            ->where('idempotency_key', $key)
            ->first();
    }

    private function assertSameRequest(WorkforceHourSettlement $existing, int $employeeId, string $hash): WorkforceHourSettlement
    {
        if ((int) $existing->employee_id !== $employeeId || ! hash_equals((string) $existing->request_hash, $hash)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Esta referencia ya se usó en otro pago.',
            ]);
        }

        return $existing->load('lines');
    }

    /**
     * @param  list<array{decision_id: int, seconds: int}>  $lines
     */
    private function requestHash(
        int $employeeId,
        array $lines,
        string $rate,
        string $method,
        ?int $walletId,
        ?int $bankAccountId,
        int $storeId,
        string $paidOn,
    ): string {
        $normalized = $lines;
        usort($normalized, fn ($a, $b) => $a['decision_id'] <=> $b['decision_id']);

        return hash('sha256', json_encode([
            'employee_id' => $employeeId,
            'lines' => $normalized,
            'hourly_rate' => $rate,
            'payment_method' => $method,
            'cash_wallet_id' => $walletId,
            'bank_account_id' => $bankAccountId,
            'store_id' => $storeId,
            'paid_on' => $paidOn,
        ]));
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;

        return $sqlState === '23000' || str_contains(strtolower($e->getMessage()), 'unique');
    }
}
