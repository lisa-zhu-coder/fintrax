<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeVacationDay;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceContractProfile;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleRole;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleTemplate;
use App\Models\WorkforceShift;
use App\Services\Workforce\ContractProfileService;
use App\Services\Workforce\ScheduleCoverageService;
use App\Services\Workforce\SchedulePlanService;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkforceAbsenceTypeSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class SchedulePlanningTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Store $store;

    private Employee $employee;

    private Role $adminRole;

    private Role $managerRole;

    private User $admin;

    private User $manager;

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
                'hr.workforce_schedules.view' => true,
                'hr.workforce_schedules.edit' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Empresa Schedule']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Centro', 'slug' => 'centro']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Turno',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $this->employee->stores()->attach($this->store->id);

        $this->admin = $this->makeUser($this->adminRole->id);
        $this->manager = $this->makeUser($this->managerRole->id, $this->store->id);
        $this->manager->stores()->attach($this->store->id);

        (new WorkforceAbsenceTypeSeeder())->run();
    }

    public function test_continuous_split_and_night_shifts(): void
    {
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid'); // lunes
        $bundle = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin);
        $draft = $bundle['draft'];

        $continuous = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-02 10:00:00', 'ends_at' => '2026-11-02 16:00:00'],
            ],
        ], $this->admin);
        $this->assertSame(360, $continuous->plannedMinutes());

        $split = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-03 10:00:00', 'ends_at' => '2026-11-03 14:00:00'],
                ['starts_at' => '2026-11-03 17:00:00', 'ends_at' => '2026-11-03 21:00:00'],
            ],
        ], $this->admin);
        $this->assertSame(480, $split->plannedMinutes());

        $night = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-04 20:00:00', 'ends_at' => '2026-11-05 02:00:00'],
            ],
        ], $this->admin);
        $this->assertSame(360, $night->plannedMinutes());
    }

    public function test_schedule_roles_have_colors_and_absences_are_grey_concept(): void
    {
        $role = WorkforceScheduleRole::create([
            'company_id' => $this->company->id,
            'name' => 'Caja',
            'color' => '#25AD9F',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $this->assertSame('#25AD9F', $role->color);

        $it = WorkforceAbsenceType::query()->where('code', 'sick_leave')->first();
        $this->assertTrue($it->is_absence_block);
        $this->assertTrue($it->is_justified);
        $this->assertTrue($it->covers_scheduled_obligation);
        $this->assertFalse($it->counts_as_effective_work);

        $unjust = WorkforceAbsenceType::query()->where('code', 'unjustified_absence')->first();
        $this->assertFalse($unjust->is_justified);
        $this->assertFalse($unjust->covers_scheduled_obligation);
    }

    public function test_medical_leave_covers_obligation_without_effective_work(): void
    {
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $bundle = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin);
        $draft = $bundle['draft'];

        // L, M, V trabajados
        foreach (['2026-11-02', '2026-11-03', '2026-11-06'] as $day) {
            app(SchedulePlanService::class)->createShift($draft, [
                'employee_id' => $this->employee->id,
                'slots' => [
                    ['starts_at' => $day.' 09:00:00', 'ends_at' => $day.' 17:00:00'],
                ],
            ], $this->admin);
        }

        $it = WorkforceAbsenceType::query()->where('code', 'sick_leave')->firstOrFail();
        app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $it->id,
            'starts_on' => '2026-11-04',
            'ends_on' => '2026-11-05',
            'coverage_mode' => 'day',
        ], $this->admin);

        $summary = app(ScheduleCoverageService::class)->summarizeEmployeeWeek(
            $this->employee,
            $draft->fresh(['shifts.slots', 'absences.type']),
            $week,
            $week->addDays(6),
        );

        $this->assertSame(24 * 60, $summary['planned_work_minutes']);
        $this->assertSame(16 * 60, $summary['justified_absence_minutes']);
        $this->assertSame(40 * 60, $summary['covered_obligation_minutes']);
        $this->assertSame(0, $summary['unjustified_minutes']);
        $this->assertFalse($summary['labor_policy_final']);
    }

    public function test_unjustified_absences_only_reduce_hours_on_days_with_shifts(): void
    {
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $plans = app(SchedulePlanService::class);
        $draft = $plans->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        foreach (range(0, 4) as $offset) {
            $date = $week->addDays($offset)->toDateString();
            $plans->createShift($draft, [
                'employee_id' => $this->employee->id,
                'slots' => [['starts_at' => $date.' 09:00:00', 'ends_at' => $date.' 17:00:00']],
            ], $this->admin);
        }

        $type = WorkforceAbsenceType::query()->where('code', 'unjustified_absence')->firstOrFail();
        $calendar = route('workforce.schedules.index', [
            'store_id' => $this->store->id,
            'week' => $week->toDateString(),
        ]);

        foreach (['2026-11-07', '2026-11-08'] as $date) {
            $this->actingAs($this->admin)->postJson(route('workforce.schedules.absences.store'), [
                'plan_version_id' => $draft->id,
                'employee_id' => $this->employee->id,
                'absence_type_id' => $type->id,
                'date' => $date,
                'coverage_mode' => 'day',
            ])->assertOk();
        }

        $this->get($calendar)
            ->assertOk()
            ->assertSeeText('40:00')
            ->assertSeeText('2 faltas injustificadas');

        foreach ($draft->absences()->orderBy('starts_on')->get() as $index => $absence) {
            $date = $week->addDays($index + 2)->toDateString();
            $this->postJson(route('workforce.schedules.absences.update.post', $absence->id), [
                'employee_id' => $this->employee->id,
                'absence_type_id' => $type->id,
                'date' => $date,
                'coverage_mode' => 'day',
            ])->assertOk();
        }

        $this->get($calendar)
            ->assertOk()
            ->assertSeeText('24:00')
            ->assertSeeText('2 faltas injustificadas')
            ->assertViewHas('summaries', function (array $summaries): bool {
                $summary = $summaries[$this->employee->id];

                return $summary['covered_obligation_minutes'] === 24 * 60
                    && $summary['uncovered_minutes'] === 16 * 60;
            });
    }

    public function test_unassigned_shift_and_publish_skips_unassigned(): void
    {
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $bundle = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin);
        $draft = $bundle['draft'];

        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => null,
            'slots' => [
                ['starts_at' => '2026-11-02 10:00:00', 'ends_at' => '2026-11-02 14:00:00'],
            ],
        ], $this->admin);

        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-02 15:00:00', 'ends_at' => '2026-11-02 19:00:00'],
            ],
        ], $this->admin);

        $this->actingAs($this->admin)->post(route('workforce.schedules.publish'), [
            'plan_version_id' => $draft->id,
        ])->assertRedirect();

        $this->assertSame(1, WorkforceShift::query()->where('employee_id', $this->employee->id)->count());
        $this->assertSame(0, WorkforceShift::query()->whereNull('employee_id')->count());
        $this->assertDatabaseHas('workforce_audit_logs', ['action' => 'schedule.published']);
    }

    public function test_copy_week_and_paste_block(): void
    {
        $sourceWeek = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $targetWeek = CarbonImmutable::parse('2026-11-09', 'Europe/Madrid');
        $bundle = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $sourceWeek, $this->admin);
        $draft = $bundle['draft'];

        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-02 09:00:00', 'ends_at' => '2026-11-02 13:00:00'],
            ],
        ], $this->admin);

        $this->actingAs($this->admin)->post(route('workforce.schedules.copy-week'), [
            'store_id' => $this->store->id,
            'source_week' => $sourceWeek->toDateString(),
            'target_week' => $targetWeek->toDateString(),
            'replace_draft' => 1,
        ])->assertRedirect()->assertSessionHas('status');

        $target = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $targetWeek, $this->admin)['draft'];
        $this->assertGreaterThanOrEqual(1, $target->shifts()->count());

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.paste'), [
            'plan_version_id' => $target->id,
            'items' => [[
                'employee_id' => $this->employee->id,
                'slots' => [
                    ['starts_at' => '2026-11-10 14:00:00', 'ends_at' => '2026-11-10 18:00:00'],
                ],
            ]],
        ])->assertOk()->assertJsonPath('created', 1);

        $type = WorkforceAbsenceType::query()->where('code', 'weekly_rest')->firstOrFail();
        $this->actingAs($this->admin)->postJson(route('workforce.schedules.paste'), [
            'plan_version_id' => $target->id,
            'items' => [[
                'employee_id' => $this->employee->id,
                'absence_type_id' => $type->id,
                'starts_on' => '2026-11-12',
                'ends_on' => '2026-11-12',
                'coverage_mode' => 'day',
            ]],
        ])->assertOk()->assertJsonPath('created', 1);

        $pasted = $target->absences()->where('absence_type_id', $type->id)->first();
        $this->assertNotNull($pasted);
        $this->assertSame($this->employee->id, $pasted->employee_id);
        $this->assertSame('2026-11-12', $pasted->starts_on->toDateString());
        $this->assertSame('day', $pasted->coverage_mode);
    }

    public function test_transfer_employee_week_copy_and_swap(): void
    {
        $other = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Carla Destino',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $other->stores()->attach($this->store->id);

        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];

        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'planned_break_minutes' => 30,
            'slots' => [
                ['starts_at' => '2026-11-02 09:00:00', 'ends_at' => '2026-11-02 13:00:00'],
                ['starts_at' => '2026-11-02 15:00:00', 'ends_at' => '2026-11-02 19:00:00'],
            ],
        ], $this->admin);
        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-03 22:00:00', 'ends_at' => '2026-11-04 02:00:00'],
            ],
        ], $this->admin);
        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $other->id,
            'slots' => [
                ['starts_at' => '2026-11-05 10:00:00', 'ends_at' => '2026-11-05 14:00:00'],
            ],
        ], $this->admin);

        $originalOtherIds = $draft->shifts()->where('employee_id', $other->id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $preview = $this->actingAs($this->admin)->postJson(route('workforce.schedules.transfer-employee-week'), [
            'plan_version_id' => $draft->id,
            'from_employee_id' => $this->employee->id,
            'to_employee_id' => $other->id,
            'mode' => 'copy',
            'dry_run' => true,
        ]);
        $preview->assertOk()
            ->assertJsonPath('dry_run', true)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('replace_target_shifts', 1);
        $this->assertTrue(collect($preview->json('warnings'))->contains(
            fn ($w) => is_string($w) && str_contains($w, 'sustituirán 1 turno')
        ));

        $copy = $this->actingAs($this->admin)->postJson(route('workforce.schedules.transfer-employee-week'), [
            'plan_version_id' => $draft->id,
            'from_employee_id' => $this->employee->id,
            'to_employee_id' => $other->id,
            'mode' => 'copy',
            'dry_run' => false,
        ]);
        $copy->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(2, $draft->fresh()->shifts()->where('employee_id', $this->employee->id)->count());
        $this->assertSame(2, $draft->fresh()->shifts()->where('employee_id', $other->id)->count());

        $undoPayload = $copy->json('undo');
        $this->actingAs($this->admin)->postJson(route('workforce.schedules.undo-employee-week-transfer'), [
            'plan_version_id' => $draft->id,
            'undo' => $undoPayload,
        ])->assertOk();
        $restoredIds = $draft->fresh()->shifts()->where('employee_id', $other->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame(1, count($restoredIds));
        $this->assertEqualsCanonicalizing($originalOtherIds, $restoredIds);

        $swap = $this->actingAs($this->admin)->postJson(route('workforce.schedules.transfer-employee-week'), [
            'plan_version_id' => $draft->id,
            'from_employee_id' => $this->employee->id,
            'to_employee_id' => $other->id,
            'mode' => 'swap',
        ]);
        $swap->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(1, $draft->fresh()->shifts()->where('employee_id', $this->employee->id)->count());
        $this->assertSame(2, $draft->fresh()->shifts()->where('employee_id', $other->id)->count());

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.undo-employee-week-transfer'), [
            'plan_version_id' => $draft->id,
            'undo' => $swap->json('undo'),
        ])->assertOk();
        $this->assertSame(2, $draft->fresh()->shifts()->where('employee_id', $this->employee->id)->count());
        $this->assertSame(1, $draft->fresh()->shifts()->where('employee_id', $other->id)->count());
    }

    public function test_transfer_undo_is_blocked_when_copied_shift_was_edited(): void
    {
        $other = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Eva Destino',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $other->stores()->attach($this->store->id);

        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];

        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-02 09:00:00', 'ends_at' => '2026-11-02 17:00:00'],
            ],
        ], $this->admin);

        $copy = $this->actingAs($this->admin)->postJson(route('workforce.schedules.transfer-employee-week'), [
            'plan_version_id' => $draft->id,
            'from_employee_id' => $this->employee->id,
            'to_employee_id' => $other->id,
            'mode' => 'copy',
        ])->assertOk();

        $createdId = (int) ($copy->json('created_shift_ids.0'));
        $created = WorkforceScheduleShift::query()->findOrFail($createdId);
        $created->planned_break_minutes = 45;
        $created->save();

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.undo-employee-week-transfer'), [
            'plan_version_id' => $draft->id,
            'undo' => $copy->json('undo'),
        ])->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonFragment(['message' => 'No se puede deshacer de forma segura: El turno copiado #'.$createdId.' fue editado después de la copia.']);

        $this->assertSame(1, $draft->fresh()->shifts()->where('employee_id', $other->id)->count());
    }

    public function test_transfer_employee_week_blocks_absence_conflicts_and_keeps_absences(): void
    {
        $other = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Diego Destino',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $other->stores()->attach($this->store->id);

        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $type = WorkforceAbsenceType::query()->where('code', 'medical_leave')->first()
            ?? WorkforceAbsenceType::query()->where('is_absence_block', true)->firstOrFail();

        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-04 09:00:00', 'ends_at' => '2026-11-04 17:00:00'],
            ],
        ], $this->admin);
        app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $other->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-04',
            'ends_on' => '2026-11-04',
            'coverage_mode' => 'day',
        ], $this->admin);

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.transfer-employee-week'), [
            'plan_version_id' => $draft->id,
            'from_employee_id' => $this->employee->id,
            'to_employee_id' => $other->id,
            'mode' => 'copy',
        ])->assertStatus(422)->assertJsonPath('ok', false);

        $this->assertSame(1, $draft->fresh()->absences()->where('employee_id', $other->id)->count());
        $this->assertSame(0, $draft->fresh()->shifts()->where('employee_id', $other->id)->count());
    }

    public function test_transfer_copies_absences_without_extra_confirmation(): void
    {
        $other = $this->makeDestinationEmployee('Nuria Destino');
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $type = WorkforceAbsenceType::query()->where('code', 'weekly_rest')->firstOrFail();

        $absence = app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-02',
            'ends_on' => '2026-11-04',
            'starts_at' => '09:00:00',
            'ends_at' => '14:00:00',
            'coverage_mode' => 'half',
            'covered_minutes' => 300,
            'notes' => 'Descanso de tres días',
        ], $this->admin);

        $payload = [
            'plan_version_id' => $draft->id,
            'from_employee_id' => $this->employee->id,
            'to_employee_id' => $other->id,
            'mode' => 'copy',
        ];

        $copy = $this->actingAs($this->admin)->postJson(route('workforce.schedules.transfer-employee-week'), $payload)
            ->assertOk()
            ->assertJsonPath('ok', true);

        $cloned = $draft->fresh()->absences()->where('employee_id', $other->id)->first();
        $this->assertNotNull($cloned);
        $this->assertNotSame($absence->id, $cloned->id);
        $this->assertSame($type->id, $cloned->absence_type_id);
        $this->assertSame('2026-11-02', $cloned->starts_on->toDateString());
        $this->assertSame('2026-11-04', $cloned->ends_on->toDateString());
        $this->assertSame('half', $cloned->coverage_mode);
        $this->assertSame(300, $cloned->covered_minutes);
        $this->assertSame('Descanso de tres días', $cloned->notes);
        $this->assertNull($cloned->vacation_day_id);
        $this->assertSame(1, $draft->fresh()->absences()->where('employee_id', $this->employee->id)->count());

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.undo-employee-week-transfer'), [
            'plan_version_id' => $draft->id,
            'undo' => $copy->json('undo'),
        ])->assertOk();
        $this->assertSame(0, $draft->fresh()->absences()->where('employee_id', $other->id)->count());
        $this->assertSame(1, $draft->fresh()->absences()->where('employee_id', $this->employee->id)->count());
    }

    public function test_transfer_moves_mixed_split_shift_and_absence_and_can_be_undone(): void
    {
        $other = $this->makeDestinationEmployee('Luis Destino');
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $type = WorkforceAbsenceType::query()->where('code', 'weekly_rest')->firstOrFail();

        $split = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-02 09:00:00', 'ends_at' => '2026-11-02 13:00:00'],
                ['starts_at' => '2026-11-02 16:00:00', 'ends_at' => '2026-11-02 20:00:00'],
            ],
        ], $this->admin);
        $absence = app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-03',
            'ends_on' => '2026-11-05',
            'coverage_mode' => 'day',
        ], $this->admin);
        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $other->id,
            'slots' => [
                ['starts_at' => '2026-11-06 10:00:00', 'ends_at' => '2026-11-06 14:00:00'],
            ],
        ], $this->admin);

        $swap = $this->actingAs($this->admin)->postJson(route('workforce.schedules.transfer-employee-week'), [
            'plan_version_id' => $draft->id,
            'from_employee_id' => $this->employee->id,
            'to_employee_id' => $other->id,
            'mode' => 'swap',
        ])->assertOk()->assertJsonPath('ok', true);

        $movedSplit = $draft->fresh()->shifts()->whereKey($split->id)->with('slots')->first();
        $this->assertSame($other->id, $movedSplit->employee_id);
        $this->assertCount(2, $movedSplit->slots);
        $this->assertSame($other->id, $absence->fresh()->employee_id);
        $this->assertSame('2026-11-03', $absence->fresh()->starts_on->toDateString());
        $this->assertSame('2026-11-05', $absence->fresh()->ends_on->toDateString());
        $this->assertSame(1, $draft->fresh()->shifts()->where('employee_id', $this->employee->id)->count());

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.undo-employee-week-transfer'), [
            'plan_version_id' => $draft->id,
            'undo' => $swap->json('undo'),
        ])->assertOk();
        $this->assertSame($this->employee->id, $split->fresh()->employee_id);
        $this->assertCount(2, $split->fresh()->slots);
        $this->assertSame($this->employee->id, $absence->fresh()->employee_id);
        $this->assertSame(1, $draft->fresh()->shifts()->where('employee_id', $other->id)->count());
    }

    public function test_transfer_rejects_official_absences_vacation_conflicts_and_other_stores(): void
    {
        $other = $this->makeDestinationEmployee('Olga Destino');
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $type = WorkforceAbsenceType::query()->where('code', 'weekly_rest')->firstOrFail();

        $shift = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-02 09:00:00', 'ends_at' => '2026-11-02 17:00:00'],
            ],
        ], $this->admin);
        $official = app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-03',
            'ends_on' => '2026-11-03',
            'coverage_mode' => 'day',
        ], $this->admin);
        $vacation = EmployeeVacationDay::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'date' => '2026-11-03',
        ]);
        $official->vacation_day_id = $vacation->id;
        $official->save();

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.transfer-employee-week'), [
            'plan_version_id' => $draft->id,
            'from_employee_id' => $this->employee->id,
            'to_employee_id' => $other->id,
            'mode' => 'swap',
        ])->assertStatus(422)->assertJsonPath('ok', false);

        $this->assertSame($this->employee->id, $shift->fresh()->employee_id);
        $this->assertSame($this->employee->id, $official->fresh()->employee_id);
        $this->assertSame($vacation->id, $official->fresh()->vacation_day_id);
        $this->assertSame(0, $draft->fresh()->shifts()->where('employee_id', $other->id)->count());

        $official->vacation_day_id = null;
        $official->save();
        EmployeeVacationDay::create([
            'company_id' => $this->company->id,
            'employee_id' => $other->id,
            'date' => '2026-11-02',
        ]);

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.transfer-employee-week'), [
            'plan_version_id' => $draft->id,
            'from_employee_id' => $this->employee->id,
            'to_employee_id' => $other->id,
            'mode' => 'copy',
        ])->assertStatus(422)->assertJsonPath('ok', false);
        $this->assertSame(0, $draft->fresh()->shifts()->where('employee_id', $other->id)->count());
        $this->assertSame(0, $draft->fresh()->absences()->where('employee_id', $other->id)->count());

        $draft->status = 'published';
        $draft->save();
        $this->actingAs($this->admin)->postJson(route('workforce.schedules.transfer-employee-week'), [
            'plan_version_id' => $draft->id,
            'from_employee_id' => $this->employee->id,
            'to_employee_id' => $other->id,
            'mode' => 'copy',
        ])->assertStatus(422);
        $this->assertSame($this->employee->id, $shift->fresh()->employee_id);

        $otherStore = Store::create(['company_id' => $this->company->id, 'name' => 'Ajena', 'slug' => 'ajena']);
        $outsider = $this->makeUser($this->managerRole->id, $otherStore->id);
        $outsider->stores()->attach($otherStore->id);
        $draft->status = 'draft';
        $draft->save();
        $this->actingAs($outsider)->postJson(route('workforce.schedules.transfer-employee-week'), [
            'plan_version_id' => $draft->id,
            'from_employee_id' => $this->employee->id,
            'to_employee_id' => $other->id,
            'mode' => 'swap',
        ])->assertForbidden();
        $this->assertSame($this->employee->id, $official->fresh()->employee_id);
    }

    public function test_delete_batch_removes_shifts_absences_and_mixed_selection_with_undo(): void
    {
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $type = WorkforceAbsenceType::query()->where('code', 'weekly_rest')->firstOrFail();

        $keptShift = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-06 09:00:00', 'ends_at' => '2026-11-06 17:00:00'],
            ],
        ], $this->admin);
        $shift = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-02 09:00:00', 'ends_at' => '2026-11-02 13:00:00'],
                ['starts_at' => '2026-11-02 16:00:00', 'ends_at' => '2026-11-02 20:00:00'],
            ],
        ], $this->admin);
        $absence = app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-03',
            'ends_on' => '2026-11-05',
            'coverage_mode' => 'day',
        ], $this->admin);

        $onlyShift = $this->actingAs($this->admin)->postJson(route('workforce.schedules.delete-batch'), [
            'plan_version_id' => $draft->id,
            'shift_ids' => [$shift->id],
            'absence_ids' => [],
        ])->assertOk();
        $this->assertNull(WorkforceScheduleShift::query()->find($shift->id));
        $this->assertNotNull($absence->fresh());
        $this->assertNotNull($keptShift->fresh());

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.restore-deleted-batch'), [
            'plan_version_id' => $draft->id,
            'shifts' => $onlyShift->json('shifts'),
            'absences' => [],
        ])->assertOk();
        $restoredShift = WorkforceScheduleShift::query()->with('slots')->find($shift->id);
        $this->assertNotNull($restoredShift);
        $this->assertCount(2, $restoredShift->slots);

        $onlyAbsence = $this->actingAs($this->admin)->postJson(route('workforce.schedules.delete-batch'), [
            'plan_version_id' => $draft->id,
            'shift_ids' => [],
            'absence_ids' => [$absence->id],
        ])->assertOk();
        $this->assertNull(WorkforceScheduleAbsence::query()->find($absence->id));
        $this->assertNotNull(WorkforceScheduleShift::query()->find($shift->id));

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.restore-deleted-batch'), [
            'plan_version_id' => $draft->id,
            'shifts' => [],
            'absences' => $onlyAbsence->json('absences'),
        ])->assertOk();
        $restoredAbsence = WorkforceScheduleAbsence::query()->find($absence->id);
        $this->assertNotNull($restoredAbsence);
        $this->assertSame('2026-11-03', $restoredAbsence->starts_on->toDateString());
        $this->assertSame('2026-11-05', $restoredAbsence->ends_on->toDateString());

        $mixed = $this->actingAs($this->admin)->postJson(route('workforce.schedules.delete-batch'), [
            'plan_version_id' => $draft->id,
            'shift_ids' => [$shift->id],
            'absence_ids' => [$absence->id],
        ])->assertOk();
        $this->assertNull(WorkforceScheduleShift::query()->find($shift->id));
        $this->assertNull(WorkforceScheduleAbsence::query()->find($absence->id));
        $this->assertNotNull($keptShift->fresh());

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.restore-deleted-batch'), [
            'plan_version_id' => $draft->id,
            'shifts' => $mixed->json('shifts'),
            'absences' => $mixed->json('absences'),
        ])->assertOk();
        $this->assertNotNull(WorkforceScheduleShift::query()->find($shift->id));
        $this->assertNotNull(WorkforceScheduleAbsence::query()->find($absence->id));

        $vacation = EmployeeVacationDay::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'date' => '2026-11-03',
        ]);
        $absence->vacation_day_id = $vacation->id;
        $absence->save();

        $this->actingAs($this->admin)->postJson(route('workforce.schedules.delete-batch'), [
            'plan_version_id' => $draft->id,
            'shift_ids' => [$shift->id],
            'absence_ids' => [$absence->id],
        ])->assertStatus(422);
        $this->assertNotNull($shift->fresh());
        $this->assertNotNull($absence->fresh());
        $this->assertSame($vacation->id, $absence->fresh()->vacation_day_id);

        $draft->status = 'published';
        $draft->save();
        $this->actingAs($this->admin)->postJson(route('workforce.schedules.delete-batch'), [
            'plan_version_id' => $draft->id,
            'shift_ids' => [$shift->id],
            'absence_ids' => [$absence->id],
        ])->assertStatus(422);
        $this->assertNotNull($shift->fresh());

        $draft->status = 'draft';
        $draft->save();
        $absence->vacation_day_id = null;
        $absence->save();
        $otherStore = Store::create(['company_id' => $this->company->id, 'name' => 'Ajena Borrado', 'slug' => 'ajena-borrado']);
        $outsider = $this->makeUser($this->managerRole->id, $otherStore->id);
        $outsider->stores()->attach($otherStore->id);
        $this->actingAs($outsider)->postJson(route('workforce.schedules.delete-batch'), [
            'plan_version_id' => $draft->id,
            'shift_ids' => [$shift->id],
            'absence_ids' => [$absence->id],
        ])->assertForbidden();
        $this->assertNotNull($shift->fresh());
        $this->assertNotNull($absence->fresh());
    }

    public function test_paste_block_applies_to_multiple_cells_and_skips_conflicts(): void
    {
        $other = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Bruno Turno',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $other->stores()->attach($this->store->id);

        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];

        // Conflicto previo el miércoles de Ana.
        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-04 09:00:00', 'ends_at' => '2026-11-04 17:00:00'],
            ],
        ], $this->admin);

        $response = $this->actingAs($this->admin)->postJson(route('workforce.schedules.paste'), [
            'plan_version_id' => $draft->id,
            'items' => [
                [
                    'employee_id' => $this->employee->id,
                    'planned_break_minutes' => 30,
                    'slots' => [
                        ['starts_at' => '2026-11-03 09:00:00', 'ends_at' => '2026-11-03 17:00:00'],
                    ],
                ],
                [
                    'employee_id' => $this->employee->id,
                    'planned_break_minutes' => 30,
                    'slots' => [
                        ['starts_at' => '2026-11-04 09:00:00', 'ends_at' => '2026-11-04 17:00:00'],
                    ],
                ],
                [
                    'employee_id' => $other->id,
                    'planned_break_minutes' => 30,
                    'slots' => [
                        ['starts_at' => '2026-11-05 09:00:00', 'ends_at' => '2026-11-05 17:00:00'],
                    ],
                ],
                // Duplicado accidental: debe ignorarse.
                [
                    'employee_id' => $other->id,
                    'planned_break_minutes' => 30,
                    'slots' => [
                        ['starts_at' => '2026-11-05 09:00:00', 'ends_at' => '2026-11-05 17:00:00'],
                    ],
                ],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('created', 2)
            ->assertJsonCount(1, 'errors');

        $this->assertSame(1, $draft->shifts()->where('employee_id', $this->employee->id)
            ->whereHas('slots', fn ($q) => $q->whereDate('starts_at', '2026-11-03'))->count());
        $this->assertSame(1, $draft->shifts()->where('employee_id', $other->id)->count());
        // El miércoles conflictivo no se duplica.
        $this->assertSame(1, $draft->shifts()->where('employee_id', $this->employee->id)
            ->whereHas('slots', fn ($q) => $q->whereDate('starts_at', '2026-11-04'))->count());
    }

    public function test_template_and_manager_store_scope(): void
    {
        $tpl = app(\App\Services\Workforce\ScheduleTemplateService::class)->createTemplate([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name' => 'Mañana',
            'slots' => [
                ['starts_at' => '09:00', 'ends_at' => '14:00', 'ends_next_day' => false],
            ],
        ], $this->admin);
        $this->assertInstanceOf(WorkforceScheduleTemplate::class, $tpl);

        $otherStore = Store::create(['company_id' => $this->company->id, 'name' => 'Otra', 'slug' => 'otra']);
        $this->actingAs($this->manager)->get(route('workforce.schedules.index', [
            'store_id' => $otherStore->id,
            'week' => '2026-11-02',
        ]))->assertForbidden();

        $this->actingAs($this->manager)->get(route('workforce.schedules.index', [
            'store_id' => $this->store->id,
            'week' => '2026-11-02',
        ]))->assertOk()->assertSee('Planificación semanal')->assertSee('Sin asignar');
    }

    public function test_unauthorized_cannot_edit_schedules(): void
    {
        $viewer = Role::create([
            'key' => 'viewer_sched',
            'name' => 'Viewer',
            'level' => 5,
            'permissions' => ['hr.workforce_schedules.view' => true],
        ]);
        $user = $this->makeUser($viewer->id, $this->store->id);
        $user->stores()->attach($this->store->id);

        $week = CarbonImmutable::parse('2026-11-02');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];

        $this->actingAs($user)->post(route('workforce.schedules.shifts.store'), [
            'plan_version_id' => $draft->id,
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-02 10:00:00', 'ends_at' => '2026-11-02 12:00:00'],
            ],
        ])->assertForbidden();
    }

    public function test_overlap_conflict_is_rejected(): void
    {
        $week = CarbonImmutable::parse('2026-11-02');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];

        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-02 10:00:00', 'ends_at' => '2026-11-02 14:00:00'],
            ],
        ], $this->admin);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-02 13:00:00', 'ends_at' => '2026-11-02 17:00:00'],
            ],
        ], $this->admin);
    }

    public function test_day_and_month_views_render(): void
    {
        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.day', [
                'store_id' => $this->store->id,
                'date' => '2026-11-02',
            ]))
            ->assertOk()
            ->assertSee('Planificación diaria');

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.month', [
                'store_id' => $this->store->id,
                'date' => '2026-11-02',
            ]))
            ->assertOk()
            ->assertSee('Planificación mensual')
            ->assertSee('data-mode="month"', false)
            ->assertDontSee('Historial de versiones')
            ->assertDontSee('Ver cambios');

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-21',
            ]))
            ->assertOk()
            ->assertSee('16/11/2026')
            ->assertSee('22/11/2026')
            ->assertSee('id="schedule-jump-button"', false)
            ->assertSee('data-mode="week"', false);

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.day', [
                'store_id' => $this->store->id,
                'date' => '2026-11-21',
            ]))
            ->assertOk()
            ->assertSee('21/11/2026')
            ->assertSee('data-mode="day"', false);
    }

    public function test_empty_optional_slot_no_longer_triggers_validation_required(): void
    {
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];

        // Bug original: slots[1] vacío hacía fallar slots.*.starts_at required → "validation.required"
        $this->actingAs($this->admin)->post(route('workforce.schedules.shifts.store'), [
            'plan_version_id' => $draft->id,
            'employee_id' => $this->employee->id,
            'slots' => [
                ['starts_at' => '2026-11-02T09:00', 'ends_at' => '2026-11-02T14:00'],
                ['starts_at' => '', 'ends_at' => ''],
            ],
        ])->assertRedirect()->assertSessionHas('status')->assertSessionHasNoErrors();

        $this->assertSame(1, $draft->shifts()->count());
    }

    public function test_create_shift_from_cell_with_date_and_times(): void
    {
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $role = WorkforceScheduleRole::create([
            'company_id' => $this->company->id,
            'name' => 'Sala',
            'color' => '#224D5F',
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)->post(route('workforce.schedules.shifts.store'), [
            'plan_version_id' => $draft->id,
            'employee_id' => $this->employee->id,
            'schedule_role_id' => $role->id,
            'date' => '2026-11-03',
            'start_time' => '10:00',
            'end_time' => '14:00',
            'planned_break_minutes' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $shift = $draft->shifts()->with('slots')->first();
        $this->assertNotNull($shift);
        $this->assertSame($role->id, $shift->schedule_role_id);
        $this->assertSame(240, $shift->plannedMinutes());
    }

    public function test_create_unassigned_and_absence_from_cell_payload(): void
    {
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];

        $this->actingAs($this->admin)->post(route('workforce.schedules.shifts.store'), [
            'plan_version_id' => $draft->id,
            'employee_id' => null,
            'date' => '2026-11-02',
            'start_time' => '18:00',
            'end_time' => '22:00',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($draft->shifts()->whereNull('employee_id')->exists());

        $type = WorkforceAbsenceType::query()->where('code', 'vacation')->firstOrFail();
        $this->actingAs($this->admin)->post(route('workforce.schedules.absences.store'), [
            'plan_version_id' => $draft->id,
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'date' => '2026-11-04',
            'coverage_mode' => 'day',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $absence = $draft->absences()->with('type')->first();
        $this->assertTrue($absence->type->is_absence_block);
        $this->assertSame('2026-11-04', $absence->starts_on->toDateString());
    }

    public function test_calendar_defaults_absence_type_to_weekly_rest(): void
    {
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin);
        $type = WorkforceAbsenceType::query()->where('code', 'weekly_rest')->firstOrFail();

        $html = $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', [
                'store_id' => $this->store->id,
                'week' => $week->toDateString(),
            ]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/id="absence_type_id"[\s\S]*?<option[^>]*value="'.$type->id.'"[^>]*\bselected\b/u',
            $html
        );
        $this->assertStringContainsString('data-code="weekly_rest"', $html);
    }

    public function test_store_absences_for_multiple_cells(): void
    {
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $type = WorkforceAbsenceType::query()->where('code', 'weekly_rest')->firstOrFail();
        $other = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Luis Descanso',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $other->stores()->attach($this->store->id);

        foreach ([
            ['employee_id' => $this->employee->id, 'date' => '2026-11-02'],
            ['employee_id' => $this->employee->id, 'date' => '2026-11-03'],
            ['employee_id' => $other->id, 'date' => '2026-11-02'],
        ] as $target) {
            $this->actingAs($this->admin)->postJson(route('workforce.schedules.absences.store'), [
                'plan_version_id' => $draft->id,
                'employee_id' => $target['employee_id'],
                'absence_type_id' => $type->id,
                'date' => $target['date'],
                'coverage_mode' => 'day',
            ])->assertOk();
        }

        $this->assertSame(3, $draft->absences()->count());
        $this->assertSame(
            ['2026-11-02', '2026-11-02', '2026-11-03'],
            $draft->absences()->orderBy('starts_on')->orderBy('employee_id')->pluck('starts_on')->map->toDateString()->all()
        );
    }

    public function test_edit_shift_and_absence_and_publish(): void
    {
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $shift = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-02 09:00:00', 'ends_at' => '2026-11-02 13:00:00']],
        ], $this->admin);

        $this->actingAs($this->admin)->post(route('workforce.schedules.shifts.update.post', $shift), [
            'date' => '2026-11-02',
            'start_time' => '10:00',
            'end_time' => '16:00',
            'employee_id' => $this->employee->id,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(360, $shift->fresh('slots')->plannedMinutes());

        $type = WorkforceAbsenceType::query()->where('code', 'personal_affairs')->firstOrFail();
        $absence = app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-05',
            'ends_on' => '2026-11-05',
            'coverage_mode' => 'day',
        ], $this->admin);

        $this->actingAs($this->admin)->post(route('workforce.schedules.absences.update.post', $absence), [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'date' => '2026-11-06',
            'coverage_mode' => 'half',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('2026-11-06', $absence->fresh()->starts_on->toDateString());
        $this->assertSame('half', $absence->fresh()->coverage_mode);

        $this->actingAs($this->admin)->post(route('workforce.schedules.publish'), [
            'plan_version_id' => $draft->id,
        ])->assertRedirect();

        $this->assertSame(1, WorkforceShift::query()->where('employee_id', $this->employee->id)->count());
    }

    public function test_calendar_shows_cell_editor_and_spanish_validation_message(): void
    {
        app()->setLocale('es');
        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-02',
            ]))
            ->assertOk()
            ->assertSee('schedule-drawer')
            ->assertSee('Sin asignar')
            ->assertSee('Turno')
            ->assertSee('Ausencia')
            ->assertSee('schedule-row-handle')
            ->assertSee('modal-row-pick-employee')
            ->assertSee('Elegir empleado destino')
            ->assertSee('Copiar horarios')
            ->assertSee('Intercambiar horarios');

        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];

        $response = $this->actingAs($this->admin)->from(route('workforce.schedules.index'))->post(route('workforce.schedules.shifts.store'), [
            'plan_version_id' => $draft->id,
            'employee_id' => $this->employee->id,
            // sin date/times ni slots válidos
            'slots' => [
                ['starts_at' => '', 'ends_at' => ''],
            ],
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors();
        $errors = session('errors')->all();
        $joined = implode(' ', $errors);
        $this->assertStringNotContainsString('validation.required', $joined);
        $this->assertTrue(
            str_contains($joined, 'obligator') || str_contains($joined, 'franja'),
            'Mensaje esperado en español, recibido: '.$joined
        );
    }

    public function test_role_color_is_persisted(): void
    {
        $this->actingAs($this->admin)->post(route('workforce.schedule-roles.store'), [
            'name' => 'Barra',
            'color' => '#F97316',
            'sort_order' => 2,
            'is_active' => 1,
        ])->assertRedirect();

        $role = WorkforceScheduleRole::query()->where('name', 'Barra')->first();
        $this->assertNotNull($role);
        $this->assertSame('#F97316', $role->color);
    }

    public function test_vacation_remains_visible_on_calendar_after_publish_and_reload(): void
    {
        $week = CarbonImmutable::parse('2026-11-09', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $type = WorkforceAbsenceType::query()->where('code', 'vacation')->firstOrFail();
        $this->assertFalse((bool) $type->copy_allowed);

        app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-09',
            'ends_on' => '2026-11-15',
            'coverage_mode' => 'day',
        ], $this->admin);

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-09',
            ]))
            ->assertOk()
            ->assertSee('Vacaciones')
            ->assertSee('schedule-absence')
            ->assertSee('bg-slate-300');

        $this->actingAs($this->admin)->post(route('workforce.schedules.publish'), [
            'plan_version_id' => $draft->id,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $published = WorkforceSchedulePlanVersion::query()
            ->where('status', 'published')
            ->whereHas('plan', fn ($q) => $q->where('store_id', $this->store->id)->whereDate('period_start', '2026-11-09'))
            ->first();
        $this->assertNotNull($published);
        $this->assertSame(1, $published->absences()->count());

        $newDraft = WorkforceSchedulePlanVersion::query()
            ->where('status', 'draft')
            ->where('plan_id', $published->plan_id)
            ->orderByDesc('version')
            ->first();
        $this->assertNotNull($newDraft);
        $this->assertSame(1, $newDraft->absences()->count());
        $this->assertSame('vacation', $newDraft->absences()->first()->type->code);

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-09',
            ]))
            ->assertOk()
            ->assertSee('Vacaciones')
            ->assertSee('schedule-absence')
            ->assertSee('bg-slate-300');
    }

    public function test_calendar_shows_effective_contract_hours_for_viewed_week_and_midweek_change(): void
    {
        $this->employee->update(['full_name' => 'Karen Granados', 'hours' => 36]);
        $svc = app(ContractProfileService::class);
        $p36 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '36h',
            'weekly_hours' => 36,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $p40 = WorkforceContractProfile::create([
            'company_id' => $this->company->id,
            'name' => '40h',
            'weekly_hours' => 40,
            'schedule_type' => 'weekly_hours',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $svc->assignToEmployee($this->admin, $this->employee, $p36, ['valid_from' => '2026-01-01']);
        $svc->assignTemporaryChange($this->admin, $this->employee, [
            'contract_profile_id' => $p40->id,
            'valid_from' => '2026-12-01',
            'valid_to' => '2026-12-31',
            'reason' => 'Campaña Navidad',
        ]);

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-23',
            ]))
            ->assertOk()
            ->assertSee('Contrato 36 h', false);

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', [
                'store_id' => $this->store->id,
                'week' => '2026-12-07',
            ]))
            ->assertOk()
            ->assertSee('Contrato 40 h', false)
            ->assertDontSee('Contrato 36 h', false);

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', [
                'store_id' => $this->store->id,
                'week' => '2027-01-04',
            ]))
            ->assertOk()
            ->assertSee('Contrato 36 h', false);

        // Mitad de semana: lun 30/11 = 36, mar 01/12 = 40.
        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', [
                'store_id' => $this->store->id,
                'week' => '2026-11-30',
            ]))
            ->assertOk()
            ->assertSee('Contrato 36 / 40 h', false);

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.day', [
                'store_id' => $this->store->id,
                'date' => '2026-12-15',
            ]))
            ->assertOk()
            ->assertSee('Contrato 40 h', false);
    }

    public function test_intentional_absence_deletion_persists_after_reload(): void
    {
        $week = CarbonImmutable::parse('2026-10-05', 'Europe/Madrid');
        $bundle = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin);
        $draft = $bundle['draft'];
        $type = WorkforceAbsenceType::query()->where('code', 'vacation')->firstOrFail();

        app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-10-05',
            'ends_on' => '2026-10-11',
            'coverage_mode' => 'day',
        ], $this->admin);

        $this->actingAs($this->admin)->post(route('workforce.schedules.publish'), [
            'plan_version_id' => $draft->id,
        ])->assertRedirect();

        $published = WorkforceSchedulePlanVersion::query()
            ->where('status', 'published')
            ->whereHas('plan', fn ($q) => $q->where('store_id', $this->store->id)->whereDate('period_start', '2026-10-05'))
            ->firstOrFail();

        $workDraft = WorkforceSchedulePlanVersion::query()
            ->where('status', 'draft')
            ->where('plan_id', $published->plan_id)
            ->orderByDesc('version')
            ->firstOrFail();

        $this->assertSame(1, $workDraft->absences()->count());
        $absence = $workDraft->absences()->first();
        app(SchedulePlanService::class)->deleteAbsence($absence, $this->admin);

        $reloaded = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $this->assertSame(0, $reloaded->absences()->count());
        $this->assertSame(1, $published->fresh()->absences()->count());

        $status = app(\App\Services\Workforce\ScheduleVersionDiffService::class)
            ->statusForVersions($reloaded->fresh(['shifts', 'absences']), $published->fresh(['shifts', 'absences']));
        $this->assertSame('unpublished_changes', $status['status']);
    }

    public function test_absence_with_shift_same_week_stays_after_publish(): void
    {
        $week = CarbonImmutable::parse('2026-11-16', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $type = WorkforceAbsenceType::query()->where('code', 'vacation')->firstOrFail();

        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-17 09:00:00', 'ends_at' => '2026-11-17 13:00:00']],
        ], $this->admin);

        app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-18',
            'ends_on' => '2026-11-18',
            'coverage_mode' => 'day',
        ], $this->admin);

        $this->actingAs($this->admin)->post(route('workforce.schedules.publish'), [
            'plan_version_id' => $draft->id,
        ])->assertRedirect();

        $newDraft = WorkforceSchedulePlanVersion::query()
            ->where('status', 'draft')
            ->whereHas('plan', fn ($q) => $q->where('store_id', $this->store->id)->whereDate('period_start', '2026-11-16'))
            ->orderByDesc('version')
            ->first();

        $this->assertNotNull($newDraft);
        $this->assertSame(1, $newDraft->shifts()->count());
        $this->assertSame(1, $newDraft->absences()->count());
        $this->assertSame(1, WorkforceScheduleAbsence::query()->where('plan_version_id', $newDraft->id)->count());
    }

    private function makeDestinationEmployee(string $name): Employee
    {
        $other = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => $name,
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $other->stores()->attach($this->store->id);

        return $other;
    }

    private function makeUser(int $roleId, ?int $storeId = null): User
    {
        return User::create([
            'company_id' => $this->company->id,
            'username' => 'u_'.Str::random(6),
            'name' => 'User',
            'email' => Str::random(6).'@test.local',
            'password' => Hash::make('password'),
            'role_id' => $roleId,
            'store_id' => $storeId,
            'is_active' => true,
        ]);
    }
}
