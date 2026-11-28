<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\CashWalletController;
use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\CashWallet;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforceHourSettlement;
use App\Models\WorkforceAdditionalHourCase;
use App\Models\WorkforceAdditionalHourDecision;
use App\Models\WorkforceHourBankAccount;
use App\Models\WorkforceHourBankMovement;
use App\Models\WorkforceHourBankReservation;
use App\Services\Workforce\AdditionalHourAuthorizationService;
use App\Services\Workforce\AdditionalHourClassificationService;
use App\Services\Workforce\HourBankService;
use App\Services\Workforce\HourSettlementService;
use App\Services\Workforce\ScheduleCompensationService;
use App\Workforce\AdditionalHourCaseStatus;
use App\Workforce\AdditionalHourClassification;
use App\Workforce\AdditionalHourDecisionType;
use App\Workforce\HourBankReservationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpException;

class HourBankController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly HourBankService $hourBank,
        private readonly AdditionalHourClassificationService $classification,
        private readonly AdditionalHourAuthorizationService $authorization,
        private readonly ScheduleCompensationService $compensations,
        private readonly HourSettlementService $settlements,
    ) {
        $this->middleware(function ($request, $next) {
            $user = $request->user();
            abort_unless(
                $user
                && (
                    $user->hasPermission('hr.workforce_hour_bank.view')
                    || $user->hasPermission('hr.workforce_additional_hours.view')
                ),
                403
            );

            return $next($request);
        })->only(['index', 'show']);
        $this->middleware('permission:hr.workforce_hour_bank.credit')->only(['classify', 'credit']);
        $this->middleware('permission:hr.workforce_hour_bank.reserve')->only(['reserve', 'release']);
        $this->middleware('permission:hr.workforce_hour_bank.consume')->only(['consume', 'confirmEnjoyment']);
        $this->middleware('permission:hr.workforce_hour_bank.adjust')->only(['adjust']);
        $this->middleware('permission:hr.workforce_hour_bank.settle')->only(['pay']);
        $this->middleware('permission:hr.workforce_additional_hours.authorize')->only(['recognize', 'rejectCase']);
    }

    public function index(Request $request): View
    {
        $companyId = (int) ($this->currentCompanyId() ?? 0);
        abort_unless($companyId > 0, 403);

        $storeId = $request->filled('store_id') ? (int) $request->input('store_id') : null;
        if ($storeId) {
            $this->authorizeStoreAccess($storeId);
        }

        $user = $request->user();
        $allowedStoreIds = collect($user->getAllowedStoreIds())->map(fn ($id) => (int) $id);
        $isFullAccess = $user->isAdmin() || $user->isSuperAdmin() || $allowedStoreIds->isEmpty();

        $employees = Employee::query()
            ->where('company_id', $companyId)
            ->with(['stores:id,name'])
            ->orderBy('full_name')
            ->get()
            ->filter(function (Employee $employee) use ($storeId, $allowedStoreIds, $isFullAccess) {
                $ids = $employee->stores->pluck('id')->map(fn ($id) => (int) $id);
                if ($storeId && ! $ids->contains($storeId) && $ids->isNotEmpty()) {
                    return false;
                }
                if ($isFullAccess) {
                    return true;
                }
                if ($ids->isEmpty()) {
                    return true;
                }

                return $ids->every(fn ($id) => $allowedStoreIds->contains($id))
                    || $ids->intersect($allowedStoreIds)->isNotEmpty();
            })
            ->values();

        $pendingByEmployee = WorkforceAdditionalHourCase::query()
            ->where('company_id', $companyId)
            ->whereIn('status', [
                AdditionalHourCaseStatus::PENDING_REVIEW,
                AdditionalHourCaseStatus::IN_REVIEW,
            ])
            ->where('candidate_seconds', '>', 0)
            ->get(['employee_id', 'candidate_seconds'])
            ->groupBy('employee_id')
            ->map(fn ($cases) => (int) $cases->sum('candidate_seconds'));

        $rows = $employees->map(function (Employee $employee) use ($companyId, $pendingByEmployee) {
            $balance = $this->hourBank->balanceFor($companyId, (int) $employee->id);
            $account = WorkforceHourBankAccount::query()
                ->where('company_id', $companyId)
                ->where('employee_id', $employee->id)
                ->first();

            return [
                'employee' => $employee,
                'account' => $account,
                'balance' => $balance,
                'pending_seconds' => (int) $pendingByEmployee->get($employee->id, 0),
                'stores' => $employee->stores->pluck('name')->implode(', '),
            ];
        })->filter(fn (array $row) => $row['balance']['total_seconds'] > 0
            || $row['balance']['credited_seconds'] > 0
            || $row['balance']['consumed_seconds'] > 0
            || $row['pending_seconds'] > 0
            || $row['account'] !== null
            || $request->boolean('all'));

        if (! $request->boolean('all') && $rows->isEmpty()) {
            // Mostrar empleados aunque sin saldo para facilitar altas.
            $rows = $employees->take(50)->map(function (Employee $employee) use ($companyId, $pendingByEmployee) {
                return [
                    'employee' => $employee,
                    'account' => null,
                    'balance' => $this->hourBank->balanceFor($companyId, (int) $employee->id),
                    'pending_seconds' => (int) $pendingByEmployee->get($employee->id, 0),
                    'stores' => $employee->stores->pluck('name')->implode(', '),
                ];
            });
        }

        $stores = Store::query()
            ->where('company_id', $companyId)
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('workforce.admin.hour-bank.index', [
            'rows' => $rows,
            'stores' => $stores,
            'storeId' => $storeId,
            'showAll' => $request->boolean('all'),
            'canCredit' => $user->hasPermission('hr.workforce_hour_bank.credit'),
            'canReserve' => $user->hasPermission('hr.workforce_hour_bank.reserve'),
            'canAuthorize' => $user->hasPermission('hr.workforce_additional_hours.authorize'),
        ]);
    }

    public function show(Request $request, Employee $employee): View
    {
        $companyId = (int) ($this->currentCompanyId() ?? 0);
        abort_unless((int) $employee->company_id === $companyId, 404);
        $this->assertEmployeeStoreAccess($request, $employee);

        $account = $this->hourBank->ensureAccount($companyId, (int) $employee->id);
        $balance = $this->hourBank->balanceForAccount($account);

        $movements = WorkforceHourBankMovement::query()
            ->with(['actor:id,name', 'store:id,name'])
            ->where('account_id', $account->id)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $reservations = WorkforceHourBankReservation::query()
            ->with(['createdByUser:id,name', 'store:id,name'])
            ->where('account_id', $account->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $creditableDecisions = WorkforceAdditionalHourDecision::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employee->id)
            ->whereIn('decision_type', [
                AdditionalHourDecisionType::AUTHORIZE,
                AdditionalHourDecisionType::AUTHORIZE_PARTIAL,
            ])
            ->where('authorized_seconds', '>', 0)
            ->orderByDesc('decided_at')
            ->limit(30)
            ->get()
            ->map(function (WorkforceAdditionalHourDecision $decision) {
                $credited = $this->hourBank->creditedSecondsForDecision((int) $decision->id);

                return [
                    'decision' => $decision,
                    'credited_seconds' => $credited,
                    'remaining_seconds' => max(0, (int) $decision->authorized_seconds - $credited),
                    'needs_classification' => $decision->classified_at === null
                        || (string) $decision->classification === AdditionalHourClassification::PENDING,
                ];
            })
            ->filter(fn (array $row) => $row['remaining_seconds'] > 0 || $row['needs_classification'])
            ->values();

        $rules = $this->classification->hourBankRules($companyId);
        $user = $request->user();
        $canSettle = $user->hasPermission('hr.workforce_hour_bank.settle')
            && $user->hasPermission('financial.expenses.create');
        $payableLines = $this->settlements->payableLines($companyId, (int) $employee->id);
        $settlementHistory = WorkforceHourSettlement::query()
            ->where('employee_id', $employee->id)
            ->orderByDesc('paid_on')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $pendingCases = WorkforceAdditionalHourCase::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employee->id)
            ->whereIn('status', [
                AdditionalHourCaseStatus::PENDING_REVIEW,
                AdditionalHourCaseStatus::IN_REVIEW,
            ])
            ->where('candidate_seconds', '>', 0)
            ->orderByDesc('period_key')
            ->get();

        $openReservations = $reservations
            ->where('status', HourBankReservationStatus::RESERVED)
            ->map(function (WorkforceHourBankReservation $reservation) {
                return [
                    'reservation' => $reservation,
                    'enjoyment' => $reservation->source === 'schedule_publish'
                        ? $this->compensations->enjoymentStatus($reservation)
                        : 'manual',
                ];
            })
            ->values();

        $cashWallets = $canSettle && Schema::hasTable('cash_wallets')
            ? CashWallet::query()->orderBy('name')->get(['id', 'name'])
            : collect();

        return view('workforce.admin.hour-bank.show', [
            'employee' => $employee->load('stores:id,name'),
            'account' => $account,
            'balance' => $balance,
            'movements' => $movements,
            'reservations' => $reservations,
            'creditableDecisions' => $creditableDecisions,
            'eligibleClassifications' => $rules['eligible_classifications'],
            'conversionFactor' => $rules['conversion_factor'],
            'canCredit' => $request->user()->hasPermission('hr.workforce_hour_bank.credit'),
            'canReserve' => $request->user()->hasPermission('hr.workforce_hour_bank.reserve'),
            'canConsume' => $request->user()->hasPermission('hr.workforce_hour_bank.consume'),
            'canAdjust' => $request->user()->hasPermission('hr.workforce_hour_bank.adjust'),
            'canAuthorize' => $request->user()->hasPermission('hr.workforce_additional_hours.authorize'),
            'canSettle' => $canSettle,
            'payableLines' => $payableLines,
            'bankAvailableSeconds' => $balance['available_seconds'],
            'settlementHistory' => $settlementHistory,
            'cashWallets' => $cashWallets,
            'cashWalletBalances' => $this->cashWalletBalanceCents($cashWallets),
            'bankAccounts' => $canSettle && Schema::hasTable('bank_accounts')
                ? BankAccount::query()->orderBy('bank_name')->get(['id', 'bank_name', 'iban', 'store_id'])
                : collect(),
            'pendingCases' => $pendingCases,
            'openReservations' => $openReservations,
            'classificationOptions' => $this->classification->classificationOptions($employee, $companyId),
            'nonCompensableDecisions' => WorkforceAdditionalHourDecision::query()
                ->where('company_id', $companyId)
                ->where('employee_id', $employee->id)
                ->where('compensation_eligible', false)
                ->whereNotNull('classified_at')
                ->where('classification', '!=', AdditionalHourClassification::PENDING)
                ->orderByDesc('classified_at')
                ->limit(20)
                ->get(),
        ]);
    }

    public function pay(Request $request, Employee $employee): RedirectResponse
    {
        $companyId = (int) ($this->currentCompanyId() ?? 0);
        abort_unless((int) $employee->company_id === $companyId, 404);
        $this->assertEmployeeStoreAccess($request, $employee);
        abort_unless(
            $request->user()->hasPermission('hr.workforce_hour_bank.settle')
            && $request->user()->hasPermission('financial.expenses.create'),
            403
        );

        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.decision_id' => ['required', 'integer'],
            'lines.*.minutes' => ['nullable', 'integer', 'min:0'],
            'hourly_rate' => ['required', 'string', 'max:16'],
            'payment_method' => ['required', 'in:cash,bank'],
            'cash_wallet_id' => ['nullable', 'integer'],
            'bank_account_id' => ['nullable', 'integer'],
            'store_id' => ['nullable', 'integer'],
            'paid_on' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'max:80'],
            'lock_version' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $settlement = $this->settlements->settle($request->user(), $employee, [
                'lines' => $data['lines'],
                'hourly_rate' => $data['hourly_rate'],
                'payment_method' => $data['payment_method'],
                'cash_wallet_id' => $data['cash_wallet_id'] ?? null,
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'store_id' => $data['store_id'] ?? null,
                'paid_on' => $data['paid_on'],
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => $data['idempotency_key'],
                'lock_version' => (int) $data['lock_version'],
            ]);
        } catch (HttpException $e) {
            if ($e->getStatusCode() === 409) {
                return back()->withErrors([
                    'lock_version' => 'La bolsa cambió. Recargue la ficha e inténtelo de nuevo.',
                ])->withInput();
            }
            throw $e;
        }

        $method = $settlement->payment_method === 'cash' ? 'efectivo' : 'banco';

        return redirect()
            ->route('workforce.hour-bank.show', $employee)
            ->with('status', 'Pago guardado en Sueldos ('.$method.').');
    }

    public function recognize(Request $request, WorkforceAdditionalHourCase $case): RedirectResponse
    {
        abort_unless((int) $case->company_id === (int) ($this->currentCompanyId() ?? 0), 404);
        $employee = Employee::query()->findOrFail($case->employee_id);
        $this->assertEmployeeStoreAccess($request, $employee);

        $data = $request->validate([
            'classification' => ['required', 'string', 'max:40'],
            'authorized_minutes' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'lock_version' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ]);

        $user = $request->user();
        $canCredit = $user->hasPermission('hr.workforce_hour_bank.credit');

        try {
            $result = DB::transaction(function () use ($case, $employee, $user, $data, $canCredit) {
                $lockedCase = WorkforceAdditionalHourCase::query()->whereKey($case->id)->lockForUpdate()->firstOrFail();
                $lock = (int) $data['lock_version'];
                $key = $data['idempotency_key'] ?? ('recognize:'.$lockedCase->id.':'.$lock);

                if ($lockedCase->status === AdditionalHourCaseStatus::PENDING_REVIEW) {
                    $this->authorization->startReview($lockedCase, $user, $data['reason'], $lock, $key.':review');
                    $lockedCase->refresh();
                    $lock = (int) $lockedCase->lock_version;
                }

                $candidate = (int) $lockedCase->candidate_seconds;
                $seconds = (int) round(((float) $data['authorized_minutes']) * 60);
                if (abs($seconds - $candidate) <= 30) {
                    $seconds = $candidate;
                }
                if ($seconds <= 0 || $seconds > $candidate) {
                    throw ValidationException::withMessages([
                        'authorized_minutes' => 'Los minutos deben ser mayores que cero y no superar las horas confirmadas.',
                    ]);
                }

                $decision = $this->authorization->authorize(
                    $lockedCase,
                    $user,
                    $seconds,
                    $data['reason'],
                    $seconds < $candidate,
                    $lock,
                    $key.':authorize',
                );

                $eligible = $this->classification->isEligibleClassification(
                    (int) $lockedCase->company_id,
                    $data['classification'],
                );
                $decision = $this->classification->classify(
                    $decision,
                    $user,
                    $data['classification'],
                    $eligible,
                    $data['reason'],
                );

                $credited = false;
                if ($eligible && $canCredit) {
                    $this->hourBank->creditFromDecision(
                        $decision->fresh(),
                        $user,
                        $seconds,
                        $data['reason'],
                        'credit:decision:'.$decision->id.':'.$seconds,
                    );
                    $credited = true;
                }

                return ['eligible' => $eligible, 'credited' => $credited];
            });
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (HttpException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        $status = match (true) {
            $result['credited'] => 'Horas reconocidas y acreditadas en la bolsa.',
            $result['eligible'] => 'Decisión registrada. El crédito queda pendiente de quien pueda acreditar en la bolsa.',
            default => 'Decisión registrada. Estas horas quedan identificadas y no entran en la bolsa.',
        };

        return redirect()
            ->route('workforce.hour-bank.show', $employee)
            ->with('status', $status);
    }

    public function rejectCase(Request $request, WorkforceAdditionalHourCase $case): RedirectResponse
    {
        abort_unless((int) $case->company_id === (int) ($this->currentCompanyId() ?? 0), 404);
        $employee = Employee::query()->findOrFail($case->employee_id);
        $this->assertEmployeeStoreAccess($request, $employee);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'lock_version' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $this->authorization->reject(
                $case,
                $request->user(),
                $data['reason'],
                (int) $data['lock_version'],
                $data['idempotency_key'] ?? null,
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (HttpException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return redirect()
            ->route('workforce.hour-bank.show', $employee)
            ->with('status', 'Horas rechazadas. No se han acreditado en la bolsa.');
    }

    public function confirmEnjoyment(Request $request, WorkforceHourBankReservation $reservation): RedirectResponse
    {
        abort_unless((int) $reservation->company_id === (int) ($this->currentCompanyId() ?? 0), 404);
        $employee = Employee::query()->findOrFail($reservation->employee_id);
        $this->assertEmployeeStoreAccess($request, $employee);

        $result = $this->compensations->tryConsumeAfterValidation($reservation, $request->user(), true);
        if ($result['consumed']) {
            return back()->with('status', 'Disfrute confirmado. Las horas reservadas pasan a compensadas.');
        }

        $message = match ($result['reason']) {
            'worked_more_than_planned' => 'No se consumen: se trabajó por encima de lo planificado. Libere la reserva si el descanso ya no aplica.',
            'no_reconciled_days' => 'Todavía no hay jornadas validadas de esa semana.',
            'needs_human_confirmation' => 'El disfrute sigue sin poder confirmarse.',
            default => 'Esta reserva no admite confirmación de disfrute.',
        };

        return back()->withErrors(['enjoyment' => $message]);
    }

    public function classify(Request $request, WorkforceAdditionalHourDecision $decision): RedirectResponse
    {
        abort_unless((int) $decision->company_id === (int) ($this->currentCompanyId() ?? 0), 404);
        $employee = Employee::query()->findOrFail($decision->employee_id);
        $this->assertEmployeeStoreAccess($request, $employee);

        $data = $request->validate([
            'classification' => ['required', 'string', 'max:40'],
            'compensation_eligible' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        try {
            $this->classification->classify(
                $decision,
                $request->user(),
                $data['classification'],
                $request->boolean('compensation_eligible'),
                $data['reason'],
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return back()->with('status', 'Clasificación registrada.');
    }

    public function credit(Request $request, WorkforceAdditionalHourDecision $decision): RedirectResponse
    {
        abort_unless((int) $decision->company_id === (int) ($this->currentCompanyId() ?? 0), 404);
        $employee = Employee::query()->findOrFail($decision->employee_id);
        $this->assertEmployeeStoreAccess($request, $employee);

        $data = $request->validate([
            'authorized_minutes' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'lock_version' => ['nullable', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);

        $seconds = (int) round(((float) $data['authorized_minutes']) * 60);

        try {
            $this->hourBank->creditFromDecision(
                $decision,
                $request->user(),
                $seconds,
                $data['reason'],
                $data['idempotency_key'] ?? null,
                isset($data['lock_version']) ? (int) $data['lock_version'] : null,
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (HttpException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return redirect()
            ->route('workforce.hour-bank.show', $employee)
            ->with('status', 'Horas acreditadas en la bolsa.');
    }

    public function reserve(Request $request, Employee $employee): RedirectResponse
    {
        abort_unless((int) $employee->company_id === (int) ($this->currentCompanyId() ?? 0), 404);
        $this->assertEmployeeStoreAccess($request, $employee);

        $data = $request->validate([
            'minutes' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'planned_on' => ['nullable', 'date'],
            'store_id' => ['nullable', 'integer'],
            'lock_version' => ['nullable', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);

        if (! empty($data['store_id'])) {
            $this->authorizeStoreAccess((int) $data['store_id']);
        }

        try {
            $this->hourBank->reserve(
                $employee,
                $request->user(),
                (int) round(((float) $data['minutes']) * 60),
                $data['reason'],
                ! empty($data['planned_on'])
                    ? CarbonImmutable::parse($data['planned_on'], 'Europe/Madrid')->startOfDay()
                    : null,
                isset($data['store_id']) ? (int) $data['store_id'] : null,
                $data['idempotency_key'] ?? null,
                isset($data['lock_version']) ? (int) $data['lock_version'] : null,
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (HttpException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return back()->with('status', 'Reserva registrada. Las horas siguen pendientes de disfrute.');
    }

    public function release(Request $request, WorkforceHourBankReservation $reservation): RedirectResponse
    {
        abort_unless((int) $reservation->company_id === (int) ($this->currentCompanyId() ?? 0), 404);
        $employee = Employee::query()->findOrFail($reservation->employee_id);
        $this->assertEmployeeStoreAccess($request, $employee);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'lock_version' => ['nullable', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $this->hourBank->release(
                $reservation,
                $request->user(),
                $data['reason'],
                $data['idempotency_key'] ?? null,
                isset($data['lock_version']) ? (int) $data['lock_version'] : null,
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (HttpException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return back()->with('status', 'Reserva liberada. El saldo vuelve a disponible.');
    }

    public function consume(Request $request, WorkforceHourBankReservation $reservation): RedirectResponse
    {
        abort_unless((int) $reservation->company_id === (int) ($this->currentCompanyId() ?? 0), 404);
        $employee = Employee::query()->findOrFail($reservation->employee_id);
        $this->assertEmployeeStoreAccess($request, $employee);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'evidence_summary' => ['required', 'string', 'min:3', 'max:1000'],
            'lock_version' => ['nullable', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $this->hourBank->consume(
                $reservation,
                $request->user(),
                $data['reason'],
                [
                    'summary' => $data['evidence_summary'],
                    'recorded_at' => now()->toIso8601String(),
                    'manual' => true,
                ],
                $data['idempotency_key'] ?? null,
                isset($data['lock_version']) ? (int) $data['lock_version'] : null,
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (HttpException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return back()->with('status', 'Consumo registrado con evidencia de disfrute.');
    }

    public function adjust(Request $request, Employee $employee): RedirectResponse
    {
        abort_unless((int) $employee->company_id === (int) ($this->currentCompanyId() ?? 0), 404);
        $this->assertEmployeeStoreAccess($request, $employee);

        $data = $request->validate([
            'minutes_delta' => ['required', 'numeric'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'lock_version' => ['nullable', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);

        $deltaSeconds = (int) round(((float) $data['minutes_delta']) * 60);
        if ($deltaSeconds === 0) {
            return back()->withErrors(['minutes_delta' => 'El ajuste no puede ser 0.']);
        }

        try {
            $this->hourBank->adjust(
                $employee,
                $request->user(),
                $deltaSeconds,
                $data['reason'],
                $data['idempotency_key'] ?? null,
                isset($data['lock_version']) ? (int) $data['lock_version'] : null,
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (HttpException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return back()->with('status', 'Rectificación auditada registrada.');
    }

    private function assertEmployeeStoreAccess(Request $request, Employee $employee): void
    {
        $user = $request->user();
        if ($user->isAdmin() || $user->isSuperAdmin()) {
            return;
        }

        $required = $employee->stores()->pluck('stores.id')->map(fn ($id) => (int) $id)->filter()->unique();
        if ($required->isEmpty()) {
            return;
        }

        $allowed = collect($user->getAllowedStoreIds())->map(fn ($id) => (int) $id);
        abort_unless($required->intersect($allowed)->isNotEmpty(), 403);
    }

    /**
     * Céntimos de saldo por cartera, con el cálculo ya usado en Control de efectivo.
     * Si falta alguna tabla del historial, no inventa un saldo.
     *
     * @param  \Illuminate\Support\Collection<int, CashWallet>  $wallets
     * @return array<int, int>
     */
    private function cashWalletBalanceCents($wallets): array
    {
        if ($wallets->isEmpty()) {
            return [];
        }

        foreach (['cash_withdrawals', 'cash_wallet_expenses', 'cash_wallet_transfers', 'transfers', 'financial_entries'] as $table) {
            if (! Schema::hasTable($table)) {
                return [];
            }
        }

        $calculator = app(CashWalletController::class);
        $balances = [];
        foreach ($wallets as $wallet) {
            $balances[(int) $wallet->id] = (int) round($calculator->calculateBalance($wallet) * 100);
        }

        return $balances;
    }
}
