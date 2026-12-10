<?php

namespace Tests\Feature\Portal;

use App\Models\Employee;
use App\Models\EmployeeChangeRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PortalChangeTest extends TestCase
{
    private User $owner;

    private Employee $employee;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'employee_changes.version' => 1,
            'employee_changes.cipher_key' => 'base64:'.base64_encode(str_repeat('c', 32)),
            'employee_changes.lookup_key' => 'base64:'.base64_encode(str_repeat('d', 32)),
            'employee_changes.previous_version' => null,
            'employee_changes.previous_cipher_key' => null,
            'employee_changes.previous_lookup_key' => null,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->schema();

        $company = DB::table('companies')->insertGetId(['name' => 'Todo Mundo Calidad', 'created_at' => now(), 'updated_at' => now()]);
        $role = Role::query()->create(['key' => 'portal_employee', 'name' => 'Portal', 'level' => 5, 'permissions' => []]);
        $this->owner = $this->user($company, $role, 'prueba.portal', 'acceso@example.test');
        $this->employee = Employee::withoutGlobalScopes()->create([
            'company_id' => $company,
            'full_name' => 'Ana López',
            'first_name' => 'Ana',
            'last_name' => 'López',
            'dni' => '12345678Z',
            'phone' => '600000000',
            'email' => 'ana.lopez@example.test',
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => '2020-01-01',
            'user_id' => $this->owner->id,
        ]);
        $otherCompany = DB::table('companies')->insertGetId(['name' => 'Otra', 'created_at' => now(), 'updated_at' => now()]);
        $this->other = $this->user($otherCompany, $role, 'otra.portal', 'otra@example.test');
        Employee::withoutGlobalScopes()->create([
            'company_id' => $otherCompany,
            'full_name' => 'Otra Persona',
            'first_name' => 'Otra',
            'last_name' => 'Persona',
            'phone' => '611111111',
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => '2020-01-01',
            'user_id' => $this->other->id,
        ]);
    }

    public function test_employee_requests_reviews_and_keeps_the_official_file(): void
    {
        $this->actingAs($this->owner)->withSession(['company_id' => $this->employee->company_id]);

        $this->get(route('portal.perfil.personal', ['employee_id' => 999]))
            ->assertOk()
            ->assertSee('Solicitar cambio de Teléfono')
            ->assertSee('600000000')
            ->assertDontSee('Salario')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->get(route('portal.perfil.laboral'))
            ->assertOk()
            ->assertDontSee('Solicitar cambio');

        $this->get(route('portal.changes.create', 'gross_salary'))->assertNotFound();
        $this->get(route('portal.changes.create', 'phone'))
            ->assertOk()
            ->assertSee('Valor actual')
            ->assertSee('600000000')
            ->assertSee('Revisar solicitud')
            ->assertDontSee('localStorage.setItem', false)
            ->assertDontSee('indexedDB', false);

        $this->post(route('portal.changes.review'), ['field' => 'phone', 'value' => '600111222'])
            ->assertRedirect(route('portal.changes.confirm'));
        $this->get(route('portal.changes.confirm'))
            ->assertOk()
            ->assertSee('class="block review-card"', false)
            ->assertSee('class="review-note"', false)
            ->assertSee('El cambio se aplicará cuando una persona autorizada lo apruebe.')
            ->assertSee('600111222')
            ->assertSee('Enviar solicitud');

        $this->post(route('portal.changes.store'))
            ->assertRedirect();
        $request = EmployeeChangeRequest::query()->first();
        $this->assertNotNull($request);
        $this->assertSame('pending', $request->status);
        $this->assertSame('600000000', $this->employee->fresh()->phone);
        $this->assertStringNotContainsString('600111222', $request->proposed_encrypted);

        $this->get(route('portal.changes.show', $request))
            ->assertOk()
            ->assertSee('class="request-head"', false)
            ->assertSee('class="request-status is-pending"', false)
            ->assertSee('Pendiente')
            ->assertSee('Cancelar solicitud')
            ->assertSeeInOrder(['Valor al solicitar', '600000000', 'Valor solicitado', '600111222', 'Valor oficial actual', '600000000'])
            ->assertDontSee('Valor anterior no disponible')
            ->assertDontSee($request->baseline_encrypted, false)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get(route('portal.perfil.solicitudes'))
            ->assertOk()
            ->assertSeeInOrder(['Teléfono', 'Pendiente']);

        $this->post(route('portal.changes.review'), ['field' => 'phone', 'value' => '600222333'])
            ->assertRedirect(route('portal.changes.confirm'));
        $this->post(route('portal.changes.store'))
            ->assertRedirect(route('portal.changes.show', $request));
        $this->assertSame(1, EmployeeChangeRequest::query()->count());
        $this->get(route('portal.changes.show', $request))
            ->assertSee('Ya hay una solicitud en revisión para este dato.');

        $this->post(route('portal.changes.cancel', $request))
            ->assertRedirect(route('portal.changes.show', $request));
        $this->assertSame('cancelled', $request->fresh()->status);
        $this->get(route('portal.changes.show', $request))
            ->assertSee('Cancelada')
            ->assertDontSee('>Cancelar solicitud<', false);
    }

    public function test_resolved_request_cannot_be_cancelled_and_sensitive_values_stay_masked(): void
    {
        $this->actingAs($this->owner)->withSession(['company_id' => $this->employee->company_id]);
        $this->post(route('portal.changes.review'), ['field' => 'phone', 'value' => '600111222']);
        $this->post(route('portal.changes.store'));
        $request = EmployeeChangeRequest::query()->first();
        $request->forceFill(['status' => 'approved', 'decided_at' => now()])->save();

        $this->post(route('portal.changes.cancel', $request))
            ->assertRedirect(route('portal.changes.show', $request));
        $this->assertSame('approved', $request->fresh()->status);
        $this->get(route('portal.changes.show', $request))
            ->assertSee('Aprobada')
            ->assertSee('ya está resuelta')
            ->assertDontSee('>Cancelar solicitud<', false);

        $this->post(route('portal.changes.review'), ['field' => 'dni', 'value' => 'X1234567L'])
            ->assertRedirect(route('portal.changes.confirm'));
        $this->get(route('portal.changes.confirm'))
            ->assertOk()
            ->assertSee('•••• 567L')
            ->assertDontSee('X1234567L')
            ->assertDontSee('12345678Z');
    }

    public function test_iban_address_empty_size_and_long_values(): void
    {
        $this->actingAs($this->owner)->withSession(['company_id' => $this->employee->company_id]);

        $this->from(route('portal.changes.create', 'iban'))
            ->post(route('portal.changes.review'), ['field' => 'iban', 'value' => 'ES00 0000'])
            ->assertRedirect(route('portal.changes.create', 'iban'))
            ->assertSessionHasErrors('value');
        $this->assertSame(0, EmployeeChangeRequest::query()->count());
        $this->assertNull($this->employee->fresh()->iban);

        $this->post(route('portal.changes.review'), [
            'field' => 'address',
            'street' => 'Calle Mayor 1',
            'postal_code' => '45001',
            'city' => 'Toledo',
        ])->assertRedirect(route('portal.changes.confirm'));
        $this->get(route('portal.changes.confirm'))->assertSee('Calle Mayor 1, 45001, Toledo');
        $this->post(route('portal.changes.store'));
        $this->assertNull($this->employee->fresh()->street);

        $this->post(route('portal.changes.review'), ['field' => 'shirt_size', 'value' => 'M']);
        $this->post(route('portal.changes.store'));
        $this->assertNull($this->employee->fresh()->shirt_size);

        $long = str_repeat('a', 40).'@example.test';
        $this->post(route('portal.changes.review'), ['field' => 'email', 'value' => $long])
            ->assertRedirect(route('portal.changes.confirm'));
        $this->get(route('portal.changes.confirm'))
            ->assertOk()
            ->assertSee($long);
        $this->assertSame('ana.lopez@example.test', $this->employee->fresh()->email);
    }

    public function test_requests_stay_inside_the_employee_and_company(): void
    {
        $this->actingAs($this->owner)->withSession(['company_id' => $this->employee->company_id]);
        $this->post(route('portal.changes.review'), ['field' => 'phone', 'value' => '600111222']);
        $this->post(route('portal.changes.store'));
        $request = EmployeeChangeRequest::query()->first();

        $this->flushSession();
        $this->actingAs($this->other)->withSession(['company_id' => $this->other->company_id]);
        $this->get(route('portal.changes.show', ['change' => $request->id, 'employee_id' => $this->employee->id]))
            ->assertNotFound();
        $this->get(route('portal.perfil.solicitudes', ['employee_id' => $this->employee->id]))
            ->assertOk()
            ->assertSee('Todavía no tienes solicitudes')
            ->assertDontSee('600111222');
        $this->post(route('portal.changes.cancel', $request))->assertNotFound();
        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame('611111111', Employee::withoutGlobalScopes()->where('user_id', $this->other->id)->value('phone'));
    }

    public function test_request_list_shows_compact_states_without_overflow(): void
    {
        $this->actingAs($this->owner)->withSession(['company_id' => $this->employee->company_id]);
        foreach (['approved' => 'email', 'rejected' => 'address', 'cancelled' => 'shirt_size'] as $status => $field) {
            EmployeeChangeRequest::query()->create([
                'company_id' => $this->employee->company_id,
                'employee_id' => $this->employee->id,
                'requested_by_user_id' => $this->owner->id,
                'field_key' => $field,
                'proposed_encrypted' => 'oculto',
                'key_version' => 1,
                'baseline_key_version' => 1,
                'baseline_hmac' => str_repeat('a', 64),
                'status' => $status,
            ]);
        }
        $this->post(route('portal.changes.review'), ['field' => 'phone', 'value' => '600111222']);
        $this->post(route('portal.changes.store'));

        $this->get(route('portal.perfil.solicitudes'))
            ->assertOk()
            ->assertSeeInOrder(['Teléfono', 'Pendiente'])
            ->assertSee('request-status is-pending', false)
            ->assertSee('request-status is-approved', false)
            ->assertSee('request-status is-rejected', false)
            ->assertSee('request-status is-cancelled', false)
            ->assertSee('Aprobada')
            ->assertSee('Rechazada')
            ->assertSee('Cancelada')
            ->assertDontSee('oculto');

        $css = file_get_contents(public_path('portal-assets/css/portal.css'));
        $this->assertStringContainsString('.requests .menu-copy strong', $css);
        $this->assertStringContainsString('overflow-wrap: anywhere', $css);
        $this->assertStringContainsString('width: max-content', $css);
        $this->assertStringContainsString('.request-status.is-pending { color: #92400e; background: #fef3c7; }', $css);
        $this->assertStringContainsString('.request-status.is-approved { color: #065f46; background: #d1fae5; }', $css);
        $this->assertStringContainsString('.request-status.is-rejected { color: #9f1239; background: #ffe4e6; }', $css);
        $this->assertStringContainsString('.request-status.is-cancelled { color: #3d4a54; background: #e6eaee; }', $css);
        $this->assertStringContainsString('html.dark .request-status.is-pending { color: #fde68a; background: #4a3412; }', $css);
        $this->assertStringContainsString('html.dark .request-status.is-approved { color: #a7f3d0; background: #14352c; }', $css);
        $this->assertStringContainsString('html.dark .request-status.is-rejected { color: #fecdd3; background: #4c1d24; }', $css);
        $this->assertStringContainsString('html.dark .request-status.is-cancelled { color: #d5dee4; background: #2c3942; }', $css);
        $this->assertStringContainsString('.review-entry', $css);
        $this->assertStringContainsString('html.dark .review-count', $css);
    }

    public function test_service_worker_does_not_cache_requests(): void
    {
        $worker = file_get_contents(public_path('portal-assets/sw.js'));
        $this->assertStringContainsString("const CACHE = 'fintrax-portal-shell-v29';", $worker);
        $this->assertStringContainsString('/mi/perfil/solicitudes', $worker);
        $this->assertStringContainsString('/mi/perfil/aprobaciones', $worker);
        $this->assertStringContainsString("method !== 'GET'", $worker);
    }

    private function user(int $company, Role $role, string $username, string $email): User
    {
        return User::query()->create([
            'company_id' => $company,
            'username' => $username,
            'name' => $username,
            'email' => $email,
            'password' => 'Una-clave-de-prueba',
            'role_id' => $role->id,
            'is_active' => true,
        ]);
    }

    private function schema(): void
    {
        Schema::dropAllTables();
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('key');
            $table->string('name');
            $table->integer('level')->default(0);
            $table->json('permissions')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('username');
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('activated_at')->nullable();
            $table->rememberToken();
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
            $table->string('position')->nullable();
            $table->decimal('hours', 8, 2)->nullable();
            $table->date('start_date')->nullable();
            $table->string('social_security')->nullable();
            $table->string('iban')->nullable();
            $table->decimal('gross_salary', 10, 2)->nullable();
            $table->string('shirt_size')->nullable();
            $table->string('blazer_size')->nullable();
            $table->string('pants_size')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('company_user', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
        });
        Schema::create('employee_store', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('store_id');
            $table->timestamps();
        });
        (include database_path('migrations/2026_12_01_150000_create_employee_change_requests_table.php'))->up();
        (include database_path('migrations/2026_12_01_180000_add_baseline_encrypted_to_employee_change_requests.php'))->up();
    }
}
