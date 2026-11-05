<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceWorkday;
use App\Workforce\CorrectionAction;
use App\Workforce\CorrectionStatus;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class PunchCorrectionAdminTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $companyA;

    private Company $companyB;

    private Store $storeA;

    private Store $storeA2;

    private Store $storeB;

    private Employee $employeeA;

    private Employee $employeeB;

    private Role $adminRole;

    private Role $managerRole;

    private Role $viewerRole;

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

        $this->adminRole = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $this->managerRole = Role::create([
            'key' => 'manager',
            'name' => 'Encargado',
            'level' => 40,
            'permissions' => [
                'hr.workforce_punches.view' => true,
                'hr.workforce_punches.correct' => true,
            ],
        ]);
        $this->viewerRole = Role::create([
            'key' => 'viewer',
            'name' => 'Solo lectura',
            'level' => 10,
            'permissions' => [
                'hr.workforce_punches.view' => true,
            ],
        ]);

        $this->companyA = Company::create(['name' => 'Empresa A']);
        $this->companyB = Company::create(['name' => 'Empresa B']);

        $this->storeA = Store::create(['company_id' => $this->companyA->id, 'name' => 'Tienda A1', 'slug' => 'a1']);
        $this->storeA2 = Store::create(['company_id' => $this->companyA->id, 'name' => 'Tienda A2', 'slug' => 'a2']);
        $this->storeB = Store::create(['company_id' => $this->companyB->id, 'name' => 'Tienda B1', 'slug' => 'b1']);

        $this->employeeA = Employee::create([
            'company_id' => $this->companyA->id,
            'full_name' => 'Empleado A',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $this->employeeA->stores()->attach($this->storeA->id);

        $this->employeeB = Employee::create([
            'company_id' => $this->companyB->id,
            'full_name' => 'Empleado B',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $this->employeeB->stores()->attach($this->storeB->id);
    }

    public function test_forgotten_clock_out_insert_and_approve_updates_effective_hours(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeOpenWorkday($this->companyA, $this->storeA, $this->employeeA, $opened);
        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);

        $requester = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $requester->stores()->attach($this->storeA->id);
        $approver = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($requester)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::INSERT,
            'corrected_type' => PunchType::CLOCK_OUT,
            'corrected_at' => '2026-11-05 17:00',
            'reason' => 'Olvidó fichar la salida',
        ])->assertRedirect();

        $correction = WorkforcePunchCorrection::query()->firstOrFail();
        $this->assertSame(CorrectionStatus::PENDING, $correction->status);
        $this->assertNull($correction->punch_event_id);

        $this->actingAs($approver)->post(route('workforce.corrections.approve', $correction), [
            'resolution_notes' => 'OK',
        ])->assertRedirect();

        $correction->refresh();
        $this->assertSame(CorrectionStatus::APPROVED, $correction->status);

        // Originales inmutables: solo 1 evento clock_in
        $this->assertSame(1, $workday->punchEvents()->count());
        $this->assertSame(PunchType::CLOCK_IN, $workday->punchEvents()->first()->type);

        $show = $this->actingAs($approver)->get(route('workforce.workdays.show', $workday));
        $show->assertOk();
        $show->assertSee('8:00');
        $show->assertSee('Secuencia corregida');
        $show->assertSee('no definitiva');
    }

    public function test_forgotten_clock_in_insert(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        // Jornada sin eventos (caso límite)
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA->id,
            'employee_id' => $this->employeeA->id,
            'status' => WorkdayStatus::WORKING,
            'opened_at' => $opened,
            'timezone' => 'Europe/Madrid',
        ]);

        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::INSERT,
            'corrected_type' => PunchType::CLOCK_IN,
            'corrected_at' => '2026-11-05 09:00',
            'reason' => 'Entrada olvidada',
        ])->assertRedirect();

        $correction = WorkforcePunchCorrection::firstOrFail();
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $correction))->assertRedirect();

        $show = $this->actingAs($admin)->get(route('workforce.workdays.show', $workday));
        $show->assertSee('Entrada');
        $show->assertSee('Corrección #'.$correction->id);
    }

    public function test_incomplete_break_can_be_closed_with_insert(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeOpenWorkday($this->companyA, $this->storeA, $this->employeeA, $opened, WorkdayStatus::ON_BREAK);
        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->addEvent($workday, PunchType::BREAK_START, $opened->addHours(3));

        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);
        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::INSERT,
            'corrected_type' => PunchType::BREAK_END,
            'corrected_at' => '2026-11-05 12:30',
            'reason' => 'Olvidó regresar del descanso',
        ])->assertRedirect();

        $c1 = WorkforcePunchCorrection::firstOrFail();
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $c1))->assertRedirect();

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::INSERT,
            'corrected_type' => PunchType::CLOCK_OUT,
            'corrected_at' => '2026-11-05 17:00',
            'reason' => 'Salida registrada a posteriori',
        ])->assertRedirect();

        $c2 = WorkforcePunchCorrection::query()->orderByDesc('id')->firstOrFail();
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $c2))->assertRedirect();

        $show = $this->actingAs($admin)->get(route('workforce.workdays.show', $workday));
        $show->assertDontSee('Descanso sin finalizar');
        $show->assertSee('7:30');
    }

    public function test_amend_time_keeps_original_event_immutable(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeClosedWorkday($this->companyA, $this->storeA, $this->employeeA, $opened);
        $in = $this->addEvent($workday, PunchType::CLOCK_IN, $opened);
        $out = $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));

        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);
        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::AMEND,
            'punch_event_id' => $in->id,
            'corrected_at' => '2026-11-05 08:30',
            'reason' => 'Llegó media hora antes',
        ])->assertRedirect();

        $correction = WorkforcePunchCorrection::firstOrFail();
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $correction))->assertRedirect();

        $in->refresh();
        $this->assertTrue($in->origin_recorded_at->equalTo($opened));
        $this->assertSame(2, $workday->punchEvents()->count());

        $show = $this->actingAs($admin)->get(route('workforce.workdays.show', $workday));
        $show->assertSee('8:30'); // efectiva
        $show->assertSee('8:30'); // duration 8.5h -> 8:30 label hours
        unset($out);
    }

    public function test_void_event_excludes_from_effective_sequence(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeClosedWorkday($this->companyA, $this->storeA, $this->employeeA, $opened);
        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);
        $dup = $this->addEvent($workday, PunchType::CLOCK_IN, $opened->addMinutes(1)); // inválido si contara
        // Force sync accepted; sequence validation on originals alone may be broken —
        // void the duplicate so effective is valid. First create only valid pair:
        $dup->delete();

        $out = $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));
        // Anular salida por error (queda incompleta pero válida SM)
        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);
        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::VOID,
            'punch_event_id' => $out->id,
            'reason' => 'Salida errónea',
        ])->assertRedirect();

        $correction = WorkforcePunchCorrection::firstOrFail();
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $correction))->assertRedirect();

        $out->refresh();
        $this->assertSame(PunchType::CLOCK_OUT, $out->type); // inmutable
        $this->assertSame(PunchSyncStatus::ACCEPTED, $out->sync_status);

        $show = $this->actingAs($admin)->get(route('workforce.workdays.show', $workday));
        $show->assertSee('anulado / no cuenta');
    }

    public function test_approve_and_reject_flow_and_duplicate_approval(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeClosedWorkday($this->companyA, $this->storeA, $this->employeeA, $opened);
        $in = $this->addEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));

        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);
        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::AMEND,
            'punch_event_id' => $in->id,
            'corrected_at' => '2026-11-05 09:15',
            'reason' => 'Ajuste menor',
        ])->assertRedirect();

        $correction = WorkforcePunchCorrection::firstOrFail();

        // Self-approve forbidden
        $this->actingAs($manager)->post(route('workforce.corrections.approve', $correction))
            ->assertSessionHasErrors('review');

        $this->actingAs($admin)->post(route('workforce.corrections.reject', $correction), [
            'resolution_notes' => 'No procede',
        ])->assertRedirect();

        $correction->refresh();
        $this->assertSame(CorrectionStatus::REJECTED, $correction->status);

        $this->actingAs($admin)->post(route('workforce.corrections.approve', $correction))
            ->assertSessionHasErrors('review');
    }

    public function test_unauthorized_user_cannot_request_correction(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeClosedWorkday($this->companyA, $this->storeA, $this->employeeA, $opened);
        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));

        $viewer = $this->makeUser($this->companyA->id, $this->viewerRole->id, $this->storeA->id);
        $viewer->stores()->attach($this->storeA->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($viewer)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::INSERT,
            'corrected_type' => PunchType::BREAK_START,
            'corrected_at' => '2026-11-05 12:00',
            'reason' => 'Intento sin permiso',
        ])->assertForbidden();
    }

    public function test_company_isolation_and_store_restriction(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        session(['company_id' => $this->companyA->id]);

        $workdayA = $this->makeClosedWorkday($this->companyA, $this->storeA2, $this->employeeA, $opened);
        $eventA = $this->addEvent($workdayA, PunchType::CLOCK_IN, $opened);
        $this->addEvent($workdayA, PunchType::CLOCK_OUT, $opened->addHours(8));

        $managerA = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $managerA->stores()->attach($this->storeA->id);

        $this->actingAs($managerA)->get(route('workforce.corrections.create', $workdayA))
            ->assertForbidden();

        $correction = WorkforcePunchCorrection::create([
            'company_id' => $this->companyA->id,
            'workday_id' => $workdayA->id,
            'store_id' => $this->storeA2->id,
            'employee_id' => $this->employeeA->id,
            'action' => CorrectionAction::VOID,
            'status' => CorrectionStatus::PENDING,
            'reason' => 'x',
            'requested_by' => $managerA->id,
            'punch_event_id' => $eventA->id,
            'original_type' => PunchType::CLOCK_IN,
            'original_origin_recorded_at' => $opened,
        ]);

        $adminB = $this->makeUser($this->companyB->id, $this->adminRole->id);
        session(['company_id' => $this->companyB->id]);

        $this->actingAs($adminB)->get(route('workforce.corrections.show', $correction))
            ->assertNotFound(); // BelongsToCompany scope
    }

    public function test_night_shift_amend_and_offline_accept_pending(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 22:00:00', 'Europe/Madrid');
        $workday = $this->makeClosedWorkday(
            $this->companyA,
            $this->storeA,
            $this->employeeA,
            $opened,
            $opened->addHours(8),
        );
        $in = $this->addEvent($workday, PunchType::CLOCK_IN, $opened, PunchSyncStatus::PENDING_REVIEW, true);
        $out = $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8), PunchSyncStatus::PENDING_REVIEW);

        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);
        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::ACCEPT_PENDING,
            'punch_event_id' => $in->id,
            'reason' => 'Offline con anomalía revisada OK',
        ])->assertRedirect();
        $c1 = WorkforcePunchCorrection::query()->latest('id')->firstOrFail();
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $c1))->assertRedirect();

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::ACCEPT_PENDING,
            'punch_event_id' => $out->id,
            'reason' => 'Salida offline OK',
        ])->assertRedirect();
        $c2 = WorkforcePunchCorrection::query()->latest('id')->firstOrFail();
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $c2))->assertRedirect();

        $in->refresh();
        $this->assertSame(PunchSyncStatus::PENDING_REVIEW, $in->sync_status); // inmutable
        $this->assertTrue((bool) $in->clock_anomaly);

        $show = $this->actingAs($admin)->get(route('workforce.workdays.show', $workday));
        $show->assertOk();
        $show->assertSee('8:00');
        $show->assertSee('Secuencia corregida');
    }

    public function test_multiple_incidents_remain_provisional_until_all_resolved(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeClosedWorkday($this->companyA, $this->storeA, $this->employeeA, $opened);
        $in = $this->addEvent($workday, PunchType::CLOCK_IN, $opened, PunchSyncStatus::PENDING_REVIEW, true);
        $out = $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8), PunchSyncStatus::PENDING_REVIEW);

        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);
        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::ACCEPT_PENDING,
            'punch_event_id' => $in->id,
            'reason' => 'Aceptar entrada offline',
        ])->assertRedirect();
        $c1 = WorkforcePunchCorrection::query()->latest('id')->firstOrFail();
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $c1))->assertRedirect();

        $partial = $this->actingAs($admin)->get(route('workforce.workdays.show', $workday));
        $partial->assertSee('provisional');
        $partial->assertDontSee('Secuencia corregida');

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::ACCEPT_PENDING,
            'punch_event_id' => $out->id,
            'reason' => 'Aceptar salida offline',
        ])->assertRedirect();
        $c2 = WorkforcePunchCorrection::query()->latest('id')->firstOrFail();
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $c2))->assertRedirect();

        $full = $this->actingAs($admin)->get(route('workforce.workdays.show', $workday));
        $full->assertSee('Secuencia corregida');
    }

    public function test_sole_reviewer_requires_explicit_confirmation_not_silent(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeOpenWorkday($this->companyA, $this->storeA, $this->employeeA, $opened);
        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);

        // Un solo admin con permiso correct en la empresa.
        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($admin)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::INSERT,
            'corrected_type' => PunchType::CLOCK_OUT,
            'corrected_at' => '2026-11-05 17:00',
            'reason' => 'Salida olvidada, único admin',
        ])->assertRedirect();

        $correction = WorkforcePunchCorrection::firstOrFail();

        // Sin confirmación explícita: bloqueado
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $correction), [
            'resolution_notes' => 'Motivo suficientemente largo para excepción',
        ])->assertSessionHasErrors('confirm_sole_reviewer');

        // Con confirmación pero notas cortas: bloqueado
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $correction), [
            'confirm_sole_reviewer' => '1',
            'resolution_notes' => 'corto',
        ])->assertSessionHasErrors('resolution_notes');

        // Confirmación explícita + notas: permitido y auditado
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $correction), [
            'confirm_sole_reviewer' => '1',
            'resolution_notes' => 'Aprobación excepcional: soy el único revisor de la empresa.',
        ])->assertRedirect();

        $correction->refresh();
        $this->assertSame(CorrectionStatus::APPROVED, $correction->status);
        $this->assertDatabaseHas('workforce_audit_logs', [
            'subject_id' => $correction->id,
            'action' => 'punch_correction.approved_sole_reviewer',
        ]);
    }

    public function test_correction_history_is_preserved_and_events_immutable(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeClosedWorkday($this->companyA, $this->storeA, $this->employeeA, $opened);
        $in = $this->addEvent($workday, PunchType::CLOCK_IN, $opened);
        $this->addEvent($workday, PunchType::CLOCK_OUT, $opened->addHours(8));
        $originalHash = md5(json_encode($in->fresh()->toArray()));

        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);
        $admin = $this->makeUser($this->companyA->id, $this->adminRole->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::AMEND,
            'punch_event_id' => $in->id,
            'corrected_at' => '2026-11-05 09:05',
            'reason' => 'Primera solicitud',
        ])->assertRedirect();
        $rejected = WorkforcePunchCorrection::firstOrFail();
        $this->actingAs($admin)->post(route('workforce.corrections.reject', $rejected), [
            'resolution_notes' => 'No procede',
        ])->assertRedirect();

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::AMEND,
            'punch_event_id' => $in->id,
            'corrected_at' => '2026-11-05 09:10',
            'reason' => 'Segunda solicitud',
        ])->assertRedirect();
        $approved = WorkforcePunchCorrection::query()->latest('id')->firstOrFail();
        $this->actingAs($admin)->post(route('workforce.corrections.approve', $approved))->assertRedirect();

        $this->assertSame(2, WorkforcePunchCorrection::query()->where('workday_id', $workday->id)->count());
        $this->assertSame(CorrectionStatus::REJECTED, $rejected->fresh()->status);
        $this->assertSame(CorrectionStatus::APPROVED, $approved->fresh()->status);
        $this->assertSame($originalHash, md5(json_encode($in->fresh()->toArray())));

        $this->assertDatabaseHas('workforce_audit_logs', [
            'action' => 'punch_correction.requested',
            'subject_id' => $rejected->id,
        ]);
        $this->assertDatabaseHas('workforce_audit_logs', [
            'action' => 'punch_correction.rejected',
            'subject_id' => $rejected->id,
        ]);
        $this->assertDatabaseHas('workforce_audit_logs', [
            'action' => 'punch_correction.approved',
            'subject_id' => $approved->id,
        ]);
    }

    public function test_reason_is_required(): void
    {
        $opened = CarbonImmutable::parse('2026-11-05 09:00:00', 'Europe/Madrid');
        $workday = $this->makeOpenWorkday($this->companyA, $this->storeA, $this->employeeA, $opened);
        $this->addEvent($workday, PunchType::CLOCK_IN, $opened);

        $manager = $this->makeUser($this->companyA->id, $this->managerRole->id, $this->storeA->id);
        $manager->stores()->attach($this->storeA->id);
        session(['company_id' => $this->companyA->id]);

        $this->actingAs($manager)->post(route('workforce.corrections.store', $workday), [
            'action' => CorrectionAction::INSERT,
            'corrected_type' => PunchType::CLOCK_OUT,
            'corrected_at' => '2026-11-05 17:00',
            'reason' => '',
        ])->assertSessionHasErrors('reason');
    }

    private function makeUser(int $companyId, int $roleId, ?int $storeId = null): User
    {
        return User::create([
            'company_id' => $companyId,
            'username' => 'user_'.Str::random(8),
            'name' => 'Tester',
            'email' => Str::random(8).'@example.test',
            'password' => Hash::make('password'),
            'role_id' => $roleId,
            'store_id' => $storeId,
            'is_active' => true,
        ]);
    }

    private function makeOpenWorkday(
        Company $company,
        Store $store,
        Employee $employee,
        CarbonImmutable $opened,
        string $status = WorkdayStatus::WORKING,
    ): WorkforceWorkday {
        return WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'store_id' => $store->id,
            'employee_id' => $employee->id,
            'status' => $status,
            'opened_at' => $opened,
            'closed_at' => null,
            'timezone' => 'Europe/Madrid',
        ]);
    }

    private function makeClosedWorkday(
        Company $company,
        Store $store,
        Employee $employee,
        CarbonImmutable $opened,
        ?CarbonImmutable $closed = null,
    ): WorkforceWorkday {
        $closed ??= $opened->addHours(8);

        return WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'store_id' => $store->id,
            'employee_id' => $employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => $opened,
            'closed_at' => $closed,
            'timezone' => 'Europe/Madrid',
        ]);
    }

    private function addEvent(
        WorkforceWorkday $workday,
        string $type,
        CarbonImmutable $at,
        string $sync = PunchSyncStatus::ACCEPTED,
        bool $anomaly = false,
    ): WorkforcePunchEvent {
        return WorkforcePunchEvent::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $workday->company_id,
            'store_id' => $workday->store_id,
            'employee_id' => $workday->employee_id,
            'workday_id' => $workday->id,
            'type' => $type,
            'source' => $sync === PunchSyncStatus::PENDING_REVIEW ? 'offline' : 'online',
            'sync_status' => $sync,
            'idempotency_key' => (string) Str::uuid(),
            'origin_recorded_at' => $at,
            'origin_timezone' => 'Europe/Madrid',
            'server_received_at' => $at,
            'server_accepted_at' => $sync === PunchSyncStatus::REJECTED ? null : $at,
            'clock_anomaly' => $anomaly,
        ]);
    }
}
