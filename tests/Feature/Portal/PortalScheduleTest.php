<?php

namespace Tests\Feature\Portal;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleRole;
use App\Models\WorkforceScheduleShift;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PortalScheduleTest extends TestCase
{
    private Company $company;

    private Company $otherCompany;

    private Store $store;

    private Store $formerStore;

    private Employee $employee;

    private Employee $coworker;

    private User $user;

    private WorkforceScheduleRole $role;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'http://localhost',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        \Illuminate\Support\Facades\URL::forceRootUrl('http://localhost');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->schema();
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-18 12:00:00', 'Europe/Madrid'));

        $this->company = Company::create(['name' => 'Empresa A']);
        $this->otherCompany = Company::create(['name' => 'Empresa B']);
        $this->store = Store::create(['company_id' => $this->company->id, 'name' => 'Luz del Tajo', 'slug' => 'luz']);
        $this->formerStore = Store::create(['company_id' => $this->company->id, 'name' => 'Tienda Antigua', 'slug' => 'antigua']);
        Store::create(['company_id' => $this->otherCompany->id, 'name' => 'Otra empresa', 'slug' => 'otra']);
        $portal = Role::create(['key' => 'portal_employee', 'name' => 'Portal', 'level' => 5, 'permissions' => []]);
        $admin = Role::create(['key' => 'admin', 'name' => 'Admin', 'level' => 1, 'permissions' => []]);
        $this->user = User::create([
            'company_id' => $this->company->id,
            'username' => 'ana.portal',
            'name' => 'Ana Portal',
            'email' => 'ana@ejemplo.test',
            'password' => 'clave-segura-1',
            'role_id' => $portal->id,
            'is_active' => true,
        ]);
        $this->employee = $this->makeEmployee('Ana Portal', $this->user->id, $this->company);
        $this->employee->stores()->attach($this->store->id);
        $this->coworker = $this->makeEmployee('Nuria Compañera', null, $this->company);
        $this->coworker->dni = '12345678Z';
        $this->coworker->gross_salary = 4321;
        $this->coworker->save();
        $this->coworker->stores()->attach($this->store->id);
        $this->role = WorkforceScheduleRole::create([
            'company_id' => $this->company->id,
            'name' => 'Dependienta',
            'color' => '#25AD9F',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_own_week_shows_published_shifts_and_hides_drafts_notes_and_other_companies(): void
    {
        $published = $this->version($this->store, '2026-11-16', 'published');
        $this->shift($published, $this->store, $this->employee, [
            ['2026-11-16 09:00:00', '2026-11-16 13:00:00'],
            ['2026-11-16 16:00:00', '2026-11-16 20:00:00'],
        ], 30, 'nota secreta de planificación');
        $this->shift($published, $this->store, $this->employee, [
            ['2026-11-16 19:00:00', '2026-11-17 01:00:00'],
        ]);
        $draft = $this->version($this->store, '2026-11-16', 'draft', $published->plan);
        $this->shift($draft, $this->store, $this->employee, [
            ['2026-11-16 22:15:00', '2026-11-16 23:15:00'],
        ]);
        $archived = $this->version($this->store, '2026-11-16', 'archived', $published->plan);
        $this->shift($archived, $this->store, $this->employee, [
            ['2026-11-16 11:11:00', '2026-11-16 12:11:00'],
        ]);

        $former = $this->version($this->formerStore, '2026-11-16', 'published');
        $this->shift($former, $this->formerStore, $this->employee, [
            ['2026-11-18 15:45:00', '2026-11-18 18:45:00'],
        ]);

        $foreignStore = Store::query()->where('slug', 'otra')->firstOrFail();
        $foreignEmployee = $this->makeEmployee('Ajena', null, $this->otherCompany);
        $foreign = $this->version($foreignStore, '2026-11-16', 'published', null, $this->otherCompany);
        $this->shift($foreign, $foreignStore, $foreignEmployee, [
            ['2026-11-16 07:07:00', '2026-11-16 08:07:00'],
        ]);

        $rest = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'weekly_rest',
            'name' => 'Descanso semanal',
        ]);
        $sick = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'sick',
            'name' => 'Baja médica',
        ]);
        WorkforceScheduleAbsence::create([
            'plan_version_id' => $published->id,
            'employee_id' => $this->employee->id,
            'absence_type_id' => $rest->id,
            'starts_on' => '2026-11-19',
            'ends_on' => '2026-11-19',
            'notes' => 'nota interna de descanso',
        ]);
        WorkforceScheduleAbsence::create([
            'plan_version_id' => $published->id,
            'employee_id' => $this->employee->id,
            'absence_type_id' => $sick->id,
            'starts_on' => '2026-11-20',
            'ends_on' => '2026-11-20',
            'notes' => 'migraña y reposo',
        ]);

        $this->actingAs($this->user)
            ->get(route('portal.horarios', ['vista' => 'mios', 'semana' => '2026-11-18']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('16 nov – 22 nov')
            ->assertDontSee('Actual')
            ->assertSee('semana=2026-11-23', false)
            ->assertSee('09:00–13:00')
            ->assertSee('16:00–20:00')
            ->assertSee('7 h 30 min')
            ->assertSee('19:00–01:00')
            ->assertSee('+1 día')
            ->assertSee('6 h')
            ->assertSee('Dependienta')
            ->assertSee('#25AD9F', false)
            ->assertSee('Luz del Tajo')
            ->assertSee('Tienda Antigua')
            ->assertSee('15:45–18:45')
            ->assertSee('Descanso semanal')
            ->assertSee('Baja médica')
            ->assertSee('Sin turno')
            ->assertDontSee('22:15')
            ->assertDontSee('11:11')
            ->assertDontSee('07:07')
            ->assertDontSee('nota secreta')
            ->assertDontSee('migraña')
            ->assertDontSee('4321')
            ->assertDontSee('12345678Z');
    }

    public function test_team_day_orders_published_shifts_and_hides_private_absence_details(): void
    {
        $published = $this->version($this->store, '2026-11-16', 'published');
        $this->shift($published, $this->store, $this->coworker, [
            ['2026-11-18 08:00:00', '2026-11-18 12:00:00'],
        ], 0, 'comentario interno');
        $this->shift($published, $this->store, $this->employee, [
            ['2026-11-18 12:30:00', '2026-11-18 16:30:00'],
        ]);
        WorkforceScheduleShift::create([
            'plan_version_id' => $published->id,
            'store_id' => $this->store->id,
            'employee_id' => null,
            'planned_break_minutes' => 0,
        ])->slots()->create([
            'starts_at' => '2026-11-18 04:04:00',
            'ends_at' => '2026-11-18 05:04:00',
            'sort_order' => 0,
        ]);
        $draft = $this->version($this->store, '2026-11-16', 'draft', $published->plan);
        $this->shift($draft, $this->store, $this->coworker, [
            ['2026-11-18 21:21:00', '2026-11-18 22:21:00'],
        ]);

        $former = $this->version($this->formerStore, '2026-11-16', 'published');
        $nuria = $this->makeEmployee('Nuria Antigua', null, $this->company);
        $this->shift($former, $this->formerStore, $nuria, [
            ['2026-11-18 15:15:00', '2026-11-18 16:15:00'],
        ]);

        $rest = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'weekly_rest',
            'name' => 'Descanso semanal',
        ]);
        $sick = WorkforceAbsenceType::create([
            'company_id' => $this->company->id,
            'code' => 'sick',
            'name' => 'Baja médica',
        ]);
        $resting = $this->makeEmployee('Laura Descanso', null, $this->company);
        $absent = $this->makeEmployee('Marta Ausente', null, $this->company);
        WorkforceScheduleAbsence::create([
            'plan_version_id' => $published->id,
            'employee_id' => $resting->id,
            'absence_type_id' => $rest->id,
            'starts_on' => '2026-11-18',
            'ends_on' => '2026-11-18',
            'notes' => 'motivo familiar',
        ]);
        WorkforceScheduleAbsence::create([
            'plan_version_id' => $published->id,
            'employee_id' => $absent->id,
            'absence_type_id' => $sick->id,
            'starts_on' => '2026-11-18',
            'ends_on' => '2026-11-18',
            'notes' => 'migraña y reposo',
        ]);

        $response = $this->actingAs($this->user)
            ->get(route('portal.horarios', [
                'vista' => 'equipo',
                'dia' => '2026-11-18',
                'establecimiento' => $this->formerStore->id,
            ]))
            ->assertOk()
            ->assertSee('Luz del Tajo')
            ->assertDontSee('Tienda Antigua')
            ->assertDontSee('Nuria Antigua')
            ->assertDontSee('15:15')
            ->assertSeeInOrder(['Nuria Compañera', 'Ana Portal'])
            ->assertSee('(yo)')
            ->assertSee('08:00–12:00')
            ->assertSee('12:30–16:30')
            ->assertSee('Descanso')
            ->assertSee('Ausente')
            ->assertSee('dia=2026-11-19', false)
            ->assertDontSee('Descanso semanal')
            ->assertDontSee('Baja médica')
            ->assertDontSee('migraña')
            ->assertDontSee('motivo familiar')
            ->assertDontSee('comentario interno')
            ->assertDontSee('21:21')
            ->assertDontSee('04:04')
            ->assertDontSee('4321')
            ->assertDontSee('12345678Z');

        $response->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_archived_publication_is_used_when_there_is_no_published_version(): void
    {
        $archived = $this->version($this->store, '2026-11-09', 'archived');
        $this->shift($archived, $this->store, $this->employee, [
            ['2026-11-09 08:20:00', '2026-11-09 12:20:00'],
        ]);

        $this->actingAs($this->user)
            ->get(route('portal.horarios', ['vista' => 'mios', 'semana' => '2026-11-09']))
            ->assertOk()
            ->assertSee('08:20–12:20');
    }

    public function test_dst_shift_keeps_wall_clock_and_uses_stored_offsets_for_duration(): void
    {
        $published = $this->version($this->store, '2026-03-23', 'published');
        $shift = $this->shift($published, $this->store, $this->employee, [
            ['2026-03-29 01:30:00', '2026-03-29 03:30:00'],
        ]);
        $shift->slots()->update([
            'starts_utc_offset_minutes' => 60,
            'ends_utc_offset_minutes' => 120,
        ]);

        $this->actingAs($this->user)
            ->get(route('portal.horarios', ['vista' => 'mios', 'semana' => '2026-03-23']))
            ->assertOk()
            ->assertSee('01:30–03:30')
            ->assertSee('1 h');
    }

    public function test_shared_admin_session_reads_only_her_schedule_and_keeps_the_company(): void
    {
        $adminRole = Role::query()->where('key', 'admin')->firstOrFail();
        $admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'jefa',
            'name' => 'Jefa',
            'email' => 'jefa@ejemplo.test',
            'password' => 'clave-segura-1',
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        $record = $this->makeEmployee('Jefa Ficha', $admin->id, $this->company);
        $record->stores()->attach($this->store->id);
        $published = $this->version($this->store, '2026-11-16', 'published');
        $this->shift($published, $this->store, $record, [
            ['2026-11-18 10:10:00', '2026-11-18 14:10:00'],
        ]);
        $this->shift($published, $this->store, $this->coworker, [
            ['2026-11-18 08:00:00', '2026-11-18 09:00:00'],
        ]);

        $this->actingAs($admin)->withSession(['company_id' => $this->otherCompany->id])
            ->get(route('portal.horarios', ['vista' => 'mios', 'semana' => '2026-11-16', 'employee_id' => $this->coworker->id]))
            ->assertOk()
            ->assertSee('10:10–14:10')
            ->assertDontSee('Jefa Ficha')
            ->assertDontSee('08:00–09:00')
            ->assertDontSee('Nuria Compañera');
        $this->assertSame($this->otherCompany->id, (int) session('company_id'));
    }

    public function test_weeks_and_days_continue_across_months_and_years(): void
    {
        $previousWeek = route('portal.horarios', ['vista' => 'mios', 'semana' => '2026-11-23', 'dia' => '2026-11-23', 'establecimiento' => $this->store->id]);
        $nextWeek = route('portal.horarios', ['vista' => 'mios', 'semana' => '2026-12-07', 'dia' => '2026-12-07', 'establecimiento' => $this->store->id]);

        $this->actingAs($this->user)
            ->get(route('portal.horarios', ['vista' => 'mios', 'semana' => '2026-11-30']))
            ->assertOk()
            ->assertSee('30 nov – 6 dic')
            ->assertSee('7 dic – 13 dic')
            ->assertSee('semana=2026-12-07', false)
            ->assertSee('dia=2026-11-30', false)
            ->assertSee('>Hoy<', false)
            ->assertSee('dia=2026-11-18', false)
            ->assertDontSee('type="date"', false)
            ->assertDontSee('Restablecer')
            ->assertSee('aria-label="Semana anterior"', false)
            ->assertSee('aria-label="Semana siguiente"', false)
            ->assertSee('data-prev="'.e($previousWeek).'"', false)
            ->assertSee('data-next="'.e($nextWeek).'"', false)
            ->assertSee('href="'.e($previousWeek).'"', false)
            ->assertSee('href="'.e($nextWeek).'"', false);

        $this->actingAs($this->user)
            ->get(route('portal.horarios', ['vista' => 'mios', 'semana' => '2026-12-28']))
            ->assertOk()
            ->assertSee('28 dic 2026 – 3 ene 2027')
            ->assertSee('semana=2027-01-04', false);

        $this->actingAs($this->user)
            ->get(route('portal.horarios', ['vista' => 'mios', 'semana' => '2027-01-04']))
            ->assertOk()
            ->assertSee('semana=2026-12-28', false)
            ->assertSee('4 ene – 10 ene');

        $this->actingAs($this->user)
            ->get(route('portal.horarios', ['vista' => 'equipo', 'dia' => '2026-11-30', 'establecimiento' => $this->store->id]))
            ->assertOk()
            ->assertSee('dia=2026-12-01', false)
            ->assertSee('dia=2026-11-29', false)
            ->assertSee('dia=2026-12-31', false)
            ->assertDontSee('Día anterior')
            ->assertDontSee('Día siguiente')
            ->assertDontSee('class="step"', false)
            ->assertSee('team-days', false)
            ->assertSee('Sin turno')
            ->assertSee('data-prev="'.e(route('portal.horarios', ['vista' => 'equipo', 'semana' => '2026-11-23', 'dia' => '2026-11-29', 'establecimiento' => $this->store->id])).'"', false)
            ->assertSee('data-next="'.e(route('portal.horarios', ['vista' => 'equipo', 'semana' => '2026-11-30', 'dia' => '2026-12-01', 'establecimiento' => $this->store->id])).'"', false);

        $this->actingAs($this->user)
            ->get(route('portal.horarios', ['vista' => 'equipo', 'dia' => '2026-12-01']))
            ->assertOk()
            ->assertSee('dia=2026-11-30', false);

        $this->actingAs($this->user)
            ->get(route('portal.horarios', ['vista' => 'equipo', 'dia' => '2027-01-01']))
            ->assertOk()
            ->assertSee('dia=2026-12-31', false)
            ->assertSee('semana=2026-12-28', false);
    }

    public function test_tabs_keep_the_week_and_the_selected_day_together(): void
    {
        $this->actingAs($this->user)
            ->get(route('portal.horarios', ['vista' => 'mios', 'semana' => '2026-11-30', 'dia' => '2026-12-02']))
            ->assertOk()
            ->assertSee(e(route('portal.horarios', [
                'vista' => 'equipo',
                'semana' => '2026-11-30',
                'dia' => '2026-12-02',
                'establecimiento' => $this->store->id,
            ])), false);

        $this->actingAs($this->user)
            ->get(route('portal.horarios', ['vista' => 'equipo', 'dia' => '2026-12-01']))
            ->assertOk()
            ->assertSee(e(route('portal.horarios', [
                'vista' => 'mios',
                'semana' => '2026-11-30',
                'dia' => '2026-12-01',
                'establecimiento' => $this->store->id,
            ])), false);
    }

    private function version(Store $store, string $week, string $status, ?WorkforceSchedulePlan $plan = null, ?Company $company = null): WorkforceSchedulePlanVersion
    {
        $company ??= $this->company;
        $plan ??= WorkforceSchedulePlan::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'period_start' => $week,
            'period_end' => CarbonImmutable::parse($week)->addDays(6)->toDateString(),
            'timezone' => 'Europe/Madrid',
        ]);

        return WorkforceSchedulePlanVersion::create([
            'plan_id' => $plan->id,
            'status' => $status,
            'version' => $status === 'draft' ? 2 : 1,
            'published_at' => $status === 'draft' ? null : '2026-11-01 09:00:00',
        ]);
    }

    private function shift(WorkforceSchedulePlanVersion $version, Store $store, Employee $employee, array $slots, int $break = 0, ?string $notes = null): WorkforceScheduleShift
    {
        $shift = WorkforceScheduleShift::create([
            'plan_version_id' => $version->id,
            'store_id' => $store->id,
            'employee_id' => $employee->id,
            'schedule_role_id' => $this->role->company_id === $store->company_id ? $this->role->id : null,
            'planned_break_minutes' => $break,
            'notes' => $notes,
        ]);
        foreach ($slots as $index => [$start, $end]) {
            $shift->slots()->create([
                'starts_at' => $start,
                'ends_at' => $end,
                'sort_order' => $index,
            ]);
        }

        return $shift;
    }

    private function makeEmployee(string $name, ?int $userId, Company $company): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'full_name' => $name,
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => '2026-01-01',
            'user_id' => $userId,
        ]);
    }

    private function schema(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->integer('level')->default(0);
            $table->json('permissions')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('username')->unique();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('full_name');
            $table->string('dni')->nullable();
            $table->string('position')->nullable();
            $table->decimal('hours', 8, 2)->nullable();
            $table->decimal('gross_salary', 10, 2)->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('employee_store', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('store_id');
            $table->timestamps();
        });
        Schema::create('workforce_schedule_roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->string('color', 7)->default('#64748B');
            $table->unsignedInteger('default_break_minutes')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('workforce_schedule_plans', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('store_id');
            $table->date('period_start');
            $table->date('period_end');
            $table->string('timezone')->default('Europe/Madrid');
            $table->timestamps();
        });
        Schema::create('workforce_schedule_plan_versions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('plan_id');
            $table->string('status', 32)->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
        Schema::create('workforce_schedule_shifts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('plan_version_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('schedule_role_id')->nullable();
            $table->unsignedInteger('planned_break_minutes')->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('workforce_schedule_shift_slots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('schedule_shift_id');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->smallInteger('starts_utc_offset_minutes')->nullable();
            $table->smallInteger('ends_utc_offset_minutes')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('workforce_absence_types', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('code', 64);
            $table->string('name');
            $table->boolean('counts_as_effective_work')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('workforce_schedule_absences', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('plan_version_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('absence_type_id');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
}
