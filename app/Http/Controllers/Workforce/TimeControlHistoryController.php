<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\TimeControlReviewInboxService;
use App\Support\Workforce\TimeControlNav;
use App\Workforce\CorrectionStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * Subpestaña Historial: validaciones confirmadas, correcciones y bandeja de pendientes.
 */
class TimeControlHistoryController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly SchedulePlanService $plans,
        private readonly TimeControlReviewInboxService $inbox,
    ) {
        $this->middleware(function ($request, $next) {
            $user = $request->user();
            abort_unless(
                $user && $user->hasAnyPermission([
                    'hr.workforce_punches.view',
                    'hr.workforce_validations.view',
                ]),
                403
            );

            return $next($request);
        });
    }

    public function index(Request $request): View
    {
        $stores = $this->storesForCurrentUser()->sortBy('name')->values();
        $storeId = $this->resolveStoreId($request, $stores);
        $store = Store::query()->findOrFail($storeId);

        $weekParam = $request->input('week', $request->input('date_from'));
        $weekStart = $weekParam
            ? CarbonImmutable::parse($weekParam, 'Europe/Madrid')
            : CarbonImmutable::now('Europe/Madrid');
        [$start, $end] = $this->plans->weekBounds($weekStart);

        if ($request->filled('date_from')) {
            $start = CarbonImmutable::parse($request->input('date_from'), 'Europe/Madrid')->startOfDay();
        }
        if ($request->filled('date_to')) {
            $end = CarbonImmutable::parse($request->input('date_to'), 'Europe/Madrid')->endOfDay();
        }

        $employeeId = $request->filled('employee_id') ? (int) $request->input('employee_id') : null;
        $type = $request->input('type', 'all');
        $status = $request->input('status');

        $entries = $this->buildHistoryEntries(
            (int) $store->company_id,
            (int) $store->id,
            $start,
            $end,
            $employeeId,
            $type,
            $status,
        );

        $pendingCount = $this->inbox->pendingCount((int) $store->company_id, (int) $store->id);

        $employees = Employee::query()
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $store->id))
            ->orderBy('full_name')
            ->get(['id', 'full_name']);

        return view('workforce.admin.time-control.history', [
            'store' => $store,
            'stores' => $stores,
            'weekStart' => $start->startOfWeek(CarbonImmutable::MONDAY),
            'weekEnd' => $end,
            'prevWeek' => $start->startOfWeek(CarbonImmutable::MONDAY)->subWeek()->toDateString(),
            'nextWeek' => $start->startOfWeek(CarbonImmutable::MONDAY)->addWeek()->toDateString(),
            'weekNumber' => (int) $start->startOfWeek(CarbonImmutable::MONDAY)->isoWeek(),
            'dateFrom' => $start->toDateString(),
            'dateTo' => $end->toDateString(),
            'employees' => $employees,
            'employeeId' => $employeeId,
            'typeFilter' => $type,
            'statusFilter' => $status,
            'entries' => $entries,
            'pendingCount' => $pendingCount,
            'canExport' => $request->user()->hasPermission('hr.workforce_reports.export'),
            'canViewPending' => $request->user()->hasAnyPermission([
                'hr.workforce_punches.view',
                'hr.workforce_validations.view',
            ]),
            'activeTab' => TimeControlNav::TAB_HISTORIAL,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildHistoryEntries(
        int $companyId,
        int $storeId,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?int $employeeId,
        string $type,
        ?string $status,
    ): array {
        $entries = [];

        if (in_array($type, ['all', 'validation'], true) && Schema::hasTable('workforce_workday_validations')) {
            $q = WorkforceWorkdayValidation::query()
                ->with(['employee:id,full_name', 'reconciler:id,name'])
                ->where('company_id', $companyId)
                ->where('store_id', $storeId)
                ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
                ->when($employeeId, fn ($qq) => $qq->where('employee_id', $employeeId))
                ->when($status && in_array($status, ValidationStatus::all(), true), fn ($qq) => $qq->where('status', $status))
                ->when($type === 'validation' && ! $status, fn ($qq) => $qq->whereIn('status', [
                    ValidationStatus::RECONCILED,
                    ValidationStatus::REOPENED,
                    ValidationStatus::WITH_DIFFERENCES,
                ]))
                ->orderByDesc('work_date')
                ->orderByDesc('updated_at')
                ->limit(200);

            foreach ($q->get() as $v) {
                $plannedSnap = $v->planned_snapshot['intervals'] ?? [];
                $planned = $this->intervalLabel(is_array($plannedSnap) ? $plannedSnap : []);
                $validated = $this->intervalLabel($v->proposal_intervals ?? []);
                $flags = $v->incident_flags ?? [];
                $manual = in_array('manual_confirmation_without_punches', $flags, true);
                $nonWorking = in_array('confirmed_non_working_day', $flags, true);
                $statusLabel = ValidationStatus::label((string) $v->status);
                if ($manual) {
                    $statusLabel = 'Confirmación manual sin fichajes';
                } elseif ($nonWorking) {
                    $statusLabel = 'Día no laboral confirmado';
                }

                $reason = null;
                if (is_string($v->notes) && preg_match('/Motivo:\s*(.+)$/mu', $v->notes, $m)) {
                    $reason = trim($m[1]);
                } elseif ($v->notes) {
                    $reason = $v->notes;
                }

                $entries[] = [
                    'kind' => 'validation',
                    'id' => (int) $v->id,
                    'employee_name' => $v->employee?->full_name ?? '—',
                    'employee_id' => (int) $v->employee_id,
                    'work_date' => $v->work_date?->toDateString(),
                    'planned_label' => $planned,
                    'punched_label' => $manual || $nonWorking ? 'Sin registros' : '—',
                    'validated_label' => $validated,
                    'breaks_label' => $this->breaksLabel($v->proposal_breaks ?? []),
                    'actor' => $v->reconciler?->name,
                    'acted_at' => optional($v->reconciled_at ?? $v->updated_at)?->timezone('Europe/Madrid')->format('d/m/Y H:i'),
                    'status' => (string) $v->status,
                    'status_label' => $statusLabel,
                    'reason' => $reason,
                    'url' => route('workforce.validations.index', [
                        'store_id' => $storeId,
                        'week' => CarbonImmutable::parse($v->work_date)->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
                        'employee_id' => $v->employee_id,
                        'day' => $v->work_date?->toDateString(),
                        'focus_workday' => $v->workday_id,
                    ]),
                ];
            }
        }

        if (in_array($type, ['all', 'correction'], true) && Schema::hasTable('workforce_punch_corrections')) {
            $cq = WorkforcePunchCorrection::query()
                ->with(['employee:id,full_name', 'requester:id,name', 'reviewer:id,name', 'workday'])
                ->where('company_id', $companyId)
                ->where('store_id', $storeId)
                ->whereBetween('created_at', [$start->startOfDay(), $end->endOfDay()])
                ->when($employeeId, fn ($qq) => $qq->where('employee_id', $employeeId))
                ->when($status && in_array($status, [
                    CorrectionStatus::PENDING, CorrectionStatus::APPROVED, CorrectionStatus::REJECTED,
                ], true), fn ($qq) => $qq->where('status', $status))
                ->orderByDesc('created_at')
                ->limit(200);

            foreach ($cq->get() as $c) {
                $workDate = $c->workday?->opened_at
                    ? CarbonImmutable::parse($c->workday->opened_at)->timezone('Europe/Madrid')->toDateString()
                    : optional($c->created_at)->timezone('Europe/Madrid')->toDateString();
                $entries[] = [
                    'kind' => 'correction',
                    'id' => (int) $c->id,
                    'employee_name' => $c->employee?->full_name ?? '—',
                    'employee_id' => (int) $c->employee_id,
                    'work_date' => $workDate,
                    'planned_label' => '—',
                    'punched_label' => $c->original_type ? (string) $c->original_type : '—',
                    'validated_label' => $c->corrected_type ? (string) $c->corrected_type : '—',
                    'breaks_label' => '—',
                    'actor' => $c->reviewer?->name ?? $c->requester?->name,
                    'acted_at' => optional($c->reviewed_at ?? $c->created_at)?->timezone('Europe/Madrid')->format('d/m/Y H:i'),
                    'status' => (string) $c->status,
                    'status_label' => CorrectionStatus::label((string) $c->status),
                    'reason' => $c->reason,
                    'url' => route('workforce.corrections.show', $c),
                ];
            }
        }

        usort($entries, function ($a, $b) {
            return strcmp((string) ($b['work_date'] ?? ''), (string) ($a['work_date'] ?? ''))
                ?: strcmp((string) ($b['acted_at'] ?? ''), (string) ($a['acted_at'] ?? ''));
        });

        return $entries;
    }

    /**
     * @param  list<array<string, mixed>>|null  $intervals
     */
    private function intervalLabel(?array $intervals): string
    {
        if (! $intervals) {
            return '—';
        }
        $parts = [];
        foreach ($intervals as $iv) {
            $s = $iv['start_label'] ?? $iv['start'] ?? $iv['starts_at'] ?? null;
            $e = $iv['end_label'] ?? $iv['end'] ?? $iv['ends_at'] ?? null;
            if (is_string($s) && strlen($s) > 5) {
                try {
                    $s = CarbonImmutable::parse($s)->timezone('Europe/Madrid')->format('H:i');
                } catch (\Throwable) {
                }
            }
            if (is_string($e) && strlen($e) > 5) {
                try {
                    $e = CarbonImmutable::parse($e)->timezone('Europe/Madrid')->format('H:i');
                } catch (\Throwable) {
                }
            }
            if ($s || $e) {
                $parts[] = ($s ?: '—').'–'.($e ?: '—');
            }
        }

        return $parts !== [] ? implode(' · ', $parts) : '—';
    }

    /**
     * @param  list<array<string, mixed>>|null  $breaks
     */
    private function breaksLabel(?array $breaks): string
    {
        if (! $breaks) {
            return '—';
        }
        $mins = 0;
        foreach ($breaks as $b) {
            $mins += (int) ($b['minutes'] ?? $b['planned_break_minutes'] ?? 0);
        }

        return $mins > 0 ? $mins.' min' : '—';
    }

    private function resolveStoreId(Request $request, $stores): int
    {
        $requested = $request->filled('store_id') ? (int) $request->input('store_id') : null;
        if ($requested) {
            $user = auth()->user();
            if ($user && ! $user->canAccessStore($requested)) {
                abort(403);
            }
        }
        $enforced = $this->enforcedStoreIdForCreate($requested);
        if ($enforced) {
            return $enforced;
        }
        if ($requested) {
            return $requested;
        }
        $first = $stores->first();
        abort_unless($first, 404);

        return (int) $first->id;
    }
}
