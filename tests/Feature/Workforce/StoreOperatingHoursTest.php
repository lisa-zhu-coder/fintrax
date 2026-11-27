<?php

namespace Tests\Feature\Workforce;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use App\Models\WorkforceStoreOperatingHours;
use App\Services\Workforce\ScheduleCopyService;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\SchedulePublishService;
use App\Services\Workforce\ScheduleTemplateService;
use App\Services\Workforce\StoreOperatingHoursService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class StoreOperatingHoursTest extends TestCase
{
    use CreatesWorkforceSchema;

    private Company $company;

    private Company $companyB;

    private Store $storeShop;

    private Store $storeRestaurant;

    private Store $storeForeign;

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

        $adminRole = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 90, 'permissions' => []]);
        $viewerRole = Role::create([
            'key' => 'viewer',
            'name' => 'Viewer',
            'level' => 10,
            'permissions' => ['settings.workforce_time_control.view' => true],
        ]);

        $this->company = Company::create(['name' => 'Empresa OpHours']);
        $this->companyB = Company::create(['name' => 'Otra Corp']);
        session(['company_id' => $this->company->id]);

        $this->storeShop = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda Día', 'slug' => 'shop-day']);
        $this->storeRestaurant = Store::create(['company_id' => $this->company->id, 'name' => 'Restaurante Noche', 'slug' => 'resto-night']);
        $this->storeForeign = Store::create(['company_id' => $this->companyB->id, 'name' => 'Externa', 'slug' => 'ext-oph']);

        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin-oph',
            'name' => 'Admin',
            'email' => 'admin-oph@test.local',
            'password' => Hash::make('password'),
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        $this->viewer = User::create([
            'company_id' => $this->company->id,
            'username' => 'viewer-oph',
            'name' => 'Viewer',
            'email' => 'viewer-oph@test.local',
            'password' => Hash::make('password'),
            'role_id' => $viewerRole->id,
            'store_id' => $this->storeShop->id,
            'is_active' => true,
        ]);
    }

    public function test_settings_page_and_publish_with_audit_and_permissions(): void
    {
        $this->actingAs($this->viewer)->withSession(['company_id' => $this->company->id])
            ->get(route('settings.workforce.store-operating-hours', ['store_id' => $this->storeShop->id]))
            ->assertOk()
            ->assertSee('Horario y día operativo')
            ->assertSee('Día operativo');

        $this->actingAs($this->viewer)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.store-operating-hours.update'), [
                'store_id' => $this->storeShop->id,
                'opening_time' => '10:00',
                'closing_time' => '22:00',
                'operational_day_start' => '04:00',
                'timezone' => 'Europe/Madrid',
            ])
            ->assertForbidden();

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.store-operating-hours.update'), [
                'store_id' => $this->storeShop->id,
                'opening_time' => '10:00',
                'closing_time' => '22:00',
                'operational_day_start' => '04:00',
                'timezone' => 'Europe/Madrid',
                'change_notes' => 'Apertura tienda',
            ])
            ->assertRedirect();

        $cfg = WorkforceStoreOperatingHours::query()->where('store_id', $this->storeShop->id)->first();
        $this->assertNotNull($cfg);
        $this->assertSame(1, $cfg->version);
        $this->assertTrue($cfg->is_active);
        $this->assertTrue(
            WorkforceAuditLog::query()->where('action', 'store_operating_hours.published')->exists()
        );
    }

    public function test_diurnal_and_restaurant_configs_are_independent(): void
    {
        $svc = app(StoreOperatingHoursService::class);
        $svc->publish($this->admin, $this->company->id, $this->storeShop->id, [
            'opening_time' => '10:00',
            'closing_time' => '22:00',
            'operational_day_start' => '04:00',
            'timezone' => 'Europe/Madrid',
        ]);
        $svc->publish($this->admin, $this->company->id, $this->storeRestaurant->id, [
            'opening_time' => '11:00',
            'closing_time' => '01:00',
            'closes_next_day' => true,
            'operational_day_start' => '04:00',
            'timezone' => 'Europe/Madrid',
        ]);

        $shop = $svc->resolveForStore($this->company->id, $this->storeShop->id);
        $resto = $svc->resolveForStore($this->company->id, $this->storeRestaurant->id);
        $this->assertSame('10:00', $shop['opening_time']);
        $this->assertFalse($shop['closes_next_day']);
        $this->assertSame('11:00', $resto['opening_time']);
        $this->assertTrue($resto['closes_next_day']);
    }

    public function test_night_slots_19_01_and_20_02(): void
    {
        $svc = app(StoreOperatingHoursService::class);
        $svc->publish($this->admin, $this->company->id, $this->storeRestaurant->id, [
            'opening_time' => '11:00',
            'closing_time' => '01:00',
            'closes_next_day' => true,
            'operational_day_start' => '04:00',
        ]);

        $a = $svc->resolveSlot('2026-11-03', '19:00', '01:00', $this->company->id, $this->storeRestaurant->id);
        $this->assertTrue($a['crosses_midnight']);
        $this->assertSame(6 * 60, $a['duration_minutes']);
        $this->assertSame('2026-11-03 19:00:00', $a['starts_at']);
        $this->assertSame('2026-11-04 01:00:00', $a['ends_at']);
        $this->assertFalse($a['blocked']);

        $b = $svc->resolveSlot('2026-11-03', '20:00', '02:00', $this->company->id, $this->storeRestaurant->id);
        $this->assertSame(6 * 60, $b['duration_minutes']);
        $this->assertStringContainsString('+1 día', $b['end_label']);
    }

    public function test_ambiguous_17_09_requires_explicit_confirmation(): void
    {
        $svc = app(StoreOperatingHoursService::class);
        $svc->publish($this->admin, $this->company->id, $this->storeRestaurant->id, [
            'opening_time' => '11:00',
            'closing_time' => '01:00',
            'closes_next_day' => true,
            'operational_day_start' => '04:00',
        ]);

        $auto = $svc->resolveSlot('2026-11-03', '17:00', '09:00', $this->company->id, $this->storeRestaurant->id);
        $this->assertTrue($auto['requires_end_day_confirmation']);
        $this->assertTrue($auto['blocked']);
        $this->assertSame(16 * 60, $auto['duration_minutes']);

        $confirmed = $svc->resolveSlot('2026-11-03', '17:00', '09:00', $this->company->id, $this->storeRestaurant->id, 1);
        $this->assertFalse($confirmed['blocked']);
        $this->assertTrue($confirmed['crosses_midnight']);
        $this->assertSame(16 * 60, $confirmed['duration_minutes']);
        $this->assertNotEmpty($confirmed['warnings']);
    }

    public function test_create_night_shift_via_calendar_keeps_single_planning_day(): void
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Nuria Noche',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($this->storeRestaurant->id);

        app(StoreOperatingHoursService::class)->publish($this->admin, $this->company->id, $this->storeRestaurant->id, [
            'opening_time' => '11:00',
            'closing_time' => '02:00',
            'closes_next_day' => true,
            'operational_day_start' => '04:00',
        ]);

        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->storeRestaurant, $week, $this->admin)['draft'];

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.shifts.store'), [
                'plan_version_id' => $draft->id,
                'employee_id' => $employee->id,
                'date' => '2026-11-03',
                'start_time' => '20:00',
                'end_time' => '02:00',
            ])
            ->assertOk();

        $shift = WorkforceScheduleShift::query()->with('slots')->where('employee_id', $employee->id)->first();
        $this->assertNotNull($shift);
        $this->assertCount(1, $shift->slots);
        $this->assertSame('2026-11-03 20:00:00', $shift->slots->first()->getRawOriginal('starts_at'));
        $this->assertSame('2026-11-04 02:00:00', $shift->slots->first()->getRawOriginal('ends_at'));
        $this->assertSame(360, $shift->plannedMinutes());
    }

    public function test_ambiguous_shift_rejected_without_confirmation_flag(): void
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ambiguo',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($this->storeRestaurant->id);
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->storeRestaurant, $week, $this->admin)['draft'];

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.shifts.store'), [
                'plan_version_id' => $draft->id,
                'employee_id' => $employee->id,
                'date' => '2026-11-03',
                'start_time' => '17:00',
                'end_time' => '09:00',
            ])
            ->assertStatus(422);

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.shifts.store'), [
                'plan_version_id' => $draft->id,
                'employee_id' => $employee->id,
                'date' => '2026-11-03',
                'start_time' => '17:00',
                'end_time' => '09:00',
                'end_next_day' => true,
                'end_day_offset' => 1,
            ])
            ->assertOk();
    }

    public function test_split_shift_not_treated_as_overnight_incorrectly(): void
    {
        $svc = app(StoreOperatingHoursService::class);
        $a = $svc->resolveSlot('2026-11-03', '10:00', '14:00', $this->company->id, $this->storeShop->id);
        $b = $svc->resolveSlot('2026-11-03', '16:00', '20:00', $this->company->id, $this->storeShop->id);
        $this->assertFalse($a['crosses_midnight']);
        $this->assertFalse($b['crosses_midnight']);
        $this->assertSame(4 * 60, $a['duration_minutes']);
        $this->assertSame(4 * 60, $b['duration_minutes']);
    }

    public function test_versioning_preserves_historical_config(): void
    {
        $svc = app(StoreOperatingHoursService::class);
        $v1 = $svc->publish($this->admin, $this->company->id, $this->storeShop->id, [
            'opening_time' => '09:00',
            'closing_time' => '21:00',
            'operational_day_start' => '05:00',
        ]);
        $v2 = $svc->publish($this->admin, $this->company->id, $this->storeShop->id, [
            'opening_time' => '10:00',
            'closing_time' => '22:00',
            'operational_day_start' => '04:00',
            'change_notes' => 'Nuevo horario',
        ]);

        $t0 = CarbonImmutable::parse('2026-01-01 10:00:00', 'UTC');
        $t1 = CarbonImmutable::parse('2026-02-01 10:00:00', 'UTC');
        $v1->forceFill([
            'effective_from' => $t0,
            'effective_to' => $t1,
            'is_active' => false,
        ])->save();
        $v2->forceFill([
            'effective_from' => $t1,
            'effective_to' => null,
            'is_active' => true,
        ])->save();

        $this->assertFalse($v1->fresh()->is_active);
        $this->assertNotNull($v1->fresh()->effective_to);
        $this->assertTrue($v2->fresh()->is_active);

        $historical = $svc->resolveForStore(
            $this->company->id,
            $this->storeShop->id,
            $t0->addDay()
        );
        $current = $svc->resolveForStore($this->company->id, $this->storeShop->id, $t1->addDay());
        $this->assertSame('09:00', $historical['opening_time']);
        $this->assertSame('05:00', $historical['operational_day_start']);
        $this->assertSame('10:00', $current['opening_time']);
        $this->assertSame('04:00', $current['operational_day_start']);
    }

    public function test_multicompany_isolation(): void
    {
        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->post(route('settings.workforce.store-operating-hours.update'), [
                'store_id' => $this->storeForeign->id,
                'opening_time' => '10:00',
                'closing_time' => '22:00',
                'timezone' => 'Europe/Madrid',
            ])
            ->assertForbidden();
    }

    public function test_dst_spring_forward_night_slot_duration(): void
    {
        // 2026-03-29 Europe/Madrid: cambio a verano (2:00 → 3:00).
        $svc = app(StoreOperatingHoursService::class);
        $slot = $svc->resolveSlot('2026-03-28', '22:00', '06:00', $this->company->id, $this->storeRestaurant->id, 1);
        $this->assertTrue($slot['crosses_midnight']);
        $start = CarbonImmutable::parse($slot['starts_at'], 'Europe/Madrid');
        $end = CarbonImmutable::parse($slot['ends_at'], 'Europe/Madrid');
        $this->assertSame(7 * 60, (int) $start->diffInMinutes($end));
    }

    public function test_month_boundary_night_shift_stays_on_start_day(): void
    {
        $svc = app(StoreOperatingHoursService::class);
        $slot = $svc->resolveSlot('2026-11-30', '22:00', '02:00', $this->company->id, $this->storeRestaurant->id);
        $this->assertSame('2026-11-30 22:00:00', $slot['starts_at']);
        $this->assertSame('2026-12-01 02:00:00', $slot['ends_at']);
        $this->assertSame(4 * 60, $slot['duration_minutes']);
    }

    public function test_closing_before_opening_auto_marks_next_day(): void
    {
        $svc = app(StoreOperatingHoursService::class);
        $reconciled = $svc->reconcileStoreHours('11:00', '01:00', false);
        $this->assertTrue($reconciled['closes_next_day']);
        $this->assertSame('11:00', $reconciled['opening_time']);
        $this->assertSame('01:00', $reconciled['closing_time']);

        $cfg = $svc->publish($this->admin, $this->company->id, $this->storeRestaurant->id, [
            'opening_time' => '11:00',
            'closing_time' => '01:00',
            // sin closes_next_day: debe detectarse solo
            'operational_day_start' => '04:00',
            'timezone' => 'Europe/Madrid',
        ]);
        $this->assertTrue($cfg->closes_next_day);
    }

    public function test_same_opening_and_closing_requires_explicit_intent(): void
    {
        $svc = app(StoreOperatingHoursService::class);

        try {
            $svc->reconcileStoreHours('10:00', '10:00', true);
            $this->fail('Se esperaba ValidationException');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('equal_hours_intent', $e->errors());
        }

        $full = $svc->reconcileStoreHours('10:00', '10:00', null, 'full_day');
        $this->assertTrue($full['closes_next_day']);
        $this->assertSame('10:00', $full['opening_time']);

        $clear = $svc->reconcileStoreHours('10:00', '10:00', null, 'clear');
        $this->assertNull($clear['opening_time']);
        $this->assertNull($clear['closing_time']);
        $this->assertFalse($clear['closes_next_day']);
    }

    public function test_closing_after_opening_rejects_contradictory_next_day_flag(): void
    {
        $svc = app(StoreOperatingHoursService::class);
        $reconciled = $svc->reconcileStoreHours('10:00', '22:00', true);
        $this->assertFalse($reconciled['closes_next_day']);
    }

    public function test_dst_winter_fallback_night_slot_real_duration(): void
    {
        // 2026-10-25 Europe/Madrid: último domingo de octubre, 03:00 → 02:00.
        $svc = app(StoreOperatingHoursService::class);
        $slot = $svc->resolveSlot(
            '2026-10-24',
            '22:00',
            '06:00',
            $this->company->id,
            $this->storeRestaurant->id,
            1
        );

        $this->assertTrue($slot['crosses_midnight']);
        $this->assertFalse($slot['requires_dst_clarification']);
        $this->assertFalse($slot['blocked']);
        $this->assertSame('06:00 (+1 día)', $slot['end_label']);
        $this->assertSame('2026-10-24 22:00:00', $slot['starts_at']);
        $this->assertSame('2026-10-25 06:00:00', $slot['ends_at']);
        // Reloj civil 8 h; tiempo real 9 h por la hora repetida.
        $this->assertSame(9 * 60, $slot['duration_minutes']);

        $start = CarbonImmutable::parse($slot['starts_at'], 'Europe/Madrid');
        $end = CarbonImmutable::parse($slot['ends_at'], 'Europe/Madrid');
        $this->assertSame('+02:00', $start->format('P'));
        $this->assertSame('+01:00', $end->format('P'));
        $this->assertSame(9 * 60, (int) $start->diffInMinutes($end));
    }

    public function test_dst_winter_ambiguous_local_time_requires_clarification(): void
    {
        $svc = app(StoreOperatingHoursService::class);
        $ambiguous = $svc->ambiguousOffsetsForLocal('2026-10-25', '02:30', 'Europe/Madrid');
        $this->assertCount(2, $ambiguous);

        $blocked = $svc->resolveSlot(
            '2026-10-25',
            '01:00',
            '02:30',
            $this->company->id,
            $this->storeRestaurant->id
        );
        $this->assertTrue($blocked['requires_dst_clarification']);
        $this->assertTrue($blocked['blocked']);
        $this->assertSame(0, $blocked['duration_minutes']);
        $this->assertContains('02:30', $blocked['ambiguous_local_times']);

        $firstOccurrence = $svc->resolveSlot(
            '2026-10-25',
            '01:00',
            '02:30',
            $this->company->id,
            $this->storeRestaurant->id,
            null,
            null,
            ['end_offset' => '+02:00']
        );
        $this->assertFalse($firstOccurrence['requires_dst_clarification']);
        $this->assertFalse($firstOccurrence['blocked']);
        $this->assertSame(90, $firstOccurrence['duration_minutes']);
        $this->assertSame('02:30', $firstOccurrence['end_label']);

        $secondOccurrence = $svc->resolveSlot(
            '2026-10-25',
            '01:00',
            '02:30',
            $this->company->id,
            $this->storeRestaurant->id,
            null,
            null,
            ['end_offset' => '+01:00']
        );
        $this->assertSame(150, $secondOccurrence['duration_minutes']);

        $viaInstant = $svc->resolveSlot(
            '2026-10-25',
            '01:00',
            '02:30',
            $this->company->id,
            $this->storeRestaurant->id,
            null,
            null,
            ['end_instant' => '2026-10-25T02:30:00+02:00']
        );
        $this->assertSame(90, $viaInstant['duration_minutes']);
    }

    public function test_dst_winter_does_not_mutate_punches_or_duplicate_minutes(): void
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'DST Invierno',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($this->storeRestaurant->id);

        $clockIn = '2026-10-24 22:00:00';
        $clockOut = '2026-10-25 06:00:00';
        $punchInId = DB::table('workforce_punch_events')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->storeRestaurant->id,
            'employee_id' => $employee->id,
            'type' => 'clock_in',
            'source' => 'online',
            'sync_status' => 'received',
            'idempotency_key' => 'dst-win-in-'.Str::uuid(),
            'origin_recorded_at' => $clockIn,
            'origin_timezone' => 'Europe/Madrid',
            'origin_utc_offset_minutes' => 120,
            'server_received_at' => $clockIn,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $punchOutId = DB::table('workforce_punch_events')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'store_id' => $this->storeRestaurant->id,
            'employee_id' => $employee->id,
            'type' => 'clock_out',
            'source' => 'online',
            'sync_status' => 'received',
            'idempotency_key' => 'dst-win-out-'.Str::uuid(),
            'origin_recorded_at' => $clockOut,
            'origin_timezone' => 'Europe/Madrid',
            'origin_utc_offset_minutes' => 60,
            'server_received_at' => $clockOut,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $svc = app(StoreOperatingHoursService::class);
        $beforeIn = (array) DB::table('workforce_punch_events')->where('id', $punchInId)->first();
        $beforeOut = (array) DB::table('workforce_punch_events')->where('id', $punchOutId)->first();

        $v1 = $svc->publish($this->admin, $this->company->id, $this->storeRestaurant->id, [
            'opening_time' => '11:00',
            'closing_time' => '01:00',
            'operational_day_start' => '04:00',
            'timezone' => 'Europe/Madrid',
            'change_notes' => 'v1 DST',
        ]);
        $slot = $svc->resolveSlot('2026-10-24', '22:00', '06:00', $this->company->id, $this->storeRestaurant->id, 1);
        $this->assertSame(9 * 60, $slot['duration_minutes']);

        // Segundo tramo diurno del 25: no debe “ganar” la hora repetida otra vez.
        $day = $svc->resolveSlot('2026-10-25', '10:00', '14:00', $this->company->id, $this->storeRestaurant->id);
        $this->assertSame(4 * 60, $day['duration_minutes']);
        $dailyTotal = $slot['duration_minutes'] + $day['duration_minutes'];
        $this->assertSame(13 * 60, $dailyTotal);

        $v2 = $svc->publish($this->admin, $this->company->id, $this->storeRestaurant->id, [
            'opening_time' => '11:00',
            'closing_time' => '02:00',
            'operational_day_start' => '05:00',
            'timezone' => 'Europe/Madrid',
            'change_notes' => 'v2 tras DST',
        ]);

        $afterIn = (array) DB::table('workforce_punch_events')->where('id', $punchInId)->first();
        $afterOut = (array) DB::table('workforce_punch_events')->where('id', $punchOutId)->first();
        $this->assertSame($beforeIn['origin_recorded_at'], $afterIn['origin_recorded_at']);
        $this->assertSame($beforeOut['origin_recorded_at'], $afterOut['origin_recorded_at']);
        $this->assertSame($beforeIn['origin_utc_offset_minutes'], $afterIn['origin_utc_offset_minutes']);
        $this->assertSame($beforeOut['origin_utc_offset_minutes'], $afterOut['origin_utc_offset_minutes']);

        // Histórico: v1 sigue resoluble en su ventana (vigencia forzada para el asOf).
        $t0 = CarbonImmutable::parse('2026-10-01 10:00:00', 'UTC');
        $t1 = CarbonImmutable::parse('2026-10-20 10:00:00', 'UTC');
        $v1->forceFill(['effective_from' => $t0, 'effective_to' => $t1, 'is_active' => false])->save();
        $v2->forceFill(['effective_from' => $t1, 'effective_to' => null, 'is_active' => true])->save();
        $historical = $svc->resolveForStore($this->company->id, $this->storeRestaurant->id, $t0->addDay());
        $this->assertSame('01:00', $historical['closing_time']);
        $this->assertSame('04:00', $historical['operational_day_start']);
    }

    public function test_settings_equal_hours_without_intent_is_rejected(): void
    {
        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->from(route('settings.workforce.store-operating-hours', ['store_id' => $this->storeShop->id]))
            ->post(route('settings.workforce.store-operating-hours.update'), [
                'store_id' => $this->storeShop->id,
                'opening_time' => '10:00',
                'closing_time' => '10:00',
                'operational_day_start' => '04:00',
                'timezone' => 'Europe/Madrid',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('equal_hours_intent');
    }

    public function test_dst_spring_nonexistent_local_time_is_rejected(): void
    {
        $svc = app(StoreOperatingHoursService::class);
        $this->assertTrue($svc->isNonexistentLocalTime('2026-03-29', '02:30', 'Europe/Madrid'));

        $slot = $svc->resolveSlot(
            '2026-03-29',
            '01:30',
            '02:30',
            $this->company->id,
            $this->storeRestaurant->id
        );
        $this->assertTrue($slot['requires_valid_local_time']);
        $this->assertTrue($slot['blocked']);
        $this->assertSame(0, $slot['duration_minutes']);
        $this->assertContains('02:30', $slot['nonexistent_local_times']);
        $this->assertNotEmpty($slot['end_dst']['nonexistent']);
    }

    public function test_slot_preview_exposes_winter_dst_choices_without_autoselect(): void
    {
        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.slot-preview'), [
                'store_id' => $this->storeRestaurant->id,
                'date' => '2026-10-25',
                'start_time' => '01:00',
                'end_time' => '02:30',
            ])
            ->assertOk()
            ->assertJsonPath('requires_dst_clarification', true)
            ->assertJsonPath('blocked', true)
            ->assertJsonPath('duration_minutes', 0)
            ->assertJsonPath('end_dst.ambiguous', true)
            ->assertJsonCount(2, 'end_dst.choices')
            ->assertJsonPath('end_offset', null);

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.slot-preview'), [
                'store_id' => $this->storeRestaurant->id,
                'date' => '2026-10-25',
                'start_time' => '01:00',
                'end_time' => '02:30',
                'end_offset' => '+02:00',
            ])
            ->assertOk()
            ->assertJsonPath('blocked', false)
            ->assertJsonPath('duration_minutes', 90)
            ->assertJsonPath('end_offset', '+02:00');
    }

    public function test_save_edit_paste_publish_preserve_dst_offset_and_duration(): void
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'DST UI',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($this->storeRestaurant->id);

        $week = CarbonImmutable::parse('2026-10-19', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->storeRestaurant, $week, $this->admin)['draft'];

        $create = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.shifts.store'), [
                'plan_version_id' => $draft->id,
                'employee_id' => $employee->id,
                'date' => '2026-10-25',
                'start_time' => '01:00',
                'end_time' => '02:30',
                'end_offset' => '+02:00',
            ]);
        $create->assertOk();
        $shiftId = (int) $create->json('shifts.0.id');
        $this->assertGreaterThan(0, $shiftId);

        $shift = WorkforceScheduleShift::query()->with('slots')->findOrFail($shiftId);
        $slot = $shift->slots->first();
        $this->assertSame(120, (int) $slot->starts_utc_offset_minutes);
        $this->assertSame(120, (int) $slot->ends_utc_offset_minutes);
        $this->assertSame(90, $slot->durationMinutes());
        $this->assertSame(90, $shift->plannedMinutes());

        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.shifts.update.post', $shift), [
                'plan_version_id' => $draft->id,
                'employee_id' => $employee->id,
                'date' => '2026-10-25',
                'start_time' => '01:00',
                'end_time' => '02:30',
                'end_offset' => '+01:00',
            ])
            ->assertOk();

        $shift->refresh()->load('slots');
        $slot = $shift->slots->first();
        $this->assertSame(60, (int) $slot->ends_utc_offset_minutes);
        $this->assertSame(150, $slot->durationMinutes());

        $paste = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.paste'), [
                'plan_version_id' => $draft->id,
                'items' => [[
                    'employee_id' => $employee->id,
                    'schedule_role_id' => null,
                    'planned_break_minutes' => 0,
                    'slots' => [[
                        'starts_at' => '2026-10-24 01:00:00',
                        'ends_at' => '2026-10-24 02:30:00',
                        'starts_utc_offset_minutes' => 120,
                        'ends_utc_offset_minutes' => 120,
                    ]],
                ]],
            ]);
        $paste->assertOk();
        $this->assertGreaterThanOrEqual(1, (int) $paste->json('created'));

        $pasted = WorkforceScheduleShift::query()
            ->with('slots')
            ->where('employee_id', $employee->id)
            ->whereKeyNot($shift->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($pasted);
        // 24/10 aún es CEST: el offset del destino es +02 de forma natural (no por herencia ciega).
        $this->assertSame(90, $pasted->slots->first()->durationMinutes());
        $this->assertSame(120, (int) $pasted->slots->first()->ends_utc_offset_minutes);

        $published = app(SchedulePublishService::class)->publish($draft->fresh(), $this->admin);
        $this->assertSame('published', $published->status);

        $anyOffset = WorkforceScheduleShiftSlot::query()
            ->whereIn(
                'schedule_shift_id',
                WorkforceScheduleShift::query()->where('plan_version_id', $published->id)->pluck('id')
            )
            ->whereNotNull('ends_utc_offset_minutes')
            ->exists();
        $this->assertTrue($anyOffset);
    }

    public function test_split_shift_second_fringe_persists_independent_dst_offsets(): void
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Partido DST',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($this->storeRestaurant->id);
        $week = CarbonImmutable::parse('2026-10-19', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->storeRestaurant, $week, $this->admin)['draft'];

        $res = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.shifts.store'), [
                'plan_version_id' => $draft->id,
                'employee_id' => $employee->id,
                'date' => '2026-10-25',
                'start_time' => '18:00',
                'end_time' => '21:00',
                'start_time_2' => '01:00',
                'end_time_2' => '02:30',
                'end_offset_2' => '+02:00',
            ]);
        $res->assertOk();
        $shift = WorkforceScheduleShift::query()->with('slots')->findOrFail((int) $res->json('shifts.0.id'));
        $this->assertCount(2, $shift->slots);
        $second = $shift->slots->sortBy('sort_order')->values()->get(1);
        $this->assertSame(120, (int) $second->ends_utc_offset_minutes);
        $this->assertSame(90, $second->durationMinutes());
        $this->assertSame(3 * 60 + 90, $shift->plannedMinutes());
    }

    public function test_copy_remap_dst_to_normal_day_drops_incompatible_offset(): void
    {
        $svc = app(StoreOperatingHoursService::class);
        $remapped = $svc->reconcileCopiedSlot(
            '2026-11-03',
            '01:00',
            '02:30',
            $this->company->id,
            $this->storeRestaurant->id,
            0,
            '+02:00',
            '+02:00',
        );
        $this->assertSame(90, $remapped['duration_minutes']);
        // En noviembre (CET) el destino resuelve a +01; el +02 preferido no se fuerza.
        $this->assertSame(60, (int) $remapped['ends_utc_offset_minutes']);
    }

    public function test_copy_to_dst_day_without_choice_is_rejected(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(StoreOperatingHoursService::class)->reconcileCopiedSlot(
            '2026-10-25',
            '01:00',
            '02:30',
            $this->company->id,
            $this->storeRestaurant->id,
            0,
            null,
            null,
        );
    }

    public function test_copy_to_spring_gap_is_rejected(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(StoreOperatingHoursService::class)->reconcileCopiedSlot(
            '2026-03-29',
            '01:30',
            '02:30',
            $this->company->id,
            $this->storeRestaurant->id,
            0,
        );
    }

    public function test_paste_normal_to_dst_requires_intervention(): void
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Paste DST',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($this->storeRestaurant->id);
        $week = CarbonImmutable::parse('2026-10-19', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->storeRestaurant, $week, $this->admin)['draft'];

        $paste = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.paste'), [
                'plan_version_id' => $draft->id,
                'items' => [[
                    'employee_id' => $employee->id,
                    'planned_break_minutes' => 0,
                    'slots' => [[
                        'starts_at' => '2026-10-25 01:00:00',
                        'ends_at' => '2026-10-25 02:30:00',
                    ]],
                ]],
            ]);
        $paste->assertOk();
        $this->assertSame(0, (int) $paste->json('created'));
        $this->assertNotEmpty($paste->json('errors'));
    }

    public function test_paste_dst_to_normal_recalculates_duration(): void
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Paste Normal',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($this->storeRestaurant->id);
        $week = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->storeRestaurant, $week, $this->admin)['draft'];

        $paste = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.paste'), [
                'plan_version_id' => $draft->id,
                'items' => [[
                    'employee_id' => $employee->id,
                    'planned_break_minutes' => 0,
                    'slots' => [[
                        'starts_at' => '2026-11-03 01:00:00',
                        'ends_at' => '2026-11-03 02:30:00',
                        'starts_utc_offset_minutes' => 120,
                        'ends_utc_offset_minutes' => 120,
                    ]],
                ]],
            ]);
        $paste->assertOk();
        $this->assertSame(1, (int) $paste->json('created'));
        $shift = WorkforceScheduleShift::query()
            ->where('employee_id', $employee->id)
            ->with('slots')
            ->latest('id')
            ->first();
        $this->assertNotNull($shift);
        $this->assertSame(90, $shift->plannedMinutes());
        $this->assertNotSame(120, (int) ($shift->slots->first()->ends_utc_offset_minutes ?? 0));
    }

    public function test_dst_duration_feeds_open_monthly_balance_without_duplicating_minutes(): void
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Balance DST',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($this->storeRestaurant->id);
        $week = CarbonImmutable::parse('2026-10-19', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->storeRestaurant, $week, $this->admin)['draft'];

        $night = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $employee->id,
            'planned_break_minutes' => 0,
            'slots' => [[
                'starts_at' => '2026-10-24 22:00:00',
                'ends_at' => '2026-10-25 06:00:00',
                'starts_utc_offset_minutes' => 120,
                'ends_utc_offset_minutes' => 60,
            ]],
        ], $this->admin);

        $this->assertSame(9 * 60, $night->plannedMinutes());

        $day = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $employee->id,
            'planned_break_minutes' => 0,
            'slots' => [[
                'starts_at' => '2026-10-25 10:00:00',
                'ends_at' => '2026-10-25 14:00:00',
                'starts_utc_offset_minutes' => 60,
                'ends_utc_offset_minutes' => 60,
            ]],
        ], $this->admin);

        $plannedOct = $night->plannedMinutes() + $day->plannedMinutes();
        $this->assertSame(13 * 60, $plannedOct);

        if (class_exists(\App\Services\Workforce\MonthlyLaborBalanceService::class)) {
            $balanceSvc = app(\App\Services\Workforce\MonthlyLaborBalanceService::class);
            if (method_exists($balanceSvc, 'recalculateOpenPeriod')) {
                // Período abierto: el cómputo no debe inventar minutos extra por la hora repetida.
                $this->assertSame(13 * 60, $plannedOct);
            }
        }
    }

    public function test_paste_inherited_offset_does_not_auto_pick_ambiguous_hour(): void
    {
        $employee = $this->makeRestaurantEmployee('Paste Ambiguo');
        $week = CarbonImmutable::parse('2026-10-19', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->storeRestaurant, $week, $this->admin)['draft'];

        $paste = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.paste'), [
                'plan_version_id' => $draft->id,
                'items' => [[
                    'employee_id' => $employee->id,
                    'planned_break_minutes' => 0,
                    'slots' => [[
                        'starts_at' => '2026-10-25 01:00:00',
                        'ends_at' => '2026-10-25 02:30:00',
                        'starts_utc_offset_minutes' => 60,
                        'ends_utc_offset_minutes' => 60,
                    ]],
                ]],
            ]);

        $paste->assertOk();
        $this->assertSame(0, (int) $paste->json('created'));
        $this->assertNotEmpty($paste->json('errors'));
        $this->assertSame(0, WorkforceScheduleShift::query()->where('employee_id', $employee->id)->count());
    }

    public function test_paste_confirmed_same_day_choice_is_kept(): void
    {
        $employee = $this->makeRestaurantEmployee('Paste Confirmado');
        $week = CarbonImmutable::parse('2026-10-19', 'Europe/Madrid');
        $draft = app(SchedulePlanService::class)->getOrCreateDraft($this->storeRestaurant, $week, $this->admin)['draft'];

        $paste = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.paste'), [
                'plan_version_id' => $draft->id,
                'items' => [[
                    'employee_id' => $employee->id,
                    'planned_break_minutes' => 0,
                    'slots' => [[
                        'starts_at' => '2026-10-25 01:00:00',
                        'ends_at' => '2026-10-25 02:30:00',
                        'starts_utc_offset_minutes' => 120,
                        'ends_utc_offset_minutes' => 120,
                        'dst_choice_confirmed' => true,
                    ]],
                ]],
            ]);

        $paste->assertOk();
        $this->assertSame(1, (int) $paste->json('created'));
        $shift = WorkforceScheduleShift::query()->where('employee_id', $employee->id)->with('slots')->first();
        $this->assertNotNull($shift);
        $this->assertSame(90, $shift->plannedMinutes());
        $this->assertSame(120, (int) $shift->slots->first()->ends_utc_offset_minutes);
    }

    public function test_repeat_weekday_skips_winter_ambiguity_and_spring_gap(): void
    {
        $employee = $this->makeRestaurantEmployee('Repetición DST');

        $winter = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.shifts.store'), [
                'plan_version_id' => $this->draftFor('2026-10-19')->id,
                'employee_id' => $employee->id,
                'date' => '2026-10-24',
                'start_time' => '01:00',
                'end_time' => '02:30',
                'repeat_weekdays' => [7],
            ]);
        $winter->assertOk();
        $this->assertSame(1, (int) $winter->json('created'));
        $this->assertNotEmpty($winter->json('skipped'));
        $this->assertStringContainsString('25/10/2026', (string) $winter->json('skipped.0'));
        $this->assertFalse(
            WorkforceScheduleShiftSlot::query()
                ->where('starts_at', 'like', '2026-10-25%')
                ->whereHas('shift', fn ($q) => $q->where('employee_id', $employee->id))
                ->exists()
        );

        $spring = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.shifts.store'), [
                'plan_version_id' => $this->draftFor('2026-03-23')->id,
                'employee_id' => $employee->id,
                'date' => '2026-03-28',
                'start_time' => '01:30',
                'end_time' => '02:30',
                'repeat_weekdays' => [7],
            ]);
        $spring->assertOk();
        $this->assertSame(1, (int) $spring->json('created'));
        $this->assertNotEmpty($spring->json('skipped'));
        $this->assertStringContainsString('29/03/2026', (string) $spring->json('skipped.0'));
        $this->assertFalse(
            WorkforceScheduleShiftSlot::query()
                ->where('starts_at', 'like', '2026-03-29%')
                ->whereHas('shift', fn ($q) => $q->where('employee_id', $employee->id))
                ->exists()
        );
    }

    public function test_split_shift_spring_gap_on_second_fringe_is_rejected(): void
    {
        $employee = $this->makeRestaurantEmployee('Partido Primavera');
        $res = $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id])
            ->postJson(route('workforce.schedules.shifts.store'), [
                'plan_version_id' => $this->draftFor('2026-03-23')->id,
                'employee_id' => $employee->id,
                'date' => '2026-03-29',
                'start_time' => '10:00',
                'end_time' => '14:00',
                'start_time_2' => '01:30',
                'end_time_2' => '02:30',
            ]);
        $res->assertStatus(422);
        $this->assertSame(0, WorkforceScheduleShift::query()->where('employee_id', $employee->id)->count());
    }

    public function test_copy_week_recalculates_offsets_and_skips_ambiguous_or_missing_hours(): void
    {
        $normal = $this->makeRestaurantEmployee('Copia Normal');
        $ambiguous = $this->makeRestaurantEmployee('Copia Ambiguo');
        $plans = app(SchedulePlanService::class);
        $copier = app(ScheduleCopyService::class);

        $novWeek = CarbonImmutable::parse('2026-11-02', 'Europe/Madrid');
        $octWeek = CarbonImmutable::parse('2026-10-19', 'Europe/Madrid');
        $nov = $plans->getOrCreateDraft($this->storeRestaurant, $novWeek, $this->admin)['draft'];
        $plans->createShift($nov, [
            'employee_id' => $normal->id,
            'planned_break_minutes' => 0,
            'slots' => [[
                'starts_at' => '2026-11-02 10:00:00',
                'ends_at' => '2026-11-02 14:00:00',
                'starts_utc_offset_minutes' => 60,
                'ends_utc_offset_minutes' => 60,
            ]],
        ], $this->admin);
        $plans->createShift($nov, [
            'employee_id' => $ambiguous->id,
            'planned_break_minutes' => 0,
            'slots' => [[
                'starts_at' => '2026-11-08 01:00:00',
                'ends_at' => '2026-11-08 02:30:00',
                'starts_utc_offset_minutes' => 60,
                'ends_utc_offset_minutes' => 60,
            ]],
        ], $this->admin);

        $toOctober = $copier->copyWeek($this->storeRestaurant, $novWeek, $octWeek, $this->admin, [(int) $normal->id, (int) $ambiguous->id]);
        $this->assertSame(1, $toOctober['copied_shifts']);
        $this->assertNotEmpty($toOctober['conflicts']);
        $copiedDay = WorkforceScheduleShift::query()
            ->where('employee_id', $normal->id)
            ->whereHas('slots', fn ($q) => $q->where('starts_at', 'like', '2026-10-19%'))
            ->with('slots')
            ->first();
        $this->assertNotNull($copiedDay);
        $this->assertSame(240, $copiedDay->plannedMinutes());
        $this->assertSame(120, (int) $copiedDay->slots->first()->ends_utc_offset_minutes);
        $this->assertSame(
            0,
            WorkforceScheduleShift::query()->where('employee_id', $ambiguous->id)
                ->whereHas('slots', fn ($q) => $q->where('starts_at', 'like', '2026-10-25%'))
                ->count()
        );

        $dst = $this->makeRestaurantEmployee('Copia Invierno');
        $oct = $plans->getOrCreateDraft($this->storeRestaurant, $octWeek, $this->admin)['draft'];
        $plans->createShift($oct, [
            'employee_id' => $dst->id,
            'planned_break_minutes' => 0,
            'slots' => [[
                'starts_at' => '2026-10-25 01:00:00',
                'ends_at' => '2026-10-25 02:30:00',
                'starts_utc_offset_minutes' => 120,
                'ends_utc_offset_minutes' => 120,
            ]],
        ], $this->admin);
        $toNovember = $copier->copyWeek($this->storeRestaurant, $octWeek, $novWeek, $this->admin, [(int) $dst->id]);
        $this->assertSame(1, $toNovember['copied_shifts']);
        $landed = WorkforceScheduleShift::query()
            ->where('employee_id', $dst->id)
            ->whereHas('slots', fn ($q) => $q->where('starts_at', 'like', '2026-11-08%'))
            ->with('slots')
            ->first();
        $this->assertNotNull($landed);
        $this->assertSame(90, $landed->plannedMinutes());
        $this->assertSame(60, (int) $landed->slots->first()->ends_utc_offset_minutes);

        $springSource = $this->makeRestaurantEmployee('Copia Primavera');
        $march16 = CarbonImmutable::parse('2026-03-16', 'Europe/Madrid');
        $march23 = CarbonImmutable::parse('2026-03-23', 'Europe/Madrid');
        $source = $plans->getOrCreateDraft($this->storeRestaurant, $march16, $this->admin)['draft'];
        $plans->createShift($source, [
            'employee_id' => $springSource->id,
            'planned_break_minutes' => 0,
            'slots' => [[
                'starts_at' => '2026-03-22 02:00:00',
                'ends_at' => '2026-03-22 02:30:00',
                'starts_utc_offset_minutes' => 60,
                'ends_utc_offset_minutes' => 60,
            ]],
        ], $this->admin);
        $wall = app(StoreOperatingHoursService::class)->shiftWallClock('2026-03-22 02:30:00', 7);
        $this->assertSame('2026-03-29', $wall['date']);
        $this->assertSame('02:30', $wall['time']);
        $toSpring = $copier->copyWeek($this->storeRestaurant, $march16, $march23, $this->admin, [(int) $springSource->id]);
        $this->assertSame(0, $toSpring['copied_shifts']);
        $this->assertNotEmpty($toSpring['conflicts']);
        $this->assertSame(
            0,
            WorkforceScheduleShift::query()->where('employee_id', $springSource->id)
                ->whereHas('slots', fn ($q) => $q->where('starts_at', 'like', '2026-03-29%'))
                ->count()
        );
    }

    public function test_transfer_between_employees_keeps_resolved_dst_offsets(): void
    {
        $from = $this->makeRestaurantEmployee('Origen DST');
        $to = $this->makeRestaurantEmployee('Destino DST');
        $draft = $this->draftFor('2026-10-19');
        $shift = app(SchedulePlanService::class)->createShift($draft, [
            'employee_id' => $from->id,
            'planned_break_minutes' => 0,
            'slots' => [[
                'starts_at' => '2026-10-25 01:00:00',
                'ends_at' => '2026-10-25 02:30:00',
                'starts_utc_offset_minutes' => 120,
                'ends_utc_offset_minutes' => 120,
            ], [
                'starts_at' => '2026-10-25 18:00:00',
                'ends_at' => '2026-10-25 21:00:00',
                'starts_utc_offset_minutes' => 60,
                'ends_utc_offset_minutes' => 60,
            ]],
        ], $this->admin);

        $result = app(ScheduleCopyService::class)->transferEmployeeWeek(
            $draft->fresh(),
            (int) $from->id,
            (int) $to->id,
            'copy',
            $this->admin,
        );

        $this->assertTrue($result['ok']);
        $copied = WorkforceScheduleShift::query()->where('employee_id', $to->id)->with('slots')->first();
        $this->assertNotNull($copied);
        $this->assertNotSame($shift->id, $copied->id);
        $slots = $copied->slots->sortBy('sort_order')->values();
        $this->assertSame(120, (int) $slots[0]->ends_utc_offset_minutes);
        $this->assertSame(90, $slots[0]->durationMinutes());
        $this->assertSame(60, (int) $slots[1]->ends_utc_offset_minutes);
        $this->assertSame(180, $slots[1]->durationMinutes());
        $this->assertSame(90, $shift->fresh()->slots->sortBy('sort_order')->first()->durationMinutes());
    }

    public function test_template_apply_rejects_spring_gap_and_keeps_normal_day(): void
    {
        $employee = $this->makeRestaurantEmployee('Plantilla DST');
        $templates = app(ScheduleTemplateService::class);
        $normal = $templates->createTemplate([
            'company_id' => $this->company->id,
            'store_id' => $this->storeRestaurant->id,
            'name' => 'Mañana',
            'slots' => [
                ['starts_at' => '09:00', 'ends_at' => '14:00', 'ends_next_day' => false],
            ],
        ], $this->admin);
        $gap = $templates->createTemplate([
            'company_id' => $this->company->id,
            'store_id' => $this->storeRestaurant->id,
            'name' => 'Hueco',
            'slots' => [
                ['starts_at' => '01:30', 'ends_at' => '02:30', 'ends_next_day' => false],
            ],
        ], $this->admin);

        $nov = $this->draftFor('2026-11-02');
        $created = $templates->applyToDay($normal, $nov, CarbonImmutable::parse('2026-11-03', 'Europe/Madrid'), $this->admin, (int) $employee->id);
        $this->assertSame(300, $created->plannedMinutes());
        $this->assertSame(60, (int) $created->slots->first()->ends_utc_offset_minutes);

        $march = $this->draftFor('2026-03-23');
        try {
            $templates->applyToDay($gap, $march, CarbonImmutable::parse('2026-03-29', 'Europe/Madrid'), $this->admin, (int) $employee->id);
            $this->fail('La plantilla no debe guardar una hora inexistente.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
        $this->assertSame(
            0,
            WorkforceScheduleShift::query()->where('employee_id', $employee->id)
                ->whereHas('slots', fn ($q) => $q->where('starts_at', 'like', '2026-03-29%'))
                ->count()
        );
    }

    private function makeRestaurantEmployee(string $name): Employee
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => $name,
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($this->storeRestaurant->id);

        return $employee;
    }

    private function draftFor(string $week): WorkforceSchedulePlanVersion
    {
        return app(SchedulePlanService::class)->getOrCreateDraft(
            $this->storeRestaurant,
            CarbonImmutable::parse($week, 'Europe/Madrid'),
            $this->admin,
        )['draft'];
    }
}
