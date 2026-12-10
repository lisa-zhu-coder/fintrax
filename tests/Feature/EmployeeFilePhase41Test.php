<?php

namespace Tests\Feature;

use App\Http\Controllers\EmployeeController;
use App\Models\Company;
use App\Models\Employee;
use App\Models\JobPosition;
use App\Models\Payroll;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Feature\Concerns\UsesPublishedSchema;
use Tests\TestCase;

class EmployeeFilePhase41Test extends TestCase
{
    use UsesPublishedSchema;

    private Company $company;

    private Company $otherCompany;

    private Store $store;

    private User $admin;

    private JobPosition $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPublishedSchema();
        $this->extendEmployeeFile();

        $this->company = Company::create(['name' => 'Sociedad Uno']);
        $this->otherCompany = Company::create(['name' => 'Sociedad Dos']);
        $this->store = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Centro',
            'slug' => 'centro-fase-41',
        ]);
        $role = Role::create([
            'key' => 'admin',
            'name' => 'Admin',
            'level' => 10,
            'permissions' => [],
        ]);
        $this->admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin.fase41',
            'name' => 'Admin Fase',
            'email' => 'admin.fase41@test.local',
            'password' => Hash::make('secreta-original'),
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        $this->job = JobPosition::create([
            'company_id' => $this->company->id,
            'name' => 'Dependienta',
            'sort_order' => 1,
        ]);
    }

    public function test_new_employee_builds_normalized_full_name_and_keeps_social_security_in_personal_data(): void
    {
        $this->asAdmin()->get(route('employees.create'))
            ->assertOk()
            ->assertDontSee('name="full_name"', false)
            ->assertSeeInOrder([
                'Datos personales',
                'Datos laborales',
                'Nombre',
                'Apellidos',
                'Número de Seguridad Social',
                'Puesto',
                'Contrato y jornada',
                'Uniforme',
                'Acceso de usuario',
            ])
            ->assertDontSee('Información Financiera', false)
            ->assertDontSee('Los documentos se añaden', false);

        $create = $this->asAdmin()->get(route('employees.create'));
        $labor = substr($create->getContent(), (int) strpos($create->getContent(), 'id="create-laborales"'));
        $this->assertStringNotContainsString('name="social_security"', $labor);

        $this->asAdmin()->post(route('employees.store'), [
            'first_name' => 'maria',
            'last_name' => 'de la cruz',
            'full_name' => 'Nombre Distinto',
            'dni' => '12345678Z',
            'social_security' => '281234567840',
            'job_position_id' => $this->job->id,
            'hours' => 40,
            'start_date' => '2026-01-15',
            'store_ids' => [$this->store->id],
        ])->assertRedirect(route('employees.index'));

        $employee = Employee::where('dni', '12345678Z')->firstOrFail();
        $this->assertSame('Maria', $employee->first_name);
        $this->assertSame('De La Cruz', $employee->last_name);
        $this->assertSame('Maria De La Cruz', $employee->full_name);
        $this->assertSame('281234567840', $employee->social_security);

        $show = $this->asAdmin()->get(route('employees.show', $employee));
        $show->assertOk()->assertSeeInOrder([
            'Información Personal',
            'Maria',
            'De La Cruz',
            '281234567840',
            'Información Laboral',
            'Documentos',
            'Cuenta de usuario',
        ])->assertDontSee('Nombre heredado');
    }

    public function test_old_employee_keeps_full_name_until_both_parts_are_saved(): void
    {
        $password = $this->admin->password;
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Maria Laguna',
            'dni' => '87654321X',
            'position' => 'Dependienta',
            'job_position_id' => $this->job->id,
            'hours' => 20,
            'start_date' => '2024-03-01',
            'social_security' => '289998887766',
            'user_id' => $this->admin->id,
        ]);
        $employee->stores()->attach($this->store->id);
        $payroll = Payroll::create([
            'employee_id' => $employee->id,
            'file_name' => 'nomina-ana.pdf',
            'date' => '2026-10-01',
            'file_path' => 'payrolls/ana.pdf',
        ]);

        $this->asAdmin()->get(route('employees.edit', $employee))
            ->assertOk()
            ->assertDontSee('name="full_name"', false)
            ->assertSee('Nombre en listados y nóminas: Ana Maria Laguna');

        $this->asAdmin()->put(route('employees.update', $employee), $this->employeePayload($employee, [
            'full_name' => 'Nombre Inventado',
            'phone' => '600111222',
        ]))->assertRedirect(route('employees.show', $employee));

        $employee->refresh();
        $this->assertNull($employee->first_name);
        $this->assertNull($employee->last_name);
        $this->assertSame('Ana Maria Laguna', $employee->full_name);
        $this->assertSame('600111222', $employee->phone);
        $this->assertSame('289998887766', $employee->social_security);
        $this->assertSame($password, $this->admin->fresh()->password);
        $this->assertSame('nomina-ana.pdf', $payroll->fresh()->file_name);

        $this->asAdmin()->get(route('employees.index', ['q' => 'Laguna']))
            ->assertOk()
            ->assertSee('Ana Maria Laguna');
        $this->assertSame($employee->id, $this->matchPayroll('ana-maria-laguna.pdf')?->id);
        $this->assertNull($this->matchPayroll('ana-lopez.pdf'));

        $this->asAdmin()->from(route('employees.edit', $employee))
            ->put(route('employees.update', $employee), $this->employeePayload($employee, [
                'first_name' => 'Ana',
            ]))
            ->assertRedirect(route('employees.edit', $employee))
            ->assertSessionHasErrors('last_name');
        $employee->refresh();
        $this->assertNull($employee->first_name);
        $this->assertSame('Ana Maria Laguna', $employee->full_name);

        $this->asAdmin()->put(route('employees.update', $employee), $this->employeePayload($employee, [
            'first_name' => 'ana',
            'last_name' => 'lopez',
            'full_name' => 'Otra Persona Distinta',
        ]))->assertRedirect(route('employees.show', $employee));

        $employee->refresh();
        $this->assertSame('Ana', $employee->first_name);
        $this->assertSame('Lopez', $employee->last_name);
        $this->assertSame('Ana Lopez', $employee->full_name);
        $this->assertSame($employee->id, $payroll->fresh()->employee_id);
        $this->assertSame($employee->id, $this->matchPayroll('ana-lopez.pdf')?->id);
        $this->assertNull($this->matchPayroll('ana-maria-laguna.pdf'));
        $this->assertSame($employee->id, $this->matchPayroll('nomina.pdf', 'NSS 289998887766')?->id);

        $this->asAdmin()->get(route('employees.index', ['q' => 'Lopez']))
            ->assertOk()
            ->assertSee('Ana Lopez');
        $this->asAdmin()->get(route('employees.index', ['q' => 'Laguna']))
            ->assertOk()
            ->assertDontSee('Ana Maria Laguna');
    }

    public function test_birth_date_is_optional_and_does_not_rewrite_existing_employee_data(): void
    {
        $this->asAdmin()->post(route('employees.store'), [
            'first_name' => 'lucia',
            'last_name' => 'navarro',
            'dni' => '44556677B',
            'birth_date' => '1990-05-02',
            'social_security' => '281111111111',
            'job_position_id' => $this->job->id,
            'hours' => 30,
            'start_date' => '2026-02-01',
            'store_ids' => [$this->store->id],
        ])->assertRedirect(route('employees.index'));

        $created = Employee::where('dni', '44556677B')->firstOrFail();
        $this->assertSame('1990-05-02', $created->birth_date?->toDateString());
        $this->assertSame('Lucia Navarro', $created->full_name);
        $this->asAdmin()->get(route('employees.show', $created))
            ->assertOk()
            ->assertSee('02/05/1990');

        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Maria Laguna',
            'dni' => '87654321X',
            'position' => 'Dependienta',
            'job_position_id' => $this->job->id,
            'hours' => 20,
            'start_date' => '2024-03-01',
            'social_security' => '289998887766',
        ]);
        $employee->stores()->attach($this->store->id);
        $payroll = Payroll::create([
            'employee_id' => $employee->id,
            'file_name' => 'nomina-nacimiento.pdf',
            'date' => '2026-10-01',
            'file_path' => 'payrolls/nacimiento.pdf',
        ]);

        $this->asAdmin()->get(route('employees.show', $employee))
            ->assertOk()
            ->assertSee('Fecha de nacimiento')
            ->assertSee('Sin dato')
            ->assertSee('Nombre heredado')
            ->assertSee('Ana Maria Laguna');
        $this->assertNull($employee->fresh()->birth_date);

        $this->asAdmin()->from(route('employees.edit', $employee))
            ->put(route('employees.update', $employee), $this->employeePayload($employee, [
                'birth_date' => '2099-01-01',
                'phone' => '600000001',
                'return_tab' => 'laborales',
            ]))
            ->assertRedirect(route('employees.edit', $employee))
            ->assertSessionHasErrors('birth_date');
        $failed = $this->actingAs($this->admin)->get(route('employees.edit', $employee))
            ->assertOk()
            ->assertSee('value="2099-01-01"', false)
            ->assertSee('value="600000001"', false)
            ->assertSee('No se han guardado los cambios')
            ->assertDontSee('name="iban"', false)
            ->assertDontSee('name="full_name"', false);
        $this->assertMatchesRegularExpression('/id="edit-tab-personales"[^>]*aria-selected="true"/s', $failed->getContent());
        $this->assertMatchesRegularExpression('/id="edit-tab-laborales"[^>]*aria-selected="false"/s', $failed->getContent());
        $employee->refresh();
        $this->assertNull($employee->birth_date);
        $this->assertSame('Ana Maria Laguna', $employee->full_name);

        $this->asAdmin()->from(route('employees.edit', $employee))
            ->put(route('employees.update', $employee), $this->employeePayload($employee, [
                'birth_date' => '1899-12-31',
            ]))
            ->assertRedirect(route('employees.edit', $employee))
            ->assertSessionHasErrors('birth_date');

        $this->asAdmin()->put(route('employees.update', $employee), $this->employeePayload($employee, [
            'birth_date' => '1988-11-07',
        ]))->assertRedirect(route('employees.show', $employee));

        $employee->refresh();
        $this->assertSame('1988-11-07', $employee->birth_date?->toDateString());
        $this->assertSame('Ana Maria Laguna', $employee->full_name);
        $this->assertNull($employee->first_name);
        $this->assertNull($employee->last_name);
        $this->assertSame('289998887766', $employee->social_security);
        $this->assertSame('20.00', (string) $employee->hours);
        $this->assertSame($employee->id, $payroll->fresh()->employee_id);
        $this->assertSame($employee->id, $this->matchPayroll('ana-maria-laguna.pdf')?->id);

        $this->asAdmin()->put(route('employees.update', $employee), $this->employeePayload($employee, [
            'phone' => '611222333',
            'return_tab' => 'laborales',
        ]))->assertRedirect(route('employees.show', $employee).'?tab=laborales');
        $employee->refresh();
        $this->assertSame('1988-11-07', $employee->birth_date?->toDateString());
        $this->assertSame('611222333', $employee->phone);
        $this->assertSame('Ana Maria Laguna', $employee->full_name);

        $this->asAdmin()->get(route('employees.edit', $employee))
            ->assertOk()
            ->assertSee('value="1988-11-07"', false);
    }

    public function test_another_company_employee_stays_out_of_the_list_and_the_file(): void
    {
        $foreign = Employee::create([
            'company_id' => $this->otherCompany->id,
            'full_name' => 'Carmen Privada',
            'dni' => '11111111H',
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => '2025-01-01',
        ]);

        $this->asAdmin()->get(route('employees.index', ['q' => 'Carmen']))
            ->assertOk()
            ->assertDontSee('Carmen Privada');
        $this->asAdmin()->get(route('employees.show', $foreign))->assertNotFound();
        $this->asAdmin()->get(route('employees.edit', $foreign))->assertNotFound();
    }

    public function test_employee_form_links_one_file_per_company_to_the_same_account(): void
    {
        $foreign = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->otherCompany->id,
            'full_name' => 'Admin En Otra',
            'position' => 'Dependienta',
            'hours' => 20,
            'start_date' => '2025-01-01',
            'user_id' => $this->admin->id,
        ]);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Admin Aqui',
            'dni' => '55555555K',
            'position' => 'Dependienta',
            'job_position_id' => $this->job->id,
            'hours' => 20,
            'start_date' => '2025-01-01',
        ]);
        $employee->stores()->attach($this->store->id);

        $this->asAdmin()->put(route('employees.update', $employee), $this->employeePayload($employee, [
            'user_id' => $this->admin->id,
        ]))->assertRedirect(route('employees.show', $employee))
            ->assertSessionHasNoErrors();
        $this->assertSame($this->admin->id, (int) $employee->fresh()->user_id);
        $this->assertSame($this->admin->id, (int) $foreign->fresh()->user_id);

        $archived = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Archivada Aqui',
            'dni' => '66666666Q',
            'position' => 'Dependienta',
            'job_position_id' => $this->job->id,
            'hours' => 20,
            'start_date' => '2024-01-01',
        ]);
        $archived->stores()->attach($this->store->id);
        $archived->delete();

        $this->asAdmin()->from(route('employees.edit', $employee))
            ->put(route('employees.update', $employee), $this->employeePayload($employee, [
                'user_id' => $this->admin->id,
                'phone' => '600000001',
            ]))->assertSessionHasNoErrors();

        $third = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Tercera Aqui',
            'dni' => '77777777B',
            'position' => 'Dependienta',
            'job_position_id' => $this->job->id,
            'hours' => 20,
            'start_date' => '2025-01-01',
        ]);
        $third->stores()->attach($this->store->id);

        $this->asAdmin()->from(route('employees.edit', $third))
            ->put(route('employees.update', $third), $this->employeePayload($third, [
                'user_id' => $this->admin->id,
            ]))->assertRedirect(route('employees.edit', $third))
            ->assertSessionHasErrors(['user_id' => 'Esa cuenta ya está vinculada a otra ficha de esta empresa.']);
        $this->assertNull($third->fresh()->user_id);

        $employee->forceFill(['user_id' => null])->save();
        Employee::withTrashed()->whereKey($archived->id)->update(['user_id' => $this->admin->id]);

        $this->asAdmin()->from(route('employees.edit', $third))
            ->put(route('employees.update', $third), $this->employeePayload($third, [
                'user_id' => $this->admin->id,
            ]))->assertSessionHasErrors('user_id');
        $this->assertNull($third->fresh()->user_id);

        $this->asAdmin()->post(route('employees.store'), [
            'first_name' => 'nueva',
            'last_name' => 'repetida',
            'dni' => '88888888Y',
            'job_position_id' => $this->job->id,
            'hours' => 20,
            'start_date' => '2026-01-15',
            'store_ids' => [$this->store->id],
            'user_id' => $this->admin->id,
        ])->assertOk()->assertSee('Esa cuenta ya está vinculada a otra ficha de esta empresa.');
        $this->assertNull(Employee::where('dni', '88888888Y')->first());
        $this->assertSame(1, User::query()->count());
    }

    private function employeePayload(Employee $employee, array $overrides = []): array
    {
        return array_merge([
            'dni' => $employee->dni,
            'social_security' => $employee->social_security,
            'job_position_id' => $employee->job_position_id,
            'hours' => $employee->hours,
            'start_date' => $employee->start_date->toDateString(),
            'store_ids' => [$this->store->id],
            'user_id' => $employee->user_id,
        ], $overrides);
    }

    public function test_access_tab_keeps_one_account_block_for_missing_pending_and_active_accounts(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'activated_at')) {
                $table->timestamp('activated_at')->nullable();
            }
            if (! Schema::hasColumn('users', 'must_change_password')) {
                $table->boolean('must_change_password')->default(false);
            }
        });

        $portalRole = Role::create([
            'key' => 'portal_employee',
            'name' => 'Empleado del portal',
            'level' => 50,
            'permissions' => [],
        ]);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'full_name' => 'Ana Portal',
            'first_name' => 'Ana',
            'last_name' => 'Portal',
            'dni' => '11223344A',
            'position' => 'Dependienta',
            'job_position_id' => $this->job->id,
            'hours' => 40,
            'start_date' => '2026-01-15',
        ]);
        $employee->stores()->attach($this->store->id);

        $empty = $this->asAdmin()->get(route('employees.show', $employee));
        $empty->assertOk()
            ->assertSee('Cuenta de usuario')
            ->assertSee('Sin cuenta')
            ->assertSee('Dar acceso al portal')
            ->assertSee(route('employees.portal-access.store', $employee), false)
            ->assertSee('PIN de fichaje')
            ->assertDontSee('Portal móvil')
            ->assertDontSee('La cuenta es la misma para Fintrax Web y Workforce Móvil');

        $account = User::create([
            'company_id' => $this->company->id,
            'username' => 'ana.portal',
            'name' => 'Ana Portal',
            'email' => 'ana.portal@test.local',
            'password' => Hash::make('clave-prueba'),
            'role_id' => $portalRole->id,
            'is_active' => true,
            'activated_at' => null,
            'must_change_password' => true,
        ]);
        $employee->update(['user_id' => $account->id]);

        $pending = $this->asAdmin()->get(route('employees.show', $employee->fresh()));
        $pending->assertOk()
            ->assertSeeInOrder(['Nombre de usuario', 'ana.portal', 'Rol', 'Empleado del portal', 'Estado', 'Invitación pendiente'])
            ->assertSee('Reenviar invitación')
            ->assertSee(route('employees.portal-access.store', $employee), false)
            ->assertDontSee('Portal móvil')
            ->assertDontSee('La cuenta es la misma para Fintrax Web y Workforce Móvil')
            ->assertDontSee('Dar acceso al portal');

        $account->update(['activated_at' => now(), 'must_change_password' => false]);

        $active = $this->asAdmin()->get(route('employees.show', $employee->fresh()));
        $active->assertOk()
            ->assertSeeInOrder(['Nombre de usuario', 'ana.portal', 'Rol', 'Empleado del portal', 'Estado', 'Activa'])
            ->assertSee('PIN de fichaje')
            ->assertDontSee('Reenviar invitación')
            ->assertDontSee('Dar acceso al portal')
            ->assertDontSee(route('employees.portal-access.store', $employee), false)
            ->assertDontSee('Portal móvil')
            ->assertDontSee('La cuenta es la misma para Fintrax Web y Workforce Móvil');
    }

    private function matchPayroll(string $fileName, string $pdfText = ''): ?Employee
    {
        session(['company_id' => $this->company->id]);
        $matcher = new ReflectionMethod(EmployeeController::class, 'findEmployeeByFile');

        return $matcher->invoke(app(EmployeeController::class), $fileName, $pdfText);
    }

    private function asAdmin()
    {
        return $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id]);
    }

    private function extendEmployeeFile(): void
    {
        $columns = [
            'first_name' => fn (Blueprint $table) => $table->string('first_name')->nullable(),
            'last_name' => fn (Blueprint $table) => $table->string('last_name')->nullable(),
            'dni' => fn (Blueprint $table) => $table->string('dni')->nullable(),
            'phone' => fn (Blueprint $table) => $table->string('phone')->nullable(),
            'email' => fn (Blueprint $table) => $table->string('email')->nullable(),
            'street' => fn (Blueprint $table) => $table->string('street')->nullable(),
            'postal_code' => fn (Blueprint $table) => $table->string('postal_code')->nullable(),
            'city' => fn (Blueprint $table) => $table->string('city')->nullable(),
            'social_security' => fn (Blueprint $table) => $table->string('social_security')->nullable(),
            'iban' => fn (Blueprint $table) => $table->string('iban')->nullable(),
            'gross_salary' => fn (Blueprint $table) => $table->decimal('gross_salary', 10, 2)->nullable(),
            'net_salary' => fn (Blueprint $table) => $table->decimal('net_salary', 10, 2)->nullable(),
            'additional_hour_rate' => fn (Blueprint $table) => $table->decimal('additional_hour_rate', 10, 2)->nullable(),
            'shirt_size' => fn (Blueprint $table) => $table->string('shirt_size')->nullable(),
            'blazer_size' => fn (Blueprint $table) => $table->string('blazer_size')->nullable(),
            'pants_size' => fn (Blueprint $table) => $table->string('pants_size')->nullable(),
            'job_position_id' => fn (Blueprint $table) => $table->unsignedBigInteger('job_position_id')->nullable(),
            'end_date' => fn (Blueprint $table) => $table->date('end_date')->nullable(),
            'birth_date' => fn (Blueprint $table) => $table->date('birth_date')->nullable(),
        ];
        $missing = array_filter(
            $columns,
            fn (string $column) => ! Schema::hasColumn('employees', $column),
            ARRAY_FILTER_USE_KEY
        );
        if ($missing !== []) {
            Schema::table('employees', function (Blueprint $table) use ($missing) {
                foreach ($missing as $add) {
                    $add($table);
                }
            });
        }

        Schema::create('job_positions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }
}
