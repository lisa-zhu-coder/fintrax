<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceSchedulePlanVersion;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\SchedulePublishService;
use App\Services\Workforce\ScheduleVersionDiffService;
use App\Workforce\SchedulePlanUiStatus;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkforceAbsenceTypeSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class ScheduleMultiPublishTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Store $store;

    private Employee $employee;

    private User $admin;

    private Role $managerRole;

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
        $this->managerRole = Role::create([
            'key' => 'manager',
            'name' => 'Encargado',
            'level' => 40,
            'permissions' => [
                'hr.workforce_schedules.view' => true,
                'hr.workforce_schedules.edit' => true,
                'hr.workforce_schedules.publish' => true,
            ],
        ]);

        $this->company = Company::create(['name' => 'Empresa Multi']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Centro', 'slug' => 'centro-mp']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Karen Granados',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $this->employee->stores()->attach($this->store->id);
        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'u_'.Str::random(6),
            'name' => 'Admin',
            'email' => Str::random(6).'@test.local',
            'password' => Hash::make('password'),
            'role_id' => Role::query()->where('key', 'admin')->value('id'),
            'is_active' => true,
        ]);
        (new WorkforceAbsenceTypeSeeder())->run();
    }

    public function test_plan_statuses_unplanned_draft_published_and_unpublished_changes(): void
    {
        $diff = app(ScheduleVersionDiffService::class);
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $bundle = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin);
        $status = $diff->statusForVersions($bundle['draft'], null);
        $this->assertSame(SchedulePlanUiStatus::UNPLANNED, $status['status']);

        app(SchedulePlanService::class)->createShift($bundle['draft'], [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 09:00:00', 'ends_at' => '2026-11-30 17:00:00']],
        ], $this->admin);

        $status = $diff->statusForVersions($bundle['draft']->fresh(['shifts.slots', 'absences']), null);
        $this->assertSame(SchedulePlanUiStatus::DRAFT, $status['status']);

        app(SchedulePublishService::class)->publish($bundle['draft']->fresh(), $this->admin);
        $plan = $bundle['plan']->fresh();
        $status = $diff->statusForPlan($plan);
        $this->assertSame(SchedulePlanUiStatus::PUBLISHED, $status['status']);

        $draft = $plan->draftVersion();
        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-12-01 10:00:00', 'ends_at' => '2026-12-01 14:00:00']],
        ], $this->admin);

        $status = $diff->statusForPlan($plan->fresh());
        $this->assertSame(SchedulePlanUiStatus::UNPUBLISHED_CHANGES, $status['status']);
        $this->assertStringContainsString('Publicado', SchedulePlanUiStatus::label(SchedulePlanUiStatus::PUBLISHED));
    }

    public function test_calendar_shows_status_badges(): void
    {
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 09:00:00', 'ends_at' => '2026-11-30 13:00:00']],
        ], $this->admin);

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', ['store_id' => $this->store->id, 'week' => '2026-11-30']))
            ->assertOk()
            ->assertSee('Borrador · Sin publicar')
            ->assertSee('Publicar horarios')
            ->assertSee('schedule-keyboard-core.js', false)
            ->assertSee('Atajos del calendario')
            ->assertDontSee('Ver cambios')
            ->assertDontSee('Historial de versiones');

        app(SchedulePublishService::class)->publish($draft->fresh(), $this->admin);

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.index', ['store_id' => $this->store->id, 'week' => '2026-11-30']))
            ->assertOk()
            ->assertSee('Publicado')
            ->assertDontSee('Cambios sin publicar')
            ->assertDontSee('Ver cambios');
    }

    public function test_publish_three_weeks_in_one_batch(): void
    {
        $weeks = ['2026-11-30', '2026-12-07', '2026-12-14'];
        foreach ($weeks as $w) {
            $draft = app(SchedulePlanService::class)->getOrCreateDraft(
                $this->store,
                CarbonImmutable::parse($w, 'Europe/Madrid'),
                $this->admin,
            )['draft'];
            app(SchedulePlanService::class)->createShift($draft, [
                'employee_id' => $this->employee->id,
                'slots' => [[
                    'starts_at' => $w.' 09:00:00',
                    'ends_at' => $w.' 17:00:00',
                ]],
            ], $this->admin);
        }

        $batchId = (string) Str::uuid();
        $result = app(SchedulePublishService::class)->publishMany(
            $this->store,
            $weeks,
            $this->admin,
            $batchId,
        );

        $this->assertSame($batchId, $result['batch_id']);
        $this->assertCount(3, $result['published']);
        $this->assertSame(3, WorkforceSchedulePlanVersion::query()
            ->where('publish_batch_id', $batchId)
            ->where('status', 'published')
            ->count());
        $this->assertDatabaseHas('workforce_audit_logs', ['action' => 'schedule.batch_published']);

        // Idempotencia: mismo batch_id no duplica.
        $again = app(SchedulePublishService::class)->publishMany(
            $this->store,
            $weeks,
            $this->admin,
            $batchId,
        );
        $this->assertSame(3, WorkforceSchedulePlanVersion::query()
            ->where('publish_batch_id', $batchId)
            ->where('status', 'published')
            ->count());
        $this->assertCount(3, $again['published']);
    }

    public function test_batch_id_cannot_be_reused_for_another_store_or_week_set(): void
    {
        $otherStore = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Centro secundario',
            'slug' => 'centro-secundario-mp',
        ]);
        $this->employee->stores()->attach($otherStore->id);
        $week = '2026-11-30';
        $otherDraft = app(SchedulePlanService::class)->getOrCreateDraft(
            $otherStore,
            CarbonImmutable::parse($week, 'Europe/Madrid'),
            $this->admin,
        )['draft'];
        app(SchedulePlanService::class)->createShift($otherDraft, [
            'employee_id' => $this->employee->id,
            'slots' => [[
                'starts_at' => $week.' 09:00:00',
                'ends_at' => $week.' 17:00:00',
            ]],
        ], $this->admin);

        $batchId = (string) Str::uuid();
        app(SchedulePublishService::class)->publishMany(
            $otherStore,
            [$week],
            $this->admin,
            $batchId,
        );

        foreach ([
            [$this->store, [$week]],
            [$otherStore, ['2026-12-07']],
        ] as [$store, $weeks]) {
            try {
                app(SchedulePublishService::class)->publishMany(
                    $store,
                    $weeks,
                    $this->admin,
                    $batchId,
                );
                $this->fail('No debe reutilizarse un lote para otra tienda o semanas.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('batch_id', $e->errors());
            }
        }
    }

    public function test_batch_rolls_back_when_one_week_not_publishable(): void
    {
        $draft = app(SchedulePlanService::class)->getOrCreateDraft(
            $this->store,
            CarbonImmutable::parse('2026-11-30', 'Europe/Madrid'),
            $this->admin,
        )['draft'];
        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 09:00:00', 'ends_at' => '2026-11-30 17:00:00']],
        ], $this->admin);

        // Segunda semana vacía = sin planificar → no publicable.
        app(SchedulePlanService::class)->getOrCreateDraft(
            $this->store,
            CarbonImmutable::parse('2026-12-07', 'Europe/Madrid'),
            $this->admin,
        );

        try {
            app(SchedulePublishService::class)->publishMany(
                $this->store,
                ['2026-11-30', '2026-12-07'],
                $this->admin,
            );
            $this->fail('Se esperaba ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('weeks', $e->errors());
        }

        $this->assertSame(0, WorkforceSchedulePlanVersion::query()->where('status', 'published')->count());
    }

    public function test_stale_fingerprint_blocks_publish(): void
    {
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 09:00:00', 'ends_at' => '2026-11-30 17:00:00']],
        ], $this->admin);

        $fp = app(ScheduleVersionDiffService::class)->fingerprint($draft->fresh(['shifts.slots', 'absences']));

        app(SchedulePlanService::class)->createShift($draft->fresh(), [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-12-01 09:00:00', 'ends_at' => '2026-12-01 13:00:00']],
        ], $this->admin);

        $this->expectException(ValidationException::class);
        app(SchedulePublishService::class)->publishMany(
            $this->store,
            ['2026-11-30'],
            $this->admin,
            null,
            ['2026-11-30' => $fp],
        );
    }

    public function test_publish_vacation_deletion_and_changes_endpoint(): void
    {
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $type = WorkforceAbsenceType::query()->where('code', 'vacation')->firstOrFail();
        app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-30',
            'ends_on' => '2026-12-06',
            'coverage_mode' => 'day',
        ], $this->admin);
        app(SchedulePublishService::class)->publish($draft->fresh(), $this->admin);

        $newDraft = WorkforceSchedulePlanVersion::query()
            ->where('status', 'draft')
            ->whereHas('plan', fn ($q) => $q->where('store_id', $this->store->id)->whereDate('period_start', '2026-11-30'))
            ->orderByDesc('version')
            ->firstOrFail();
        app(SchedulePlanService::class)->deleteAbsence($newDraft->absences()->first(), $this->admin);

        $this->actingAs($this->admin)
            ->get(route('workforce.schedules.changes', [
                'store_id' => $this->store->id,
                'week' => '2026-11-30',
            ]))
            ->assertOk()
            ->assertJsonPath('status.status', 'unpublished_changes')
            ->assertJsonPath('diff.summary.absences_removed', 1);

        $review = $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.publish-review'), [
                'store_id' => $this->store->id,
                'weeks' => ['2026-11-30'],
            ])
            ->assertOk()
            ->json('review');
        $this->assertSame(1, $review['totals']['absences_removed']);

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.publish-batch'), [
                'store_id' => $this->store->id,
                'weeks' => ['2026-11-30'],
                'fingerprints' => [
                    '2026-11-30' => $review['weeks'][0]['fingerprint'],
                ],
                'batch_id' => (string) Str::uuid(),
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $published = WorkforceSchedulePlanVersion::query()
            ->where('status', 'published')
            ->whereHas('plan', fn ($q) => $q->where('store_id', $this->store->id)->whereDate('period_start', '2026-11-30'))
            ->orderByDesc('version')
            ->first();
        $this->assertSame(0, $published->absences()->count());
    }

    public function test_manager_without_store_access_forbidden(): void
    {
        $other = Store::create(['company_id' => $this->company->id, 'name' => 'Otra', 'slug' => 'otra-mp']);
        $manager = User::create([
            'company_id' => $this->company->id,
            'username' => 'm_'.Str::random(6),
            'name' => 'Manager',
            'email' => Str::random(6).'@test.local',
            'password' => Hash::make('password'),
            'role_id' => $this->managerRole->id,
            'store_id' => $other->id,
            'is_active' => true,
        ]);
        $manager->stores()->attach($other->id);

        $this->actingAs($manager)
            ->getJson(route('workforce.schedules.publish-preview', [
                'store_id' => $this->store->id,
                'month' => '2026-12-01',
            ]))
            ->assertForbidden();
    }

    public function test_publish_preview_lists_weeks(): void
    {
        $this->actingAs($this->admin)
            ->getJson(route('workforce.schedules.publish-preview', [
                'store_id' => $this->store->id,
                'month' => '2026-12-01',
            ]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonStructure(['weeks' => [['week_start', 'status', 'publishable']]]);
    }
}
