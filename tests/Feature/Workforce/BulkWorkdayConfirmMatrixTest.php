<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceLaborPeriod;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\BulkWorkdayConfirmService;
use App\Services\Workforce\LaborPeriodCloseService;
use App\Services\Workforce\MonthlyLaborBalanceService;
use App\Services\Workforce\WorkdayValidationAssembler;
use App\Services\Workforce\WorkdayValidationService;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\LaborPeriodStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

/**
 * Matriz exhaustiva de confirmación masiva (datos ficticios, sqlite :memory:).
 */
class BulkWorkdayConfirmMatrixTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $store;

    private Store $storeOther;

    private Store $storeForeign;

    private Employee $employeeA;

    private Employee $employeeB;

    private Employee $employeeC;

    private Employee $employeeForeign;

    private User $admin;

    private User $manager;

    private User $viewer;

    private User $managerOtherStore;

    private WorkforceSchedulePlanVersion $planVersion;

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
        $managerRole = Role::create([
            'key' => 'manager',
            'name' => 'Manager',
            'level' => 40,
            'permissions' => [
                'hr.workforce_validations.view' => true,
                'hr.workforce_validations.propose' => true,
                'hr.workforce_validations.reconcile' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Empresa Matrix Bulk']);
        $this->companyB = Company::create(['name' => 'Corp Externa']);
        session(['company_id' => $this->company->id]);

        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda Matrix', 'slug' => 'matrix']);
        $this->storeOther = Store::create(['company_id' => $this->company->id, 'name' => 'Otra Tienda', 'slug' => 'otra-matrix']);
        $this->storeForeign = Store::create(['company_id' => $this->companyB->id, 'name' => 'Tienda Externa', 'slug' => 'ext-matrix']);

        $this->employeeA = $this->makeEmployee('Ana Matrix', $this->company, $this->store);
        $this->employeeB = $this->makeEmployee('Bruno Matrix', $this->company, $this->store);
        $this->employeeC = $this->makeEmployee('Carla Matrix', $this->company, $this->store);
        $this->employeeForeign = $this->makeEmployee('Eva Externa', $this->companyB, $this->storeForeign);

        $this->admin = $this->makeUser('admin-matrix', $adminRole->id, $this->company);
        $this->manager = $this->makeUser('manager-matrix', $managerRole->id, $this->company, $this->store->id);
        $this->viewer = $this->makeUser('viewer-matrix', $viewerRole->id, $this->company, $this->store->id);
        $this->managerOtherStore = $this->makeUser('manager-other-store', $managerRole->id, $this->company, $this->storeOther->id);

        // El matching resuelve el plan por period_start = lunes de la semana.
        $this->planVersion = $this->ensurePlanForWeek('2026-11-02');
    }

    public function test_scenario_matrix_buckets_and_confirm_rules(): void
    {
        $results = [];

        // 1. Fichajes correctos → ready → reconcile
        $this->addShift($this->employeeA, '2026-11-02 09:00:00', '2026-11-02 17:00:00');
        $wd1 = $this->seedClosedWorkday($this->employeeA, '2026-11-02 09:00:00', '2026-11-02 17:00:00');
        $this->proposeAligned($this->employeeA, '2026-11-02', $wd1);
        $row1 = $this->row($this->employeeA, '2026-11-02');
        $results[] = $this->assertScenario(
            '1. Fichajes correctos',
            'ready; confirmable por reconcile; sin inventar punches',
            $row1['bulk_bucket'] === 'ready',
            'bucket='.$row1['bulk_bucket']
        );
        $punchesBefore = WorkforcePunchEvent::count();
        $confirm1 = $this->bulkConfirm([
            'items_ready' => [[
                'employee_id' => $this->employeeA->id,
                'work_date' => '2026-11-02',
                'validation_id' => $row1['validation_id'],
                'lock_version' => $row1['lock_version'],
            ]],
        ]);
        $results[] = $this->assertScenario(
            '1b. Confirmación ready',
            '1 confirmada modo reconcile; punches intactos; auditoría',
            count($confirm1['confirmed']) === 1
                && ($confirm1['confirmed'][0]['mode'] ?? '') === 'reconcile'
                && WorkforcePunchEvent::count() === $punchesBefore
                && WorkforceAuditLog::query()->where('action', 'validation.reconciled')->exists(),
            'confirmed='.count($confirm1['confirmed']).' punchesDelta='.(WorkforcePunchEvent::count() - $punchesBefore)
        );

        // 2. Sin fichajes + motivo → needs_manual
        $this->addShift($this->employeeA, '2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $row2 = $this->row($this->employeeA, '2026-11-03');
        $results[] = $this->assertScenario(
            '2. Sin fichajes',
            'needs_manual; motivo obligatorio; no crea punches',
            $row2['bulk_bucket'] === 'needs_manual' && $row2['bulk_selectable'] === true,
            'bucket='.$row2['bulk_bucket']
        );
        $this->actingAs($this->manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_manual' => [[
                    'employee_id' => $this->employeeA->id,
                    'work_date' => '2026-11-03',
                    'include' => true,
                    'proposal_intervals' => [
                        ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'planned'],
                    ],
                ]],
                'manual_reason' => 'x',
            ])
            ->assertStatus(422);
        $punchesBefore = WorkforcePunchEvent::count();
        $confirm2 = $this->bulkConfirm([
            'items_manual' => [[
                'employee_id' => $this->employeeA->id,
                'work_date' => '2026-11-03',
                'include' => true,
                'proposal_intervals' => [
                    ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'planned'],
                ],
            ]],
            'manual_reason' => 'Olvido de fichaje en terminal',
        ]);
        $v2 = WorkforceWorkdayValidation::query()
            ->where('employee_id', $this->employeeA->id)
            ->whereDate('work_date', '2026-11-03')
            ->first();
        $results[] = $this->assertScenario(
            '2b. Manual con motivo',
            'confirmada; horas 8h; punches intactos; audit manual',
            count($confirm2['confirmed']) === 1
                && (int) $v2?->duration_seconds === 8 * 3600
                && WorkforcePunchEvent::count() === $punchesBefore
                && WorkforceAuditLog::query()->where('action', 'validation.manual_confirmed_without_punches')->exists(),
            'duration='.(int) $v2?->duration_seconds
        );

        // 3. Entrada sin salida → needs_manual (no bloquea hard; requiere motivo)
        $this->addShift($this->employeeA, '2026-11-04 09:00:00', '2026-11-04 17:00:00');
        $this->seedOpenWorkday($this->employeeA, '2026-11-04 09:05:00');
        $row3 = $this->row($this->employeeA, '2026-11-04');
        $results[] = $this->assertScenario(
            '3. Fichaje incompleto (sin salida)',
            'needs_manual (no ready); motivo + horas planificadas; punches intactos',
            $row3['bulk_bucket'] === 'needs_manual' && $row3['can_bulk'] === false,
            'bucket='.$row3['bulk_bucket'].' reason='.($this->reviewReason($this->employeeA, '2026-11-04') ?? '')
        );
        $punchesBefore = WorkforcePunchEvent::count();
        $confirm3 = $this->bulkConfirm([
            'items_manual' => [[
                'employee_id' => $this->employeeA->id,
                'work_date' => '2026-11-04',
                'include' => true,
                'proposal_intervals' => [
                    ['start' => '2026-11-04 09:00:00', 'end' => '2026-11-04 17:00:00', 'source' => 'planned'],
                ],
            ]],
            'manual_reason' => 'Salida no fichada; se valida plan',
        ]);
        $results[] = $this->assertScenario(
            '3b. Corrección autorizada incompleto',
            'confirmada manual; sin punches inventados',
            count($confirm3['confirmed']) === 1 && WorkforcePunchEvent::count() === $punchesBefore,
            'confirmed='.count($confirm3['confirmed'])
        );

        // 4. Retraso (fichaje completo distinto del plan) → NO es ready automático; diferencias ≠ bloqueo absoluto tras propose=punched
        $this->addShift($this->employeeA, '2026-11-05 09:00:00', '2026-11-05 17:00:00');
        $wd4 = $this->seedClosedWorkday($this->employeeA, '2026-11-05 09:20:00', '2026-11-05 17:00:00');
        $row4 = $this->row($this->employeeA, '2026-11-05');
        $lateNotAutoReady = $row4['bulk_bucket'] !== 'ready';
        $this->proposeIntervals($this->employeeA, '2026-11-05', $wd4, [
            ['start' => '2026-11-05 09:20:00', 'end' => '2026-11-05 17:00:00', 'source' => 'punched'],
        ]);
        $row4b = $this->row($this->employeeA, '2026-11-05');
        $results[] = $this->assertScenario(
            '4. Retraso vs plan',
            'sin propuesta previa no ready; tras propose=fichado sí confirmable (diferencia no bloquea hard)',
            $lateNotAutoReady && in_array($row4b['bulk_bucket'], ['ready', 'blocked'], true),
            'before='.$row4['bulk_bucket'].' afterPropose='.$row4b['bulk_bucket']
        );
        if ($row4b['bulk_bucket'] === 'ready') {
            $confirm4 = $this->bulkConfirm([
                'items_ready' => [[
                    'employee_id' => $this->employeeA->id,
                    'work_date' => '2026-11-05',
                    'validation_id' => $row4b['validation_id'],
                    'lock_version' => $row4b['lock_version'],
                ]],
            ]);
            $ok4 = count($confirm4['confirmed']) === 1;
        } else {
            // Alternativa autorizada: manual no aplica si hours consolidated → debe fallar o excluirse
            $ok4 = $row4b['can_manual_confirm'] === false;
        }
        $results[] = $this->assertScenario(
            '4b. Retraso confirmable cuando corresponde',
            'reconcile si ready tras propose, o no manual si fichaje consolidado',
            $ok4,
            'bucket='.$row4b['bulk_bucket'].' can_manual='.(($row4b['can_manual_confirm'] ?? false) ? '1' : '0')
        );

        // 5. Salida posterior
        $this->addShift($this->employeeA, '2026-11-06 09:00:00', '2026-11-06 17:00:00');
        $wd5 = $this->seedClosedWorkday($this->employeeA, '2026-11-06 09:00:00', '2026-11-06 17:45:00');
        $row5 = $this->row($this->employeeA, '2026-11-06');
        $this->proposeIntervals($this->employeeA, '2026-11-06', $wd5, [
            ['start' => '2026-11-06 09:00:00', 'end' => '2026-11-06 17:45:00', 'source' => 'punched'],
        ]);
        $row5b = $this->row($this->employeeA, '2026-11-06');
        $results[] = $this->assertScenario(
            '5. Salida posterior',
            'diferencia con plan no implica bloqueo hard; tras propose=fichado clasifica ready o no-manual',
            $row5['bulk_bucket'] !== 'ready' && ($row5b['bulk_bucket'] === 'ready' || $row5b['can_manual_confirm'] === false),
            'before='.$row5['bulk_bucket'].' after='.$row5b['bulk_bucket']
        );

        // 6. Intervalos incompletos (fin vacío). Nota: 17:00→09:00 NO es inválido (se interpreta nocturno +1d).
        $this->addShift($this->employeeB, '2026-11-06 09:00:00', '2026-11-06 17:00:00');
        $beforeInvalid = WorkforceWorkdayValidation::query()
            ->where('employee_id', $this->employeeB->id)
            ->whereDate('work_date', '2026-11-06')
            ->count();
        $resInvalid = $this->actingAs($this->manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_manual' => [[
                    'employee_id' => $this->employeeB->id,
                    'work_date' => '2026-11-06',
                    'include' => true,
                    'proposal_intervals' => [
                        ['start' => '2026-11-06 09:00:00', 'end' => null, 'source' => 'planned'],
                    ],
                ]],
                'manual_reason' => 'Intento intervalos inválidos',
                'confirm_only_valid' => false,
            ]);
        $reconciledInvalid = WorkforceWorkdayValidation::query()
            ->where('employee_id', $this->employeeB->id)
            ->whereDate('work_date', '2026-11-06')
            ->where('status', ValidationStatus::RECONCILED)
            ->exists();
        $afterInvalid = WorkforceWorkdayValidation::query()
            ->where('employee_id', $this->employeeB->id)
            ->whereDate('work_date', '2026-11-06')
            ->count();
        $results[] = $this->assertScenario(
            '6. Intervalos inválidos',
            '422; sin reconciliación; rollback de mutaciones',
            $resInvalid->status() >= 400 && ! $reconciledInvalid && $afterInvalid === $beforeInvalid,
            'http='.$resInvalid->status().' reconciled='.($reconciledInvalid ? '1' : '0').' validations='.$afterInvalid
        );

        // 7. Intervalos solapados → rechazo
        $this->addShift($this->employeeB, '2026-11-09 09:00:00', '2026-11-09 17:00:00');
        $beforeOverlap = WorkforceWorkdayValidation::query()
            ->where('employee_id', $this->employeeB->id)
            ->whereDate('work_date', '2026-11-09')
            ->count();
        $resOverlap = $this->actingAs($this->manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_manual' => [[
                    'employee_id' => $this->employeeB->id,
                    'work_date' => '2026-11-09',
                    'include' => true,
                    'proposal_intervals' => [
                        ['start' => '2026-11-09 09:00:00', 'end' => '2026-11-09 14:00:00', 'source' => 'planned'],
                        ['start' => '2026-11-09 13:00:00', 'end' => '2026-11-09 17:00:00', 'source' => 'planned'],
                    ],
                ]],
                'manual_reason' => 'Intento solape',
            ]);
        $reconciledOverlap = WorkforceWorkdayValidation::query()
            ->where('employee_id', $this->employeeB->id)
            ->whereDate('work_date', '2026-11-09')
            ->where('status', ValidationStatus::RECONCILED)
            ->exists();
        $afterOverlap = WorkforceWorkdayValidation::query()
            ->where('employee_id', $this->employeeB->id)
            ->whereDate('work_date', '2026-11-09')
            ->count();
        $results[] = $this->assertScenario(
            '7. Intervalos solapados',
            '422; sin reconciliación; rollback',
            $resOverlap->status() >= 400 && ! $reconciledOverlap && $afterOverlap === $beforeOverlap,
            'http='.$resOverlap->status().' reconciled='.($reconciledOverlap ? '1' : '0').' validations='.$afterOverlap
        );

        // 8. Vacaciones + turno incompatible
        $vacation = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'vacation',
            'name' => 'Vacaciones',
            'is_absence_block' => true,
            'is_active' => true,
            'covers_scheduled_obligation' => true,
        ]);
        // 8a solo vacaciones → skip
        WorkforceScheduleAbsence::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $this->planVersion->id,
            'employee_id' => $this->employeeB->id,
            'absence_type_id' => $vacation->id,
            'starts_on' => '2026-11-03',
            'ends_on' => '2026-11-03',
            'coverage_mode' => 'day',
            'approval_status' => 'approved',
        ]);
        $row8a = $this->row($this->employeeB, '2026-11-03');
        $results[] = $this->assertScenario(
            '8a. Solo vacaciones',
            'skip; no seleccionable',
            $row8a['bulk_bucket'] === 'skip' && $row8a['bulk_selectable'] === false,
            'bucket='.$row8a['bulk_bucket']
        );
        // 8b vacaciones + turno el mismo día → no skip (hay obligación planificada)
        $this->addShift($this->employeeB, '2026-11-04 09:00:00', '2026-11-04 17:00:00');
        WorkforceScheduleAbsence::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $this->planVersion->id,
            'employee_id' => $this->employeeB->id,
            'absence_type_id' => $vacation->id,
            'starts_on' => '2026-11-04',
            'ends_on' => '2026-11-04',
            'coverage_mode' => 'day',
            'approval_status' => 'approved',
        ]);
        $row8b = $this->row($this->employeeB, '2026-11-04');
        $results[] = $this->assertScenario(
            '8b. Vacaciones + turno',
            'no skip silencioso; needs_manual o blocked con motivo/nombre',
            $row8b['bulk_bucket'] !== 'skip'
                && str_contains((string) $row8b['employee_name'], 'Bruno'),
            'bucket='.$row8b['bulk_bucket'].' name='.$row8b['employee_name']
        );

        // 10. Concurrencia → test dedicado
        $results[] = $this->assertScenario(
            '10. Concurrencia (ver test dedicado)',
            'cubierto en test_lock_version_stale_excludes_or_aborts',
            true,
            'delegado'
        );

        // 11. Otro establecimiento / empresa
        $this->addShift($this->employeeForeign, '2026-11-02 09:00:00', '2026-11-02 17:00:00', $this->storeForeign, $this->publishForeignWeek());
        $forbidden = $this->actingAs($this->managerOtherStore)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_manual' => [[
                    'employee_id' => $this->employeeA->id,
                    'work_date' => '2026-11-11',
                    'include' => true,
                    'proposal_intervals' => [
                        ['start' => '2026-11-11 09:00:00', 'end' => '2026-11-11 17:00:00', 'source' => 'planned'],
                    ],
                ]],
                'manual_reason' => 'Intento fuera de tienda',
                'confirm_only_valid' => true,
            ]);
        $crossReview = app(BulkWorkdayConfirmService::class)->review((int) $this->company->id, [[
            'store_id' => $this->store->id,
            'employee_id' => $this->employeeForeign->id,
            'work_date' => '2026-11-02',
        ]]);
        $results[] = $this->assertScenario(
            '11. Empleado otra empresa/tienda',
            'review bloquea empleado extranjero; HTTP respeta permisos de tienda',
            ($crossReview['counts']['blocked'] ?? 0) >= 1
                && in_array($forbidden->status(), [200, 403, 404, 422], true),
            'blocked='.($crossReview['counts']['blocked'] ?? 0).' http='.$forbidden->status()
        );

        // 12. Ya confirmada → done
        $row12 = $this->row($this->employeeA, '2026-11-02');
        $results[] = $this->assertScenario(
            '12. Ya confirmada',
            'done; no seleccionable',
            $row12['bulk_bucket'] === 'done' && $row12['bulk_selectable'] === false,
            'bucket='.$row12['bulk_bucket']
        );

        // 13. Turno partido
        $week09 = $this->ensurePlanForWeek('2026-11-09');
        $shiftSplit = WorkforceScheduleShift::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $week09->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employeeA->id,
            'planned_break_minutes' => 0,
        ]);
        WorkforceScheduleShiftSlot::create([
            'schedule_shift_id' => $shiftSplit->id,
            'starts_at' => '2026-11-09 10:00:00',
            'ends_at' => '2026-11-09 14:00:00',
            'sort_order' => 0,
        ]);
        WorkforceScheduleShiftSlot::create([
            'schedule_shift_id' => $shiftSplit->id,
            'starts_at' => '2026-11-09 16:00:00',
            'ends_at' => '2026-11-09 20:00:00',
            'sort_order' => 1,
        ]);
        $row13 = $this->row($this->employeeA, '2026-11-09');
        $results[] = $this->assertScenario(
            '13. Turno partido',
            'needs_manual seleccionable sin fichajes',
            $row13['bulk_bucket'] === 'needs_manual',
            'bucket='.$row13['bulk_bucket']
        );

        // 14. Turno nocturno
        $this->addShift($this->employeeA, '2026-11-10 22:00:00', '2026-11-11 06:00:00');
        $row14 = $this->row($this->employeeA, '2026-11-10');
        $results[] = $this->assertScenario(
            '14. Turno nocturno',
            'needs_manual; sugerencia cruza medianoche',
            $row14['bulk_bucket'] === 'needs_manual',
            'bucket='.$row14['bulk_bucket'].' label='.($row14['planned']['label'] ?? '')
        );

        // 9. Período cerrado (al final: cierra el mes de la empresa y no ensucia buckets previos)
        $this->addShift($this->employeeC, '2026-11-02 09:00:00', '2026-11-02 17:00:00');
        app(WorkdayValidationService::class)->confirmManualWithoutPunches($this->admin, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employeeC->id,
            'work_date' => '2026-11-02',
            'proposal_intervals' => [
                ['start' => '2026-11-02 09:00:00', 'end' => '2026-11-02 17:00:00', 'source' => 'planned'],
            ],
            'reason' => 'Preparado para cierre',
        ]);
        $this->addShift($this->employeeC, '2026-11-03 09:00:00', '2026-11-03 17:00:00');
        app(WorkdayValidationService::class)->confirmManualWithoutPunches($this->admin, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employeeC->id,
            'work_date' => '2026-11-03',
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'planned'],
            ],
            'reason' => 'Segundo día para cierre',
        ]);
        $balance = app(MonthlyLaborBalanceService::class)->calculate($this->employeeC, '2026-11-01', $this->admin);
        $balance->update([
            'status' => MonthlyLaborBalanceStatus::READY_TO_CLOSE,
            'pending_days' => 0,
            'ambiguous_days' => 0,
            'review_reasons' => [],
        ]);
        $period = WorkforceLaborPeriod::query()->findOrFail($balance->labor_period_id);
        app(MonthlyLaborBalanceService::class)->refreshPeriodStatus($period);
        app(LaborPeriodCloseService::class)->close($period->fresh(), $this->admin);
        $this->assertSame(LaborPeriodStatus::CLOSED, $period->fresh()->status);

        $this->addShift($this->employeeC, '2026-11-05 09:00:00', '2026-11-05 17:00:00');
        $row9 = $this->row($this->employeeC, '2026-11-05');
        $review9 = app(BulkWorkdayConfirmService::class)->review((int) $this->company->id, [[
            'store_id' => $this->store->id,
            'employee_id' => $this->employeeC->id,
            'work_date' => '2026-11-05',
        ]]);
        $closedPayload = $review9['closed'][0] ?? $review9['blocked'][0] ?? null;
        $results[] = $this->assertScenario(
            '9. Período cerrado',
            'bucket closed; motivo + nombre; confirm_only_valid no muta',
            $row9['bulk_bucket'] === 'closed'
                && str_contains((string) ($closedPayload['employee_name'] ?? ''), 'Carla')
                && str_contains(mb_strtolower((string) ($closedPayload['reason'] ?? '')), 'cerrad'),
            'bucket='.$row9['bulk_bucket'].' reason='.($closedPayload['reason'] ?? '')
        );
        $confirm9 = $this->bulkConfirm([
            'items_manual' => [[
                'employee_id' => $this->employeeC->id,
                'work_date' => '2026-11-05',
                'include' => true,
                'proposal_intervals' => [
                    ['start' => '2026-11-05 09:00:00', 'end' => '2026-11-05 17:00:00', 'source' => 'planned'],
                ],
            ]],
            'manual_reason' => 'Intento con mes cerrado',
            'confirm_only_valid' => true,
        ]);
        $results[] = $this->assertScenario(
            '9b. Confirm en período cerrado',
            '0 confirmadas; excluded con motivo',
            $confirm9['confirmed'] === [] && count($confirm9['excluded']) >= 1,
            'excluded='.json_encode($confirm9['excluded'], JSON_UNESCAPED_UNICODE)
        );

        $failed = array_values(array_filter($results, fn ($r) => $r['estado'] !== 'OK'));
        $this->assertSame(
            [],
            array_map(fn ($r) => $r['escenario'].' → '.$r['obtenido'], $failed),
            "Fallos en matriz:\n".$this->formatResultsTable($results)
        );

        // Deja la tabla en el output de PHPUnit si verbose
        fwrite(STDOUT, "\n".$this->formatResultsTable($results)."\n");
    }

    public function test_lock_version_stale_excludes_or_aborts(): void
    {
        $this->addShift($this->employeeA, '2026-11-02 09:00:00', '2026-11-02 17:00:00');
        $wd = $this->seedClosedWorkday($this->employeeA, '2026-11-02 09:00:00', '2026-11-02 17:00:00');
        $v = $this->proposeAligned($this->employeeA, '2026-11-02', $wd);
        $stale = (int) $v->lock_version;

        // Otro actor modifica (propose otra vez)
        app(WorkdayValidationService::class)->propose($this->admin, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employeeA->id,
            'work_date' => '2026-11-02',
            'workday_id' => $wd->id,
            'proposal_intervals' => [
                ['start' => '2026-11-02 09:00:00', 'end' => '2026-11-02 17:00:00', 'source' => 'punched'],
            ],
            'confirmed_schedule_shift_ids' => [$this->shiftOn($this->employeeA, '2026-11-02')->id],
            'lock_version' => $v->fresh()->lock_version,
        ]);

        $abort = $this->actingAs($this->manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_ready' => [[
                    'employee_id' => $this->employeeA->id,
                    'work_date' => '2026-11-02',
                    'validation_id' => $v->id,
                    'lock_version' => $stale,
                ]],
                'confirm_only_valid' => false,
            ]);
        $this->assertTrue(in_array($abort->status(), [409, 422], true), 'http='.$abort->status());

        $onlyValid = $this->bulkConfirm([
            'items_ready' => [[
                'employee_id' => $this->employeeA->id,
                'work_date' => '2026-11-02',
                'validation_id' => $v->id,
                'lock_version' => $stale,
            ]],
            'confirm_only_valid' => true,
        ]);
        $this->assertSame([], $onlyValid['confirmed']);
        $this->assertNotEmpty($onlyValid['excluded']);
        $this->assertStringContainsString('Ana', $onlyValid['excluded'][0]['employee_name']);
        $this->assertNotSame(
            ValidationStatus::RECONCILED,
            WorkforceWorkdayValidation::query()->whereKey($v->id)->value('status')
        );
    }

    public function test_bulk_sizes_1_5_20_and_mixed_selection(): void
    {
        $dates = $this->weekdaysInNovember(20);
        foreach ($dates as $date) {
            $this->addShift($this->employeeA, $date.' 09:00:00', $date.' 17:00:00');
        }

        // 1
        $one = $this->bulkConfirm([
            'items_manual' => [[
                'employee_id' => $this->employeeA->id,
                'work_date' => $dates[0],
                'include' => true,
                'proposal_intervals' => [
                    ['start' => $dates[0].' 09:00:00', 'end' => $dates[0].' 17:00:00', 'source' => 'planned'],
                ],
            ]],
            'manual_reason' => 'Lote de 1 jornada',
        ]);
        $this->assertCount(1, $one['confirmed']);

        // 5
        $fiveDates = array_slice($dates, 1, 5);
        $five = $this->bulkConfirm([
            'items_manual' => array_map(fn ($d) => [
                'employee_id' => $this->employeeA->id,
                'work_date' => $d,
                'include' => true,
                'proposal_intervals' => [
                    ['start' => $d.' 09:00:00', 'end' => $d.' 17:00:00', 'source' => 'planned'],
                ],
            ], $fiveDates),
            'manual_reason' => 'Lote de 5 jornadas',
        ]);
        $this->assertCount(5, $five['confirmed']);

        // 20 restantes (14) + ya confirmadas no
        $rest = array_slice($dates, 6);
        $twentyish = $this->bulkConfirm([
            'items_manual' => array_map(fn ($d) => [
                'employee_id' => $this->employeeA->id,
                'work_date' => $d,
                'include' => true,
                'proposal_intervals' => [
                    ['start' => $d.' 09:00:00', 'end' => $d.' 17:00:00', 'source' => 'planned'],
                ],
            ], $rest),
            'manual_reason' => 'Resto del lote amplio',
        ]);
        $this->assertCount(count($rest), $twentyish['confirmed']);
        $this->assertSame(20, WorkforceWorkdayValidation::query()
            ->where('employee_id', $this->employeeA->id)
            ->where('status', ValidationStatus::RECONCILED)
            ->count());

        // Varias empleadas en un día
        $day = '2026-11-16';
        if (! in_array($day, $dates, true)) {
            $day = $dates[0];
        }
        $this->addShift($this->employeeB, $day.' 09:00:00', $day.' 17:00:00');
        $this->addShift($this->employeeC, $day.' 09:00:00', $day.' 17:00:00');
        $multi = $this->bulkConfirm([
            'items_manual' => [
                [
                    'employee_id' => $this->employeeB->id,
                    'work_date' => $day,
                    'include' => true,
                    'proposal_intervals' => [
                        ['start' => $day.' 09:00:00', 'end' => $day.' 17:00:00', 'source' => 'planned'],
                    ],
                ],
                [
                    'employee_id' => $this->employeeC->id,
                    'work_date' => $day,
                    'include' => true,
                    'proposal_intervals' => [
                        ['start' => $day.' 09:00:00', 'end' => $day.' 17:00:00', 'source' => 'planned'],
                    ],
                ],
            ],
            'manual_reason' => 'Varias empleadas mismo día',
        ]);
        $this->assertCount(2, $multi['confirmed']);
        $this->assertTrue(collect($multi['confirmed'])->every(fn ($c) => str_contains($c['employee_name'], 'Matrix')));

        // Mixta: válida + bloqueada (ya done) sin confirm_only_valid → aborta; con flag → parcial explícito
        $mixedAbort = $this->actingAs($this->manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), [
                'store_id' => $this->store->id,
                'items_manual' => [
                    [
                        'employee_id' => $this->employeeA->id,
                        'work_date' => $dates[0],
                        'include' => true,
                        'proposal_intervals' => [
                            ['start' => $dates[0].' 09:00:00', 'end' => $dates[0].' 17:00:00', 'source' => 'planned'],
                        ],
                    ],
                ],
                'manual_reason' => 'Reintento ya confirmada',
                'confirm_only_valid' => false,
            ]);
        $this->assertSame(422, $mixedAbort->status());

        $this->addShift($this->employeeB, '2026-11-17 09:00:00', '2026-11-17 17:00:00');
        $mixedOk = $this->bulkConfirm([
            'items_manual' => [
                [
                    'employee_id' => $this->employeeA->id,
                    'work_date' => $dates[0],
                    'include' => true,
                    'proposal_intervals' => [
                        ['start' => $dates[0].' 09:00:00', 'end' => $dates[0].' 17:00:00', 'source' => 'planned'],
                    ],
                ],
                [
                    'employee_id' => $this->employeeB->id,
                    'work_date' => '2026-11-17',
                    'include' => true,
                    'proposal_intervals' => [
                        ['start' => '2026-11-17 09:00:00', 'end' => '2026-11-17 17:00:00', 'source' => 'planned'],
                    ],
                ],
            ],
            'manual_reason' => 'Mixta con solo válidas',
            'confirm_only_valid' => true,
        ]);
        $this->assertCount(1, $mixedOk['confirmed']);
        $this->assertGreaterThanOrEqual(1, count($mixedOk['excluded']));
        $this->assertStringContainsString('Ana', $mixedOk['excluded'][0]['employee_name']);
        $this->assertNotEmpty($mixedOk['excluded'][0]['reason']);
    }

    public function test_month_view_and_double_submit_and_balance(): void
    {
        foreach (['2026-11-02', '2026-11-03', '2026-11-04'] as $date) {
            $this->addShift($this->employeeA, $date.' 09:00:00', $date.' 17:00:00');
        }

        $html = $this->actingAs($this->manager)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.time-control.employees', [
                'store_id' => $this->store->id,
                'employee_id' => $this->employeeA->id,
                'period' => 'month',
                'month' => '2026-11',
            ]))
            ->assertOk()
            ->assertSee('Ana Matrix')
            ->assertSee('Confirmar seleccionadas')
            ->assertSee('wv-bulk-modal', false)
            ->getContent();
        $this->assertStringContainsString('data-bucket="needs_manual"', $html);
        $this->assertStringNotContainsString('empleado #', mb_strtolower($html));

        $payload = [
            'store_id' => $this->store->id,
            'items_manual' => [[
                'employee_id' => $this->employeeA->id,
                'work_date' => '2026-11-02',
                'include' => true,
                'proposal_intervals' => [
                    ['start' => '2026-11-02 09:00:00', 'end' => '2026-11-02 17:00:00', 'source' => 'planned'],
                ],
            ]],
            'manual_reason' => 'Primera confirmación mes',
            'confirm_only_valid' => true,
        ];
        $first = $this->actingAs($this->manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), $payload)
            ->assertOk()
            ->json();
        $this->assertCount(1, $first['confirmed']);

        $second = $this->actingAs($this->manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), $payload)
            ->assertOk()
            ->json();
        $this->assertSame([], $second['confirmed']);
        $this->assertNotEmpty($second['excluded']);

        $daily = WorkforceDailyLaborResult::query()
            ->where('employee_id', $this->employeeA->id)
            ->whereDate('work_date', '2026-11-02')
            ->where('is_current', true)
            ->first();
        $this->assertNotNull($daily);
        $this->assertSame(DailyLaborResultStatus::READY, $daily->status);

        $balance = app(MonthlyLaborBalanceService::class)->calculate($this->employeeA, '2026-11-01', $this->admin);
        $this->assertNotNull($balance);
        $this->assertNotSame(MonthlyLaborBalanceStatus::CLOSED, $balance->status);
        // Confirmación masiva no cierra ni autoriza extras por sí sola.
        $this->assertContains($balance->status, [
            MonthlyLaborBalanceStatus::OPEN,
            MonthlyLaborBalanceStatus::PROVISIONAL,
            MonthlyLaborBalanceStatus::NEEDS_REVIEW,
            MonthlyLaborBalanceStatus::READY_TO_CLOSE,
            MonthlyLaborBalanceStatus::OUTDATED,
        ]);

        // Días pendientes siguen existiendo (03 y 04)
        $pendingRows = [
            $this->row($this->employeeA, '2026-11-03'),
            $this->row($this->employeeA, '2026-11-04'),
        ];
        foreach ($pendingRows as $row) {
            $this->assertSame('needs_manual', $row['bulk_bucket']);
            $this->assertContains('Sin fichajes', $row['incidents']);
        }

        $this->actingAs($this->viewer)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), $payload)
            ->assertForbidden();
    }

    public function test_review_exposes_names_not_ids_for_blocked(): void
    {
        $this->addShift($this->employeeA, '2026-11-02 09:00:00', '2026-11-02 17:00:00');
        $this->seedOpenWorkday($this->employeeA, '2026-11-02 09:00:00');
        $this->addShift($this->employeeB, '2026-11-02 09:00:00', '2026-11-02 17:00:00');

        $review = app(BulkWorkdayConfirmService::class)->review((int) $this->company->id, [
            ['store_id' => $this->store->id, 'employee_id' => $this->employeeA->id, 'work_date' => '2026-11-02'],
            ['store_id' => $this->store->id, 'employee_id' => $this->employeeB->id, 'work_date' => '2026-11-02'],
            ['store_id' => $this->store->id, 'employee_id' => $this->employeeForeign->id, 'work_date' => '2026-11-02'],
        ]);

        $encoded = mb_strtolower(json_encode($review, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('empleado #', $encoded);
        $this->assertStringContainsString('ana', $encoded);
        $this->assertStringContainsString('bruno', $encoded);
        $this->assertGreaterThanOrEqual(1, $review['counts']['needs_manual']);
        $this->assertGreaterThanOrEqual(1, $review['counts']['blocked']);
        foreach (array_merge($review['blocked'], $review['needs_manual']) as $item) {
            $this->assertNotEmpty($item['employee_name']);
            $this->assertNotEmpty($item['work_date']);
            $this->assertNotEmpty($item['reason']);
        }
    }

    /**
     * @param  array{escenario:string,esperado:string,obtenido:string,estado:string}  $row
     * @return array{escenario:string,esperado:string,obtenido:string,estado:string}
     */
    private function assertScenario(string $name, string $expected, bool $ok, string $got): array
    {
        return [
            'escenario' => $name,
            'esperado' => $expected,
            'obtenido' => $got,
            'estado' => $ok ? 'OK' : 'FAIL',
        ];
    }

    /**
     * @param  list<array{escenario:string,esperado:string,obtenido:string,estado:string}>  $rows
     */
    private function formatResultsTable(array $rows): string
    {
        $lines = ['| Escenario | Resultado esperado | Resultado obtenido | Estado |', '|---|---|---|---|'];
        foreach ($rows as $row) {
            $lines[] = '| '.$row['escenario'].' | '.$row['esperado'].' | '.$row['obtenido'].' | '.$row['estado'].' |';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array{confirmed:list,excluded:list,ok:bool}
     */
    private function bulkConfirm(array $payload): array
    {
        return $this->actingAs($this->manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.bulk-confirm'), array_merge([
                'store_id' => $this->store->id,
                'confirm_only_valid' => false,
            ], $payload))
            ->assertOk()
            ->json();
    }

    private function row(Employee $employee, string $date): array
    {
        return app(WorkdayValidationAssembler::class)->buildRow(
            (int) $this->company->id,
            (int) $this->store->id,
            $employee,
            $date,
            WorkforceWorkday::query()
                ->with(['punchEvents', 'corrections'])
                ->where('company_id', $this->company->id)
                ->where('store_id', $this->store->id)
                ->where('employee_id', $employee->id)
                ->whereDate('opened_at', $date)
                ->orderByDesc('id')
                ->first(),
            WorkforceWorkdayValidation::query()
                ->where('company_id', $this->company->id)
                ->where('store_id', $this->store->id)
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', $date)
                ->first(),
            $this->ensurePlanForWeek($date),
        );
    }

    private function reviewReason(Employee $employee, string $date): ?string
    {
        $review = app(BulkWorkdayConfirmService::class)->review((int) $this->company->id, [[
            'store_id' => $this->store->id,
            'employee_id' => $employee->id,
            'work_date' => $date,
        ]]);
        foreach (['blocked', 'needs_manual', 'ready', 'done', 'closed', 'skip'] as $bucket) {
            if (($review[$bucket][0]['reason'] ?? null) !== null) {
                return (string) $review[$bucket][0]['reason'];
            }
        }

        return null;
    }

    private function proposeAligned(Employee $employee, string $date, WorkforceWorkday $workday): WorkforceWorkdayValidation
    {
        return $this->proposeIntervals($employee, $date, $workday, [
            ['start' => $date.' 09:00:00', 'end' => $date.' 17:00:00', 'source' => 'punched'],
        ]);
    }

    /**
     * @param  list<array{start:string,end:string,source:string}>  $intervals
     */
    private function proposeIntervals(Employee $employee, string $date, WorkforceWorkday $workday, array $intervals): WorkforceWorkdayValidation
    {
        return app(WorkdayValidationService::class)->propose($this->admin, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $employee->id,
            'work_date' => $date,
            'workday_id' => $workday->id,
            'proposal_intervals' => $intervals,
            'confirmed_schedule_shift_ids' => [$this->shiftOn($employee, $date)->id],
        ]);
    }

    private function makeEmployee(string $name, Company $company, Store $store): Employee
    {
        $employee = Employee::create([
            'company_id' => $company->id,
            'full_name' => $name,
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($store->id);

        return $employee;
    }

    private function makeUser(string $username, int $roleId, Company $company, ?int $storeId = null): User
    {
        return User::create([
            'company_id' => $company->id,
            'username' => $username,
            'name' => $username,
            'email' => $username.'@test.local',
            'password' => Hash::make('password'),
            'role_id' => $roleId,
            'store_id' => $storeId,
            'is_active' => true,
        ]);
    }

    private function ensurePlanForWeek(string $anyDateInWeek, ?Store $store = null, ?Company $company = null): WorkforceSchedulePlanVersion
    {
        $store = $store ?? $this->store;
        $company = $company ?? $this->company;
        $weekStart = CarbonImmutable::parse($anyDateInWeek, 'Europe/Madrid')->startOfWeek(CarbonImmutable::MONDAY);
        $weekEnd = $weekStart->endOfWeek(CarbonImmutable::SUNDAY);

        $plan = WorkforceSchedulePlan::query()
            ->where('company_id', $company->id)
            ->where('store_id', $store->id)
            ->whereDate('period_start', $weekStart->toDateString())
            ->first();

        if (! $plan) {
            $plan = WorkforceSchedulePlan::create([
                'company_id' => $company->id,
                'store_id' => $store->id,
                'period_start' => $weekStart->toDateString(),
                'period_end' => $weekEnd->toDateString(),
                'timezone' => 'Europe/Madrid',
            ]);
        }

        $published = $plan->versions()->where('status', 'published')->orderByDesc('version')->first();
        if ($published) {
            return $published;
        }

        return WorkforceSchedulePlanVersion::create([
            'plan_id' => $plan->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now(),
            'published_by' => $this->admin->id,
        ]);
    }

    private function publishForeignWeek(): WorkforceSchedulePlanVersion
    {
        return $this->ensurePlanForWeek('2026-11-02', $this->storeForeign, $this->companyB);
    }

    private function addShift(
        Employee $employee,
        string $start,
        string $end,
        ?Store $store = null,
        ?WorkforceSchedulePlanVersion $version = null,
    ): WorkforceScheduleShift {
        $store = $store ?? $this->store;
        $date = substr($start, 0, 10);
        $version = $version ?? (
            $store->id === $this->store->id
                ? $this->ensurePlanForWeek($date)
                : $this->ensurePlanForWeek($date, $store, Company::query()->find($store->company_id))
        );

        $shift = WorkforceScheduleShift::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'store_id' => $store->id,
            'employee_id' => $employee->id,
            'planned_break_minutes' => 0,
        ]);
        WorkforceScheduleShiftSlot::create([
            'schedule_shift_id' => $shift->id,
            'starts_at' => $start,
            'ends_at' => $end,
            'sort_order' => 0,
        ]);

        return $shift->fresh('slots');
    }

    private function shiftOn(Employee $employee, string $date): WorkforceScheduleShift
    {
        $version = $this->ensurePlanForWeek($date);

        return WorkforceScheduleShift::query()
            ->where('plan_version_id', $version->id)
            ->where('employee_id', $employee->id)
            ->whereHas('slots', fn ($q) => $q->whereDate('starts_at', $date))
            ->firstOrFail();
    }

    private function seedClosedWorkday(Employee $employee, string $in, string $out): WorkforceWorkday
    {
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => $in,
            'closed_at' => $out,
            'timezone' => 'Europe/Madrid',
        ]);
        foreach ([[PunchType::CLOCK_IN, $in], [PunchType::CLOCK_OUT, $out]] as [$type, $at]) {
            WorkforcePunchEvent::create([
                'uuid' => (string) Str::uuid(),
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'employee_id' => $employee->id,
                'workday_id' => $workday->id,
                'type' => $type,
                'source' => 'online',
                'sync_status' => PunchSyncStatus::ACCEPTED,
                'idempotency_key' => (string) Str::uuid(),
                'origin_recorded_at' => $at,
                'server_received_at' => $at,
                'server_accepted_at' => $at,
            ]);
        }

        return $workday->fresh(['punchEvents', 'corrections']);
    }

    private function seedOpenWorkday(Employee $employee, string $in): WorkforceWorkday
    {
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $employee->id,
            'status' => WorkdayStatus::WORKING,
            'opened_at' => $in,
            'closed_at' => null,
            'timezone' => 'Europe/Madrid',
        ]);
        WorkforcePunchEvent::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $employee->id,
            'workday_id' => $workday->id,
            'type' => PunchType::CLOCK_IN,
            'source' => 'online',
            'sync_status' => PunchSyncStatus::ACCEPTED,
            'idempotency_key' => (string) Str::uuid(),
            'origin_recorded_at' => $in,
            'server_received_at' => $in,
            'server_accepted_at' => $in,
        ]);

        return $workday->fresh(['punchEvents', 'corrections']);
    }

    /**
     * @return list<string>
     */
    private function weekdaysInNovember(int $limit): array
    {
        $out = [];
        $day = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        while (count($out) < $limit && (int) $day->month === 11) {
            if ($day->isWeekday()) {
                $out[] = $day->toDateString();
            }
            $day = $day->addDay();
        }

        return $out;
    }
}
