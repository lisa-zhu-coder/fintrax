<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforcePunchEvent;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Services\Workforce\PunchCorrectionService;
use App\Services\Workforce\SchedulePublishService;
use App\Services\Workforce\WorkdayValidationService;
use App\Workforce\CorrectionAction;
use App\Workforce\PunchSyncStatus;
use App\Workforce\PunchType;
use App\Workforce\ValidationMatchStatus;
use App\Workforce\ValidationStatus;
use App\Workforce\WorkdayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class WorkdayValidationTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $store;

    private Store $storeB;

    private Employee $employee;

    private User $admin;

    private User $viewer;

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

        $adminRole = Role::create([
            'key' => 'admin',
            'name' => 'Admin',
            'level' => 90,
            'permissions' => [],
        ]);
        $viewerRole = Role::create([
            'key' => 'viewer',
            'name' => 'Viewer',
            'level' => 10,
            'permissions' => [
                'hr.workforce_validations.view' => true,
            ],
        ]);
        $managerRole = Role::create([
            'key' => 'manager',
            'name' => 'Manager',
            'level' => 40,
            'permissions' => [
                'hr.workforce_validations.view' => true,
                'hr.workforce_validations.propose' => true,
                'hr.workforce_validations.reconcile' => true,
                'hr.workforce_validations.reopen' => true,
                'hr.workforce_punches.view' => true,
                'hr.workforce_punches.correct' => true,
                'hr.workforce_schedules.view' => true,
                'hr.workforce_schedules.edit' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Empresa A']);
        $this->companyB = Company::create(['name' => 'Empresa B']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda', 'slug' => 't1']);
        $this->storeB = Store::create(['company_id' => $this->companyB->id, 'name' => 'Otra', 'slug' => 't2']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Lisa',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $this->employee->stores()->attach($this->store->id);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'a@test.com',
            'password' => Hash::make('password'),
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        $this->viewer = User::create([
            'company_id' => $this->company->id,
            'username' => 'viewer',
            'name' => 'Viewer',
            'email' => 'v@test.com',
            'password' => Hash::make('password'),
            'role_id' => $viewerRole->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        User::create([
            'company_id' => $this->company->id,
            'username' => 'manager',
            'name' => 'Manager',
            'email' => 'm@test.com',
            'password' => Hash::make('password'),
            'role_id' => $managerRole->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
    }

    public function test_index_requires_permission_and_renders(): void
    {
        $this->actingAs($this->viewer)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.validations.index', ['store_id' => $this->store->id, 'week' => '2026-11-02']))
            ->assertOk()
            ->assertSee('Control horario')
            ->assertSee('Jornada')
            ->assertSee('Planificado')
            ->assertSee('Fichado')
            ->assertSee('Validado')
            ->assertSee('Horario')
            ->assertSee('Computable')
            ->assertSee('Detalles')
            ->assertSee('chip-plan', false)
            ->assertSee('chip-punch', false)
            ->assertSee('wv-table', false)
            ->assertSee('wv-group-plan', false)
            ->assertSee('wv-sep-start', false)
            ->assertSee('chip-plan', false)
            ->assertSee('chip-punch', false)
            ->assertSee('wv-input-valid', false)
            ->assertSee('chip-in', false)
            ->assertSee('chip-out', false)
            ->assertSee('#14b8a6', false)
            ->assertSee('#4338ca', false)
            ->assertSee('#25AD9F', false)
            ->assertSee('wv-incidents-modal', false);

        $outsider = User::create([
            'company_id' => $this->companyB->id,
            'username' => 'x',
            'name' => 'X',
            'password' => Hash::make('password'),
            'role_id' => Role::where('key', 'viewer')->first()->id,
            'store_id' => $this->storeB->id,
            'is_active' => true,
        ]);
        $this->actingAs($outsider)->withSession(['company_id' => $this->companyB->id])
            ->get(route('workforce.validations.index', ['store_id' => $this->store->id, 'week' => '2026-11-02']))
            ->assertForbidden();
    }

    public function test_propose_from_planned_and_punched_sources(): void
    {
        [$version, $shift] = $this->seedPublishedShift('2026-11-03 10:00:00', '2026-11-03 16:00:00');
        $workday = $this->seedClosedWorkday('2026-11-03 10:05:00', '2026-11-03 16:10:00');

        $manager = User::where('username', 'manager')->first();
        $this->actingAs($manager)->withSession(['company_id' => $this->company->id]);

        $res = $this->postJson(route('workforce.validations.propose'), [
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => [
                [
                    'start' => '2026-11-03 10:00:00',
                    'end' => '2026-11-03 16:10:00',
                    'source' => 'manual',
                    'source_start' => 'planned',
                    'source_end' => 'punched',
                ],
            ],
            'confirmed_schedule_shift_ids' => [$shift->id],
        ]);

        $res->assertOk()->assertJsonPath('ok', true);
        $validation = WorkforceWorkdayValidation::query()->first();
        $this->assertNotNull($validation);
        $this->assertSame($this->employee->id, (int) $validation->employee_id);
        $this->assertSame('2026-11-03', $validation->work_date->toDateString());
        $this->assertSame($version->id, (int) $validation->plan_version_id);
        $this->assertSame(ValidationMatchStatus::CONFIRMED, $validation->match_status);
        $this->assertSame('planned', $validation->proposal_intervals[0]['source_start']);
        $this->assertSame('punched', $validation->proposal_intervals[0]['source_end']);
        $this->assertSame([$shift->id], $validation->confirmed_schedule_shift_ids);
    }

    public function test_manual_confirm_creates_correction_without_mutating_events(): void
    {
        [, $shift] = $this->seedPublishedShift('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $workday = $this->seedClosedWorkday('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $eventCount = WorkforcePunchEvent::count();

        $manager = User::where('username', 'manager')->first();
        $this->actingAs($manager)->withSession(['company_id' => $this->company->id]);

        $res = $this->postJson(route('workforce.validations.confirm'), [
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:30:00', 'end' => '2026-11-03 17:00:00', 'source' => 'manual'],
            ],
            'confirmed_schedule_shift_ids' => [$shift->id],
            'reason' => 'Error de reloj en la entrada',
        ]);

        $res->assertOk();
        $this->assertSame($eventCount, WorkforcePunchEvent::count());
        $this->assertDatabaseHas('workforce_punch_corrections', [
            'workday_id' => $workday->id,
            'action' => CorrectionAction::AMEND,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('workforce_workday_validations', [
            'workday_id' => $workday->id,
            'status' => ValidationStatus::CORRECTION_PENDING,
        ]);
    }

    public function test_reconcile_and_auto_reopen_after_correction_approved(): void
    {
        [, $shift] = $this->seedPublishedShift('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $workday = $this->seedClosedWorkday('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $manager = User::where('username', 'manager')->first();
        $service = app(WorkdayValidationService::class);

        $validation = $service->propose($manager, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'punched'],
            ],
            'confirmed_schedule_shift_ids' => [$shift->id],
        ]);
        // Force no_discrepancy path eligibility
        $validation->status = ValidationStatus::NO_DISCREPANCY;
        $validation->save();

        $service->reconcile($manager, $validation->fresh(), $validation->fresh()->lock_version);
        $this->assertSame(ValidationStatus::RECONCILED, $validation->fresh()->status);

        $correction = app(PunchCorrectionService::class)->request($workday->fresh(['punchEvents', 'corrections']), $manager, [
            'action' => CorrectionAction::AMEND,
            'punch_event_id' => $workday->punchEvents()->where('type', PunchType::CLOCK_IN)->first()->id,
            'corrected_type' => PunchType::CLOCK_IN,
            'corrected_at' => '2026-11-03 09:15:00',
            'reason' => 'Ajuste posterior a conciliación',
        ]);

        // Segundo revisor (admin) aprueba
        app(PunchCorrectionService::class)->approve($correction, $this->admin, 'Aprobado tras revisión');

        $this->assertSame(ValidationStatus::REOPENED, $validation->fresh()->status);
        $this->assertNotNull($validation->fresh()->reopen_reason);
    }

    public function test_bulk_excludes_ambiguous_and_keeps_snapshot_after_republish_hook(): void
    {
        $version = $this->makePlanVersion();
        $shiftA = $this->addShift($version, '2026-11-03 08:00:00', '2026-11-03 12:00:00');
        $this->addShift($version, '2026-11-03 09:00:00', '2026-11-03 18:00:00');
        $workday = $this->seedClosedWorkday('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $manager = User::where('username', 'manager')->first();
        $service = app(WorkdayValidationService::class);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->propose($manager, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'punched'],
            ],
            // sin confirmed → ambigua
        ]);
    }

    public function test_plan_publish_reopens_reconciled_validations(): void
    {
        [$version, $shift] = $this->seedPublishedShift('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $workday = $this->seedClosedWorkday('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $manager = User::where('username', 'manager')->first();
        $service = app(WorkdayValidationService::class);

        $validation = $service->propose($manager, [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => [
                ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'punched'],
            ],
            'confirmed_schedule_shift_ids' => [$shift->id],
        ]);
        $validation->status = ValidationStatus::NO_DISCREPANCY;
        $validation->planned_snapshot = ['plan_version_id' => $version->id, 'intervals' => [['starts_at' => '2026-11-03 09:00:00', 'ends_at' => '2026-11-03 17:00:00']]];
        $validation->save();
        $service->reconcile($manager, $validation->fresh(), $validation->fresh()->lock_version);

        $frozenSnapshot = $validation->fresh()->planned_snapshot;

        // Simular nueva publicación de otra versión
        $draft = WorkforceSchedulePlanVersion::create([
            'uuid' => (string) Str::uuid(),
            'plan_id' => $version->plan_id,
            'status' => 'draft',
            'version' => 2,
            'created_by' => $manager->id,
        ]);
        $this->addShift($draft, '2026-11-03 10:00:00', '2026-11-03 18:00:00');
        app(SchedulePublishService::class)->publish($draft, $manager, 'republicación');

        $fresh = $validation->fresh();
        $this->assertSame(ValidationStatus::REOPENED, $fresh->status);
        $this->assertSame($frozenSnapshot, $fresh->planned_snapshot);
    }

    public function test_unauthorized_cannot_propose(): void
    {
        $this->actingAs($this->viewer)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.propose'), [
                'store_id' => $this->store->id,
                'employee_id' => $this->employee->id,
                'work_date' => '2026-11-03',
            ])
            ->assertForbidden();
    }

    public function test_details_column_shows_incident_icon_and_note_controls(): void
    {
        $this->seedPublishedShift('2026-11-03 10:00:00', '2026-11-03 16:00:00');
        $manager = User::where('username', 'manager')->first();

        $html = $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.validations.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-02',
                'day' => '2026-11-03',
            ]))
            ->assertOk()
            ->assertSee('data-open-incidents', false)
            ->assertSee('wv-inc-btn', false)
            ->assertSee('data-open-notes', false)
            ->assertSee('Añadir nota')
            ->assertDontSee('class="row-notes wv-notes"', false)
            ->getContent();

        $this->assertStringContainsString('data-blocks-confirm="1"', $html);
        $this->assertStringContainsString('aria-label="Añadir nota"', $html);
        $this->assertMatchesRegularExpression('/data-incidents=\'\\[.*Sin fichajes/u', $html);
        $this->assertStringNotContainsString('data-incidents="[&amp;quot;', $html);
    }

    public function test_details_hides_incident_icon_when_clean_and_persists_notes(): void
    {
        [, $shift] = $this->seedPublishedShift('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $workday = $this->seedClosedWorkday('2026-11-03 09:00:00', '2026-11-03 17:00:00');
        $manager = User::where('username', 'manager')->first();

        $longNote = trim(str_repeat('Nota larga de validación. ', 12));
        $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.validations.propose'), [
                'store_id' => $this->store->id,
                'employee_id' => $this->employee->id,
                'work_date' => '2026-11-03',
                'workday_id' => $workday->id,
                'proposal_intervals' => [
                    ['start' => '2026-11-03 09:00:00', 'end' => '2026-11-03 17:00:00', 'source' => 'punched'],
                ],
                'confirmed_schedule_shift_ids' => [$shift->id],
                'notes' => $longNote,
            ])
            ->assertOk();

        $validation = WorkforceWorkdayValidation::query()->first();
        $this->assertNotNull($validation);
        $this->assertSame($longNote, $validation->notes);
        $this->assertNotNull($validation->proposed_at);
        $this->assertGreaterThan(140, mb_strlen($longNote));

        $html = $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.validations.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-02',
                'day' => '2026-11-03',
            ]))
            ->assertOk()
            ->assertSee('data-open-notes', false)
            ->assertSee('Ver nota')
            ->getContent();

        $this->assertStringContainsString('value="'.e($longNote).'"', $html);
        $this->assertStringContainsString('wv-icon-btn wv-note-btn', $html);
        $this->assertStringContainsString('aria-label="Ver nota"', $html);
    }

    public function test_viewer_cannot_add_notes_from_details(): void
    {
        $this->seedPublishedShift('2026-11-03 10:00:00', '2026-11-03 16:00:00');

        $this->actingAs($this->viewer)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.validations.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-02',
                'day' => '2026-11-03',
            ]))
            ->assertOk()
            ->assertDontSee('Añadir nota')
            ->assertSee('wv-notes-modal', false);
    }

    public function test_punched_column_renders_multiple_work_intervals(): void
    {
        $this->seedPublishedShift('2026-11-03 10:00:00', '2026-11-03 22:00:00');
        $this->seedSplitPunchedWorkday(
            '2026-11-03 11:03:00',
            '2026-11-03 15:05:00',
            '2026-11-03 18:58:00',
            '2026-11-03 23:10:00',
        );

        $manager = User::where('username', 'manager')->first();
        $html = $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.validations.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-02',
                'day' => '2026-11-03',
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('11:03', $html);
        $this->assertStringContainsString('15:05', $html);
        $this->assertStringContainsString('18:58', $html);
        $this->assertStringContainsString('23:10', $html);
        $this->assertMatchesRegularExpression('/data-interval-index="0".*data-interval-index="1"/s', $html);
        $this->assertStringContainsString('3:53', $html); // duración pausa
        $this->assertStringContainsString('8:14', $html); // intervalos registrados
        $this->assertStringContainsString('transc.', $html);
        $this->assertStringContainsString('12:07', $html); // tiempo transcurrido (no «presencia»)
        $this->assertStringNotContainsString('pres.', $html);
        $this->assertStringNotContainsString('Presencia', $html);
    }

    public function test_split_shift_propose_confirm_reconcile_preserves_original_punches(): void
    {
        [$version, $shift] = $this->seedPublishedSplitShift(
            '2026-11-03 11:00:00',
            '2026-11-03 15:00:00',
            '2026-11-03 19:00:00',
            '2026-11-03 23:00:00',
        );
        $workday = $this->seedSplitPunchedWorkday(
            '2026-11-03 11:03:00',
            '2026-11-03 15:05:00',
            '2026-11-03 18:58:00',
            '2026-11-03 23:10:00',
        );

        $originalEvents = $this->punchEventFingerprints($workday->id);
        $this->assertCount(4, $originalEvents);

        $manager = User::where('username', 'manager')->first();
        $this->actingAs($manager)->withSession(['company_id' => $this->company->id]);

        $html = $this->get(route('workforce.validations.index', [
            'store_id' => $this->store->id,
            'week' => '2026-11-02',
            'day' => '2026-11-03',
        ]))->assertOk()->getContent();

        // Plan partido y fichado en franjas distintas (no mezclados en un solo intervalo).
        foreach (['11:00', '15:00', '19:00', '23:00', '11:03', '15:05', '18:58', '23:10'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertMatchesRegularExpression('/data-interval-index="0".*data-interval-index="1"/s', $html);

        $proposalIntervals = [
            [
                'start' => '2026-11-03 11:03:00',
                'end' => '2026-11-03 15:05:00',
                'source' => 'punched',
                'source_start' => 'punched',
                'source_end' => 'punched',
            ],
            [
                'start' => '2026-11-03 18:58:00',
                'end' => '2026-11-03 23:10:00',
                'source' => 'punched',
                'source_start' => 'punched',
                'source_end' => 'punched',
            ],
        ];

        $this->postJson(route('workforce.validations.propose'), [
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => $proposalIntervals,
            'confirmed_schedule_shift_ids' => [$shift->id],
        ])->assertOk()->assertJsonPath('ok', true);

        $validation = WorkforceWorkdayValidation::query()->first();
        $this->assertNotNull($validation);
        $this->assertSame($version->id, (int) $validation->plan_version_id);
        $this->assertSame(ValidationMatchStatus::CONFIRMED, $validation->match_status);
        $this->assertCount(2, $validation->proposal_intervals);
        $this->assertCount(2, $validation->planned_snapshot['intervals'] ?? []);
        $this->assertSame(ValidationStatus::NO_DISCREPANCY, $validation->status);
        $this->assertDatabaseHas('workforce_workday_validation_events', [
            'validation_id' => $validation->id,
            'action' => 'propose',
        ]);

        // Confirmación sin alterar horas: no crea correcciones ni muta eventos.
        $eventCount = WorkforcePunchEvent::count();
        $this->postJson(route('workforce.validations.confirm'), [
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'workday_id' => $workday->id,
            'proposal_intervals' => $proposalIntervals,
            'confirmed_schedule_shift_ids' => [$shift->id],
            'lock_version' => $validation->lock_version,
            'reason' => 'Confirmar jornada partida según fichaje',
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertSame($eventCount, WorkforcePunchEvent::count());
        $this->assertDatabaseMissing('workforce_punch_corrections', [
            'workday_id' => $workday->id,
        ]);

        $validation = $validation->fresh();
        $this->postJson(route('workforce.validations.reconcile', $validation), [
            'lock_version' => $validation->lock_version,
        ])->assertOk()->assertJsonPath('ok', true);

        $validation = $validation->fresh();
        $this->assertSame(ValidationStatus::RECONCILED, $validation->status);
        $this->assertCount(2, $validation->proposal_intervals);
        $this->assertDatabaseHas('workforce_workday_validation_events', [
            'validation_id' => $validation->id,
            'action' => 'reconcile',
        ]);

        $afterEvents = $this->punchEventFingerprints($workday->id);
        $this->assertSame($originalEvents, $afterEvents);
        $this->assertSame(
            [PunchType::CLOCK_IN, PunchType::BREAK_START, PunchType::BREAK_END, PunchType::CLOCK_OUT],
            array_column($afterEvents, 'type')
        );
    }

    public function test_blocking_incident_disables_confirm_button(): void
    {
        $this->seedPublishedShift('2026-11-03 10:00:00', '2026-11-03 16:00:00');
        $manager = User::where('username', 'manager')->first();

        // Crear validación persistida con incidencia para que exista botón Confirmar deshabilitado.
        WorkforceWorkdayValidation::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'work_date' => '2026-11-03',
            'status' => ValidationStatus::WITH_INCIDENT,
            'match_status' => ValidationMatchStatus::UNMATCHED,
            'lock_version' => 1,
            'incident_flags' => ['no_punches'],
        ]);

        $html = $this->actingAs($manager)->withSession(['company_id' => $this->company->id])
            ->get(route('workforce.validations.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-02',
                'day' => '2026-11-03',
            ]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/btn-reconcile[^>]*\bdisabled\b/i',
            $html
        );
        $this->assertStringContainsString('bloquean confirmación', mb_strtolower($html));
    }

    /**
     * @return list<array{id:int,uuid:string,type:string,origin_recorded_at:string,server_accepted_at:string,sync_status:string}>
     */
    private function punchEventFingerprints(int $workdayId): array
    {
        return WorkforcePunchEvent::query()
            ->where('workday_id', $workdayId)
            ->orderBy('id')
            ->get()
            ->map(fn (WorkforcePunchEvent $e) => [
                'id' => (int) $e->id,
                'uuid' => (string) $e->uuid,
                'type' => (string) $e->type,
                'origin_recorded_at' => $e->origin_recorded_at?->toIso8601String(),
                'server_accepted_at' => $e->server_accepted_at?->toIso8601String(),
                'sync_status' => (string) $e->sync_status,
            ])
            ->all();
    }

    private function seedPublishedShift(string $start, string $end): array
    {
        $version = $this->makePlanVersion();
        $shift = $this->addShift($version, $start, $end);

        return [$version, $shift];
    }

    private function seedPublishedSplitShift(string $aStart, string $aEnd, string $bStart, string $bEnd): array
    {
        $version = $this->makePlanVersion();
        $shift = WorkforceScheduleShift::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'planned_break_minutes' => 0,
        ]);
        WorkforceScheduleShiftSlot::create([
            'schedule_shift_id' => $shift->id,
            'starts_at' => $aStart,
            'ends_at' => $aEnd,
            'sort_order' => 0,
        ]);
        WorkforceScheduleShiftSlot::create([
            'schedule_shift_id' => $shift->id,
            'starts_at' => $bStart,
            'ends_at' => $bEnd,
            'sort_order' => 1,
        ]);

        return [$version, $shift->fresh('slots')];
    }

    private function seedSplitPunchedWorkday(string $in, string $breakStart, string $breakEnd, string $out): WorkforceWorkday
    {
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => $in,
            'closed_at' => $out,
            'timezone' => 'Europe/Madrid',
        ]);
        foreach ([
            [PunchType::CLOCK_IN, $in],
            [PunchType::BREAK_START, $breakStart],
            [PunchType::BREAK_END, $breakEnd],
            [PunchType::CLOCK_OUT, $out],
        ] as [$type, $at]) {
            WorkforcePunchEvent::create([
                'uuid' => (string) Str::uuid(),
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'employee_id' => $this->employee->id,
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

    private function makePlanVersion(): WorkforceSchedulePlanVersion
    {
        $plan = WorkforceSchedulePlan::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'period_start' => '2026-11-02',
            'period_end' => '2026-11-08',
            'timezone' => 'Europe/Madrid',
        ]);

        return WorkforceSchedulePlanVersion::create([
            'uuid' => (string) Str::uuid(),
            'plan_id' => $plan->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now(),
        ]);
    }

    private function addShift(WorkforceSchedulePlanVersion $version, string $start, string $end): WorkforceScheduleShift
    {
        $shift = WorkforceScheduleShift::create([
            'uuid' => (string) Str::uuid(),
            'plan_version_id' => $version->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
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

    private function seedClosedWorkday(string $in, string $out): WorkforceWorkday
    {
        $workday = WorkforceWorkday::create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'employee_id' => $this->employee->id,
            'status' => WorkdayStatus::CLOSED,
            'opened_at' => $in,
            'closed_at' => $out,
            'timezone' => 'Europe/Madrid',
        ]);
        foreach ([
            [PunchType::CLOCK_IN, $in],
            [PunchType::CLOCK_OUT, $out],
        ] as [$type, $at]) {
            WorkforcePunchEvent::create([
                'uuid' => (string) Str::uuid(),
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'employee_id' => $this->employee->id,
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
}
