<?php

namespace Tests\Feature\Portal;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PortalProfileTest extends TestCase
{
    private Company $company;

    private Company $otherCompany;

    private Store $store;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->schema();

        $this->company = Company::create(['name' => 'Todo Mundo Calidad']);
        $this->otherCompany = Company::create(['name' => 'Kyoto Lounge']);
        $this->store = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Luz del Tajo',
            'slug' => 'luz',
        ]);
        Store::create([
            'company_id' => $this->company->id,
            'name' => 'Miramira',
            'slug' => 'mira',
        ]);
        $this->adminRole = Role::create([
            'key' => 'admin',
            'name' => 'Admin',
            'level' => 1,
            'permissions' => [],
        ]);
    }

    public function test_profile_reads_only_the_signed_in_employee(): void
    {
        $user = $this->user('maria.cruz', $this->adminRole, $this->company->id);
        $this->grant($user, $this->company->id);
        $this->grant($user, $this->otherCompany->id);
        $employee = $this->employee($user, [
            'full_name' => 'Maria Cruz',
            'first_name' => 'Maria',
            'last_name' => 'Cruz',
            'dni' => '12345678Z',
            'phone' => '600111222',
            'email' => 'maria@ejemplo.test',
            'birth_date' => '1992-03-15',
            'street' => 'Calle Mayor 1',
            'postal_code' => '45001',
            'city' => 'Toledo',
            'social_security' => '281112223334',
            'iban' => 'ES9121000418450200051332',
            'position' => 'Camarera',
            'hours' => 32,
            'start_date' => '2024-02-01',
            'gross_salary' => 2400.50,
            'shirt_size' => 'M',
            'blazer_size' => '38',
            'pants_size' => '40',
        ]);
        $employee->stores()->attach([$this->store->id, Store::where('slug', 'mira')->value('id')]);
        $stranger = $this->employee(null, [
            'company_id' => $this->otherCompany->id,
            'full_name' => 'Nora Kyoto',
            'first_name' => 'Nora',
            'last_name' => 'Kyoto',
            'dni' => '00000000T',
            'iban' => 'ES0000111122223333444455',
            'social_security' => '999999999999',
            'gross_salary' => 9999,
        ]);
        $before = $employee->only(['full_name', 'first_name', 'last_name', 'iban', 'dni', 'phone', 'social_security', 'shirt_size']);

        $this->actingAs($user)->withSession(['company_id' => $this->otherCompany->id]);

        $this->get(route('portal.perfil', ['employee_id' => $stranger->id]))
            ->assertOk()
            ->assertSee('Maria Cruz')
            ->assertSee('Todo Mundo Calidad')
            ->assertSee('Datos personales')
            ->assertSee('Datos bancarios')
            ->assertSee('Mis documentos')
            ->assertSee('Uniforme')
            ->assertSee('Seguridad y acceso')
            ->assertSee('Mis solicitudes')
            ->assertSee('Horarios')
            ->assertSee('Mis horas')
            ->assertSee('Cerrar sesión')
            ->assertSee('data-theme="dark"', false)
            ->assertDontSee('Nora Kyoto')
            ->assertDontSee('2400')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->get(route('portal.perfil.personal', ['employee_id' => $stranger->id]))
            ->assertOk()
            ->assertSeeInOrder([
                'Identidad',
                'Nombre',
                'Maria',
                'Apellidos',
                'Cruz',
                'Fecha de nacimiento',
                '15/03/1992',
                'DNI/NIE',
                '12345678Z',
                'Contacto',
                'Teléfono',
                '600111222',
                'Dirección',
                'Calle Mayor 1, 45001, Toledo',
                'Información administrativa',
                'Nº Seguridad Social',
                '281112223334',
            ])
            ->assertDontSee('Nombre completo')
            ->assertDontSee('pendientes de completar')
            ->assertSee('class="sheet-pair"', false)
            ->assertSee('class="field field-change is-wrap"', false)
            ->assertDontSee('<form', false)
            ->assertDontSee('Nora')
            ->assertDontSee('00000000T')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->get(route('portal.perfil.laboral'))
            ->assertOk()
            ->assertSeeInOrder([
                'Empresa y establecimientos',
                'Todo Mundo Calidad',
                'Establecimientos',
                '<li>Luz del Tajo</li>',
                '<li>Miramira</li>',
                'Puesto y condiciones laborales',
                'Puesto de trabajo',
                'Camarera',
                'Fecha de alta',
                '01/02/2024',
                'Jornada semanal',
                '32 h semanales',
            ], false)
            ->assertSee('class="sheet-pair"', false)
            ->assertDontSee('Fecha de finalización')
            ->assertDontSee('<form', false)
            ->assertDontSee('Kyoto Lounge')
            ->assertDontSee('2400');

        $bank = $this->get(route('portal.perfil.banco', ['employee_id' => $stranger->id]));
        $bank->assertOk()
            ->assertSee('<section class="block">', false)
            ->assertSee('<dt>IBAN</dt>', false)
            ->assertSee('class="is-wide"', false)
            ->assertSee('ES91')
            ->assertSee('1332')
            ->assertSee('>Ver IBAN</button>', false)
            ->assertDontSee('ES9121000418450200051332')
            ->assertDontSee('2100041845020005')
            ->assertDontSee('ES0000111122223333444455')
            ->assertDontSee('281112223334')
            ->assertDontSee('bolsa')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->getJson(route('portal.perfil.iban', ['employee_id' => $stranger->id]))
            ->assertOk()
            ->assertExactJson(['iban' => 'ES91 2100 0418 4502 0005 1332'])
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->get(route('portal.perfil.uniforme'))
            ->assertOk()
            ->assertSeeInOrder(['Tallas', 'Camiseta', 'M', 'Blazer', '38', 'Pantalón', '40'])
            ->assertDontSee('No hay tallas guardadas');

        $this->get(route('portal.perfil.seguridad'))
            ->assertOk()
            ->assertSee('maria.cruz')
            ->assertSee('PIN de fichaje')
            ->assertSee('Para registrar entradas y salidas')
            ->assertSee('Cambiar contraseña')
            ->assertDontSee('no se restablece')
            ->assertDontSee('type="password"', false);

        $this->get(route('portal.perfil.documentos'))
            ->assertOk()
            ->assertSee('Todavía no hay nóminas disponibles.')
            ->assertSee('Todavía no hay documentos personales disponibles.')
            ->assertDontSee('type="file"', false);

        $this->get(route('portal.perfil.solicitudes'))
            ->assertOk()
            ->assertSee('Todavía no tienes solicitudes')
            ->assertDontSee('<form', false);

        $this->post(route('portal.perfil.personal'))->assertStatus(405);
        $this->assertSame($before, $employee->fresh()->only(array_keys($before)));
    }

    public function test_old_employee_keeps_full_name_and_shows_empty_optional_fields(): void
    {
        $user = $this->user('karen.portal', Role::create([
            'key' => 'portal_employee',
            'name' => 'Portal',
            'level' => 5,
            'permissions' => [],
        ]), $this->company->id);
        $employee = $this->employee($user, [
            'full_name' => 'Karen Granados',
            'position' => 'Dependienta',
        ]);
        $employee->stores()->attach($this->store->id);

        $this->actingAs($user)->withSession(['company_id' => $this->company->id]);

        $this->get(route('portal.perfil.personal'))
            ->assertOk()
            ->assertSeeInOrder([
                'Nombre',
                'Sin dato',
                'Apellidos',
                'Sin dato',
                'Nombre completo',
                'Karen Granados',
                'El nombre y los apellidos están pendientes de completar en la ficha.',
                'Fecha de nacimiento',
                'Sin dato',
                'Teléfono',
                'Sin dato',
                'Nº Seguridad Social',
                'Sin dato',
            ])
            ->assertSee('Solicitar cambio de Nombre')
            ->assertSee('Solicitar cambio de Apellidos')
            ->assertDontSee('>Karen<')
            ->assertDontSee('>Granados<');

        $this->get(route('portal.perfil.banco'))
            ->assertOk()
            ->assertSee('<section class="block">', false)
            ->assertSee('<dt>IBAN</dt>', false)
            ->assertSee('class="is-wide"', false)
            ->assertSee('is-empty', false)
            ->assertSee('Sin IBAN en la ficha')
            ->assertDontSee('Ver IBAN');

        $this->getJson(route('portal.perfil.iban'))->assertNotFound();

        $this->get(route('portal.perfil.uniforme'))
            ->assertOk()
            ->assertDontSee('No hay tallas guardadas en la ficha.')
            ->assertSee('Camiseta')
            ->assertSee('Sin dato')
            ->assertSee('Solicitar cambio de Camiseta');

        $this->get(route('portal.perfil.seguridad'))
            ->assertOk()
            ->assertSee('PIN de fichaje')
            ->assertDontSee('1234');
    }

    public function test_long_personal_and_labor_values_stay_readable_and_read_only(): void
    {
        $this->company->update([
            'name' => 'Todo Mundo Calidad Sociedad Limitada de Hostelería y Servicios',
        ]);
        $user = $this->user('larga.portal', $this->adminRole, $this->company->id);
        $this->grant($user, $this->company->id);
        $employee = $this->employee($user, [
            'full_name' => 'Maria Del Carmen De La Cruz Laguna Fernandez',
            'first_name' => 'Maria Del Carmen',
            'last_name' => 'De La Cruz Laguna Fernandez',
            'email' => 'maria.delcarmen.delacruz.laguna@establecimientos.ejemplo.test',
            'street' => 'Avenida de la Constitución de los Establecimientos',
            'postal_code' => '45005',
            'city' => 'Toledo',
            'position' => 'Responsable de sala y eventos',
            'hours' => 40,
            'start_date' => '2024-06-03',
        ]);
        $third = Store::create([
            'company_id' => $this->company->id,
            'name' => 'Centro Comercial Luz del Tajo Planta Baja',
            'slug' => 'luz-baja',
        ]);
        $employee->stores()->attach([
            $this->store->id,
            Store::where('slug', 'mira')->value('id'),
            $third->id,
        ]);

        $this->actingAs($user)->withSession(['company_id' => $this->otherCompany->id]);

        $personal = $this->get(route('portal.perfil.personal'))->assertOk();
        $personal
            ->assertSeeInOrder([
                'Maria Del Carmen',
                'De La Cruz Laguna Fernandez',
                'Fecha de nacimiento',
                'Sin dato',
                'maria.delcarmen.delacruz.laguna@establecimientos.ejemplo.test',
                'Avenida de la Constitución de los Establecimientos, 45005, Toledo',
            ])
            ->assertSee('class="field field-change is-wrap"', false)
            ->assertSee('is-empty', false)
            ->assertDontSee('<input', false)
            ->assertDontSee('<form', false);

        $this->get(route('portal.perfil.laboral'))
            ->assertOk()
            ->assertSee('Todo Mundo Calidad Sociedad Limitada de Hostelería y Servicios')
            ->assertSeeInOrder([
                '<li>Centro Comercial Luz del Tajo Planta Baja</li>',
                '<li>Luz del Tajo</li>',
                '<li>Miramira</li>',
                'Puesto de trabajo',
                'Responsable de sala y eventos',
                'Fecha de alta',
                '03/06/2024',
                'Jornada semanal',
                '40 h semanales',
            ], false)
            ->assertDontSee('<input', false)
            ->assertDontSee('Kyoto Lounge');
    }

    public function test_profile_styles_follow_light_and_dark_tokens(): void
    {
        $this->get(route('portal.asset.css'))->assertOk();
        $css = file_get_contents(public_path('portal-assets/css/portal.css'));

        $this->assertStringContainsString('html.dark', $css);
        $this->assertStringContainsString('.menu a', $css);
        $this->assertStringContainsString('background: var(--card)', $css);
        $this->assertStringContainsString('.facts div.is-wide', $css);
        $this->assertStringContainsString('.sheet-pair', $css);
        $this->assertStringContainsString('.tags li', $css);
        $this->assertStringContainsString('text-align: left', $css);
        $this->assertStringContainsString('overflow-wrap: anywhere', $css);
        $this->assertStringContainsString("const CACHE = 'fintrax-portal-shell-v31';", file_get_contents(public_path('portal-assets/sw.js')));
        $this->assertStringContainsString('calc(128px + env(safe-area-inset-bottom))', $css);
    }

    private function user(string $username, Role $role, int $companyId): User
    {
        return User::create([
            'company_id' => $companyId,
            'username' => $username,
            'name' => $username,
            'email' => $username.'@ejemplo.test',
            'password' => 'clave-segura-1',
            'role_id' => $role->id,
            'is_active' => true,
            'must_change_password' => false,
        ]);
    }

    private function grant(User $user, int $companyId): void
    {
        DB::table('company_user')->insert([
            'user_id' => $user->id,
            'company_id' => $companyId,
            'role_id' => $user->role_id,
            'store_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function employee(?User $user, array $overrides): Employee
    {
        return Employee::withoutGlobalScopes()->create(array_merge([
            'company_id' => $this->company->id,
            'full_name' => 'Empleada',
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => '2024-01-01',
            'user_id' => $user?->id,
        ], $overrides));
    }

    private function schema(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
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
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->string('slug')->unique();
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
            $table->timestamps();
        });
        Schema::create('company_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('full_name');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('dni')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('street')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('city')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('social_security')->nullable();
            $table->string('iban')->nullable();
            $table->string('position')->nullable();
            $table->decimal('hours', 8, 2)->nullable();
            $table->decimal('gross_salary', 10, 2)->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('shirt_size')->nullable();
            $table->string('blazer_size')->nullable();
            $table->string('pants_size')->nullable();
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
        Schema::create('payrolls', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('file_name')->nullable();
            $table->date('date')->nullable();
            $table->unsignedTinyInteger('month')->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->text('base64_content')->nullable();
            $table->string('file_path')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('employee_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('type')->nullable();
            $table->string('title')->nullable();
            $table->date('document_date')->nullable();
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
        });
    }
}
