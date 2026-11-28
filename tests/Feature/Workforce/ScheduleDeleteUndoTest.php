<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceScheduleShift;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\SchedulePublishService;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkforceAbsenceTypeSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class ScheduleDeleteUndoTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Store $store;

    private Employee $employee;

    private User $admin;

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
        $this->company = Company::create(['name' => 'Empresa Undo']);
        session(['company_id' => $this->company->id]);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Centro', 'slug' => 'centro-undo']);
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

    public function test_delete_and_undo_single_shift_preserves_id(): void
    {
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $shift = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 09:00:00', 'ends_at' => '2026-11-30 17:00:00']],
        ], $this->admin);
        $originalId = (int) $shift->id;
        $fp = app(SchedulePlanService::class)->shiftContentFingerprint($shift);

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.delete-batch'), [
                'plan_version_id' => $draft->id,
                'shift_ids' => [$originalId],
            ])
            ->assertOk()
            ->assertJsonPath('shifts.0.id', $originalId)
            ->assertJsonPath('shifts.0.fingerprint', $fp);

        $this->assertTrue(WorkforceScheduleShift::withTrashed()->findOrFail($originalId)->trashed());
        $this->assertNull(WorkforceScheduleShift::query()->find($originalId));

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.restore-deleted-batch'), [
                'plan_version_id' => $draft->id,
                'shifts' => [['id' => $originalId, 'fingerprint' => $fp]],
            ])
            ->assertOk()
            ->assertJsonPath('restored_shifts.0', $originalId);

        $restored = WorkforceScheduleShift::query()->with('slots')->findOrFail($originalId);
        $this->assertFalse($restored->trashed());
        $this->assertSame(1, $restored->slots->count());
        $this->assertSame($fp, app(SchedulePlanService::class)->shiftContentFingerprint($restored));
    }

    public function test_delete_and_undo_multiple_shifts_as_one_unit(): void
    {
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $plans = app(SchedulePlanService::class);
        $a = $plans->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 09:00:00', 'ends_at' => '2026-11-30 13:00:00']],
        ], $this->admin);
        $b = $plans->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-12-01 09:00:00', 'ends_at' => '2026-12-01 13:00:00']],
        ], $this->admin);

        $delete = $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.delete-batch'), [
                'plan_version_id' => $draft->id,
                'shift_ids' => [$a->id, $b->id],
            ])
            ->assertOk()
            ->json();

        $this->assertCount(2, $delete['shifts']);

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.restore-deleted-batch'), [
                'plan_version_id' => $draft->id,
                'shifts' => $delete['shifts'],
            ])
            ->assertOk();

        $this->assertNotNull(WorkforceScheduleShift::query()->find($a->id));
        $this->assertNotNull(WorkforceScheduleShift::query()->find($b->id));
    }

    public function test_delete_and_undo_absences_including_vacation(): void
    {
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $type = WorkforceAbsenceType::query()->where('code', 'vacation')->firstOrFail();
        $absence = app(SchedulePlanService::class)->createAbsence($draft, [
            'employee_id' => $this->employee->id,
            'absence_type_id' => $type->id,
            'starts_on' => '2026-11-30',
            'ends_on' => '2026-12-02',
            'coverage_mode' => 'day',
        ], $this->admin);
        $id = (int) $absence->id;
        $fp = app(SchedulePlanService::class)->absenceContentFingerprint($absence);

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.delete-batch'), [
                'plan_version_id' => $draft->id,
                'absence_ids' => [$id],
            ])
            ->assertOk()
            ->assertJsonPath('absences.0.id', $id);

        $this->assertTrue(WorkforceScheduleAbsence::withTrashed()->findOrFail($id)->trashed());

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.restore-deleted-batch'), [
                'plan_version_id' => $draft->id,
                'absences' => [['id' => $id, 'fingerprint' => $fp]],
            ])
            ->assertOk()
            ->assertJsonPath('restored_absences.0', $id);

        $restored = WorkforceScheduleAbsence::query()->findOrFail($id);
        $this->assertSame($type->id, (int) $restored->absence_type_id);
        $this->assertSame('2026-11-30', $restored->starts_on->toDateString());
        $this->assertSame('2026-12-02', $restored->ends_on->toDateString());
    }

    public function test_redo_reletes_restored_items(): void
    {
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $shift = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 10:00:00', 'ends_at' => '2026-11-30 14:00:00']],
        ], $this->admin);

        $deleted = $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.delete-batch'), [
                'plan_version_id' => $draft->id,
                'shift_ids' => [$shift->id],
            ])
            ->assertOk()
            ->json('shifts');

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.restore-deleted-batch'), [
                'plan_version_id' => $draft->id,
                'shifts' => $deleted,
            ])
            ->assertOk();

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.redelete-restored-batch'), [
                'plan_version_id' => $draft->id,
                'shifts' => $deleted,
            ])
            ->assertOk();

        $this->assertTrue(WorkforceScheduleShift::withTrashed()->findOrFail($shift->id)->trashed());
    }

    public function test_restore_blocked_when_conflicting_shift_exists(): void
    {
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $plans = app(SchedulePlanService::class);
        $original = $plans->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 09:00:00', 'ends_at' => '2026-11-30 17:00:00']],
        ], $this->admin);

        $deleted = $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.delete-batch'), [
                'plan_version_id' => $draft->id,
                'shift_ids' => [$original->id],
            ])
            ->assertOk()
            ->json('shifts');

        $plans->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 12:00:00', 'ends_at' => '2026-11-30 16:00:00']],
        ], $this->admin);

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.restore-deleted-batch'), [
                'plan_version_id' => $draft->id,
                'shifts' => $deleted,
            ])
            ->assertStatus(422);

        $this->assertTrue(WorkforceScheduleShift::withTrashed()->findOrFail($original->id)->trashed());
    }

    public function test_stale_fingerprint_blocks_restore(): void
    {
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $shift = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 09:00:00', 'ends_at' => '2026-11-30 12:00:00']],
        ], $this->admin);

        $deleted = $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.delete-batch'), [
                'plan_version_id' => $draft->id,
                'shift_ids' => [$shift->id],
            ])
            ->assertOk()
            ->json('shifts.0');

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.restore-deleted-batch'), [
                'plan_version_id' => $draft->id,
                'shifts' => [['id' => $deleted['id'], 'fingerprint' => 'stale-'.Str::random(8)]],
            ])
            ->assertStatus(422);
    }

    public function test_batch_delete_rolls_back_if_one_missing(): void
    {
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin)['draft'];
        $shift = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 09:00:00', 'ends_at' => '2026-11-30 12:00:00']],
        ], $this->admin);

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.delete-batch'), [
                'plan_version_id' => $draft->id,
                'shift_ids' => [$shift->id, 999999],
            ])
            ->assertStatus(422);

        $this->assertNotNull(WorkforceScheduleShift::query()->find($shift->id));
    }

    public function test_cannot_restore_into_published_version(): void
    {
        $week = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');
        $bundle = app(SchedulePlanService::class)->getOrCreateDraft($this->store, $week, $this->admin);
        $draft = $bundle['draft'];
        $shift = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $this->employee->id,
            'slots' => [['starts_at' => '2026-11-30 09:00:00', 'ends_at' => '2026-11-30 12:00:00']],
        ], $this->admin);

        app(SchedulePublishService::class)->publish($draft->fresh(), $this->admin);
        $published = $bundle['plan']->fresh()->versions()->where('status', 'published')->firstOrFail();

        $newDraft = $bundle['plan']->fresh()->versions()->where('status', 'draft')->orderByDesc('version')->firstOrFail();
        $cloned = $newDraft->shifts()->firstOrFail();
        $deleted = app(SchedulePlanService::class)->deleteShift($cloned, $this->admin);

        $this->actingAs($this->admin)
            ->postJson(route('workforce.schedules.restore-deleted-batch'), [
                'plan_version_id' => $published->id,
                'shifts' => [$deleted],
            ])
            ->assertStatus(422);

        // El id eliminado sigue en el borrador (trashed), no en la publicada.
        $this->assertSame($newDraft->id, (int) WorkforceScheduleShift::withTrashed()->findOrFail($deleted['id'])->plan_version_id);
        $this->assertNotSame($shift->id, $deleted['id']);
    }
}
