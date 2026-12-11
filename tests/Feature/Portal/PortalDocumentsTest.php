<?php

namespace Tests\Feature\Portal;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Payroll;
use App\Models\Role;
use App\Models\User;
use App\Portal\PortalIdentity;
use App\Support\PrivateDocumentStorage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PortalDocumentsTest extends TestCase
{
    private Role $portalRole;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'filesystems.private_documents_disk' => 'private',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->schema();
        Storage::fake('local');
        Storage::fake('private');

        $this->portalRole = Role::create([
            'key' => 'portal_employee',
            'name' => 'Portal',
            'level' => 50,
            'permissions' => [],
        ]);
        $this->adminRole = Role::create([
            'key' => 'admin',
            'name' => 'Admin',
            'level' => 1,
            'permissions' => [],
        ]);
    }

    public function test_employee_sees_own_payrolls_grouped_by_year_and_month(): void
    {
        $company = $this->company('Todo Mundo');
        $user = $this->user('lisa', $this->portalRole, $company);
        $employee = $this->employee($company, $user, 'Lisa Zhu');
        $this->payroll($employee, 'Nomina marzo.pdf', 3, 2026, '%PDF-1.4 marzo');
        $this->payroll($employee, 'Nomina diciembre.pdf', 12, 2026, '%PDF-1.4 diciembre');
        $this->payroll($employee, 'Nomina enero.pdf', 1, 2025, '%PDF-1.4 enero');

        $this->enter($user, $employee)
            ->get(route('portal.perfil.documentos'))
            ->assertOk()
            ->assertSeeInOrder([
                'Nóminas',
                '2026',
                'Nomina diciembre.pdf',
                'Diciembre 2026',
                'Nomina marzo.pdf',
                'Marzo 2026',
                '2025',
                'Nomina enero.pdf',
                'Enero 2025',
            ])
            ->assertDontSee('Todavía no hay nóminas disponibles.')
            ->assertDontSee('payrolls/')
            ->assertDontSee('base64_content')
            ->assertDontSee('%PDF-1.4', false)
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_employee_sees_own_personal_documents(): void
    {
        $company = $this->company('Todo Mundo');
        $user = $this->user('lisa', $this->portalRole, $company);
        $employee = $this->employee($company, $user, 'Lisa Zhu');
        $this->document($employee, $user, 'DNI', 'NIE', '2026-03-11', '%PDF-1.4 nie');
        $this->document($employee, $user, 'contrato', 'Contrato inicial', '2024-02-01', '%PDF-1.4 contrato');

        $this->enter($user, $employee)
            ->get(route('portal.perfil.documentos'))
            ->assertOk()
            ->assertSee('Documentos personales')
            ->assertSeeInOrder([
                'NIE',
                'DNI',
                '11/03/2026',
                'Contrato inicial',
                'Contrato',
                '01/02/2024',
            ])
            ->assertDontSee('Todavía no hay documentos personales disponibles.')
            ->assertDontSee('employee_documents/');
    }

    public function test_employee_can_view_and_download_a_pdf(): void
    {
        $company = $this->company('Todo Mundo');
        $user = $this->user('lisa', $this->portalRole, $company);
        $employee = $this->employee($company, $user, 'Lisa Zhu');
        $payroll = $this->payroll($employee, "Nomina.pdf\r\nX-Injected: yes", 3, 2026, '%PDF-1.4 nomina');
        $document = $this->document($employee, $user, 'DNI', 'NIE', '2026-03-11', '%PDF-1.4 nie');
        $path = $payroll->file_path;

        $view = $this->enter($user, $employee)
            ->get(route('portal.perfil.nominas.ver', $payroll));
        $view->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Pragma', 'no-cache');
        $this->assertStringStartsWith('%PDF-1.4 nomina', $view->getContent());
        $this->assertStringContainsString('inline', (string) $view->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString("\n", (string) $view->headers->get('Content-Disposition'));
        $this->assertFalse($view->headers->has('X-Injected'));

        $download = $this->get(route('portal.perfil.nominas.descargar', $payroll));
        $download->assertOk();
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-1.4 nomina', $download->getContent());

        $personal = $this->get(route('portal.perfil.documentos.descargar', $document));
        $personal->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('%PDF-1.4 nie', $personal->getContent());
        $this->assertStringContainsString('attachment', (string) $personal->headers->get('Content-Disposition'));

        $this->assertSame($path, $payroll->fresh()->file_path);
        $this->assertNull($payroll->fresh()->base64_content);
        Storage::disk('private')->assertExists($path);
    }

    public function test_payroll_is_recovered_from_base64_when_the_file_is_missing(): void
    {
        $company = $this->company('Todo Mundo');
        $user = $this->user('lisa', $this->portalRole, $company);
        $employee = $this->employee($company, $user, 'Lisa Zhu');
        $encoded = base64_encode('%PDF-1.4 desde-base64');
        $payroll = Payroll::create([
            'employee_id' => $employee->id,
            'file_name' => 'Nomina antigua.pdf',
            'date' => '2025-06-01',
            'month' => 6,
            'year' => 2025,
            'file_path' => 'payrolls/'.$employee->id.'/ausente.pdf',
            'base64_content' => $encoded,
        ]);

        $this->enter($user, $employee)
            ->get(route('portal.perfil.documentos'))
            ->assertOk()
            ->assertSee('Nomina antigua.pdf')
            ->assertSee('Junio 2025');

        $download = $this->get(route('portal.perfil.nominas.descargar', $payroll));
        $download->assertOk();
        $this->assertStringStartsWith('%PDF-1.4 desde-base64', $download->getContent());

        $fresh = $payroll->fresh();
        $this->assertSame('payrolls/'.$employee->id.'/ausente.pdf', $fresh->file_path);
        $this->assertSame($encoded, $fresh->base64_content);
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_historical_local_payroll_remains_readable(): void
    {
        $company = $this->company('Todo Mundo');
        $user = $this->user('lisa', $this->portalRole, $company);
        $employee = $this->employee($company, $user, 'Lisa Zhu');
        $relative = 'payrolls/'.$employee->id.'/historica.pdf';
        Storage::disk('private')->put($relative, 'XXXX');
        Storage::disk('local')->put($relative, '%PDF-1.4 disco-local');
        $payroll = Payroll::create([
            'employee_id' => $employee->id,
            'file_name' => 'Nomina historica.pdf',
            'date' => '2024-04-01',
            'month' => 4,
            'year' => 2024,
            'file_path' => 'storage/app/'.$relative,
            'base64_content' => null,
        ]);

        $this->enter($user, $employee)
            ->get(route('portal.perfil.documentos'))
            ->assertOk()
            ->assertSee('Nomina historica.pdf')
            ->assertSee('Abril 2024');

        $download = $this->get(route('portal.perfil.nominas.ver', $payroll));
        $download->assertOk();
        $this->assertStringStartsWith('%PDF-1.4 disco-local', $download->getContent());
        $this->assertSame('XXXX', Storage::disk('private')->get($relative));
        $this->assertSame('%PDF-1.4 disco-local', Storage::disk('local')->get($relative));
        $this->assertSame('storage/app/'.$relative, $payroll->fresh()->file_path);
    }

    public function test_missing_files_are_hidden(): void
    {
        $company = $this->company('Todo Mundo');
        $user = $this->user('lisa', $this->portalRole, $company);
        $employee = $this->employee($company, $user, 'Lisa Zhu');
        $missingPayroll = Payroll::create([
            'employee_id' => $employee->id,
            'file_name' => 'Nomina perdida.pdf',
            'date' => '2024-01-01',
            'month' => 1,
            'year' => 2024,
            'file_path' => 'payrolls/'.$employee->id.'/no-existe.pdf',
            'base64_content' => 'no-es-un-pdf',
        ]);
        $broken = $this->payroll($employee, 'Nomina rota.pdf', 2, 2024, 'esto no es un pdf');
        $deleted = $this->payroll($employee, 'Nomina borrada.pdf', 3, 2024, '%PDF-1.4 borrada');
        $deletedPath = $deleted->file_path;
        $deleted->delete();
        $missingDocument = EmployeeDocument::create([
            'employee_id' => $employee->id,
            'type' => 'otros',
            'title' => 'Anexo perdido',
            'document_date' => '2024-01-02',
            'file_path' => 'employee_documents/'.$employee->id.'/no-existe.pdf',
            'uploaded_by' => $user->id,
        ]);

        $this->enter($user, $employee)
            ->get(route('portal.perfil.documentos'))
            ->assertOk()
            ->assertSee('Todavía no hay nóminas disponibles.')
            ->assertSee('Todavía no hay documentos personales disponibles.')
            ->assertDontSee('Nomina perdida.pdf')
            ->assertDontSee('Nomina rota.pdf')
            ->assertDontSee('Nomina borrada.pdf')
            ->assertDontSee('Anexo perdido');

        $this->get(route('portal.perfil.nominas.ver', $missingPayroll))->assertNotFound();
        $this->get(route('portal.perfil.nominas.descargar', $broken))->assertNotFound();
        $this->get(route('portal.perfil.nominas.descargar', $deleted))->assertNotFound();
        $this->get(route('portal.perfil.documentos.ver', $missingDocument))->assertNotFound();

        $this->assertNotNull(Payroll::withTrashed()->find($deleted->id));
        $this->assertSame(3, Payroll::withTrashed()->count());
        $this->assertSame(1, EmployeeDocument::count());
        Storage::disk('private')->assertExists($deletedPath);
        Storage::disk('private')->assertExists($broken->file_path);
    }

    public function test_other_employee_documents_are_not_accessible(): void
    {
        $company = $this->company('Todo Mundo');
        $user = $this->user('lisa', $this->portalRole, $company);
        $employee = $this->employee($company, $user, 'Lisa Zhu');
        $otherUser = $this->user('nora', $this->portalRole, $company);
        $other = $this->employee($company, $otherUser, 'Nora Kyoto');
        $foreignPayroll = $this->payroll($other, 'Nomina ajena.pdf', 5, 2026, '%PDF-1.4 ajena');
        $foreignDocument = $this->document($other, $otherUser, 'contrato', 'Contrato ajeno', '2026-05-01', '%PDF-1.4 contrato-ajeno');
        $stolen = Payroll::create([
            'employee_id' => $employee->id,
            'file_name' => 'Nomina con ruta ajena.pdf',
            'date' => '2026-05-01',
            'month' => 5,
            'year' => 2026,
            'file_path' => $foreignPayroll->file_path,
            'base64_content' => null,
        ]);

        $this->get(route('portal.perfil.documentos'))->assertRedirect(route('portal.login'));

        $this->enter($user, $employee)
            ->get(route('portal.perfil.documentos', [
                'employee_id' => $other->id,
                'company_id' => $company->id,
            ]))
            ->assertOk()
            ->assertSee('Todavía no hay nóminas disponibles.')
            ->assertDontSee('Nomina ajena.pdf')
            ->assertDontSee('Contrato ajeno')
            ->assertDontSee('Nomina con ruta ajena.pdf')
            ->assertDontSee('Nora Kyoto');

        $this->get(route('portal.perfil.nominas.ver', $foreignPayroll))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4 ajena', false);
        $this->get(route('portal.perfil.nominas.descargar', $stolen))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4 ajena', false);
        $this->get(route('portal.perfil.documentos.descargar', $foreignDocument))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4 contrato-ajeno', false);

        $this->assertSame($foreignPayroll->file_path, $stolen->fresh()->file_path);
        Storage::disk('private')->assertExists($foreignPayroll->file_path);
    }

    public function test_other_company_documents_are_not_accessible(): void
    {
        $company = $this->company('Todo Mundo');
        $otherCompany = $this->company('Kyoto');
        $user = $this->user('lisa', $this->portalRole, $company);
        $employee = $this->employee($company, $user, 'Lisa Zhu');
        $this->payroll($employee, 'Nomina propia.pdf', 3, 2026, '%PDF-1.4 propia');
        $foreignUser = $this->user('nora', $this->portalRole, $otherCompany);
        $foreign = $this->employee($otherCompany, $foreignUser, 'Nora Kyoto');
        $foreignPayroll = $this->payroll($foreign, 'Nomina kyoto.pdf', 3, 2026, '%PDF-1.4 kyoto');
        $foreignDocument = $this->document($foreign, $foreignUser, 'DNI', 'NIE Kyoto', '2026-03-11', '%PDF-1.4 nie-kyoto');

        $this->enter($user, $employee)
            ->get(route('portal.perfil.documentos', [
                'employee_id' => $foreign->id,
                'company_id' => $otherCompany->id,
            ]))
            ->assertOk()
            ->assertSee('Nomina propia.pdf')
            ->assertDontSee('Nomina kyoto.pdf')
            ->assertDontSee('NIE Kyoto');

        $this->get(route('portal.perfil.nominas.descargar', $foreignPayroll))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4 kyoto', false);
        $this->get(route('portal.perfil.documentos.ver', $foreignDocument))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4 nie-kyoto', false);
    }

    public function test_switching_company_changes_the_visible_documents(): void
    {
        $firstCompany = $this->company('Todo Mundo');
        $secondCompany = $this->company('Kyoto');
        $user = $this->user('lisa', $this->portalRole, null);
        $first = $this->employee($firstCompany, $user, 'Lisa Zhu');
        $second = $this->employee($secondCompany, $user, 'Lisa Zhu');
        $firstPayroll = $this->payroll($first, 'Nomina Alfa.pdf', 3, 2026, '%PDF-1.4 alfa');
        $secondPayroll = $this->payroll($second, 'Nomina Beta.pdf', 8, 2026, '%PDF-1.4 beta');
        $this->document($first, $user, 'DNI', 'NIE Alfa', '2026-03-11', '%PDF-1.4 nie-alfa');
        $this->document($second, $user, 'contrato', 'Contrato Beta', '2026-08-01', '%PDF-1.4 contrato-beta');

        $this->actingAs($user)
            ->post(route('portal.company.store'), ['company_id' => $firstCompany->id])
            ->assertRedirect();

        $this->get(route('portal.perfil.documentos', [
            'employee_id' => $second->id,
            'company_id' => $secondCompany->id,
        ]))
            ->assertOk()
            ->assertSee('Nomina Alfa.pdf')
            ->assertSee('NIE Alfa')
            ->assertDontSee('Nomina Beta.pdf')
            ->assertDontSee('Contrato Beta');

        $this->get(route('portal.perfil.nominas.ver', $secondPayroll))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4 beta', false);

        $this->post(route('portal.company.store'), ['company_id' => $secondCompany->id])
            ->assertRedirect();

        $this->get(route('portal.perfil.documentos'))
            ->assertOk()
            ->assertSee('Nomina Beta.pdf')
            ->assertSee('Contrato Beta')
            ->assertDontSee('Nomina Alfa.pdf')
            ->assertDontSee('NIE Alfa');

        $this->get(route('portal.perfil.nominas.descargar', $firstPayroll))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4 alfa', false);
        $this->assertSame($second->id, (int) session(PortalIdentity::SESSION_EMPLOYEE));
    }

    public function test_admin_on_the_portal_only_sees_their_own_documents(): void
    {
        $company = $this->company('Todo Mundo');
        $admin = $this->user('admin', $this->adminRole, $company);
        $own = $this->employee($company, $admin, 'Lisa Zhu');
        $other = $this->employee($company, null, 'Nora Kyoto');
        $this->payroll($own, 'Nomina propia.pdf', 3, 2026, '%PDF-1.4 propia');
        $otherPayroll = $this->payroll($other, 'Nomina ajena.pdf', 3, 2026, '%PDF-1.4 ajena');
        $otherDocument = $this->document($other, $admin, 'contrato', 'Contrato ajeno', '2026-03-01', '%PDF-1.4 contrato-ajeno');

        $this->enter($admin, $own)
            ->get(route('portal.perfil.documentos', ['employee_id' => $other->id]))
            ->assertOk()
            ->assertSee('Nomina propia.pdf')
            ->assertDontSee('Nomina ajena.pdf')
            ->assertDontSee('Contrato ajeno');

        $this->get(route('portal.perfil.nominas.ver', $otherPayroll))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4 ajena', false);
        $this->get(route('portal.perfil.documentos.descargar', $otherDocument))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4 contrato-ajeno', false);
    }

    public function test_backoffice_download_routes_stay_available_to_admins_and_closed_to_the_portal(): void
    {
        $company = $this->company('Todo Mundo');
        $admin = $this->user('admin', $this->adminRole, $company);
        $portal = $this->user('lisa', $this->portalRole, $company);
        $employee = $this->employee($company, $portal, 'Lisa Zhu');
        $admin->forceFill(['company_id' => $company->id])->save();
        $payroll = $this->payroll($employee, 'Nomina.pdf', 3, 2026, '%PDF-1.4 nomina');
        $document = $this->document($employee, $admin, 'DNI', 'NIE', '2026-03-11', '%PDF-1.4 nie');

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->get(route('payrolls.view', $payroll))
            ->assertOk()
            ->assertSee('%PDF-1.4 nomina', false);

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->get(route('employees.documents.download', [$employee, $document]))
            ->assertOk()
            ->assertSee('%PDF-1.4 nie', false);

        $this->enter($portal, $employee)
            ->get(route('payrolls.view', $payroll))
            ->assertForbidden()
            ->assertDontSee('%PDF-1.4 nomina', false);

        $this->get(route('employees.documents.download', [$employee, $document]))
            ->assertForbidden()
            ->assertDontSee('%PDF-1.4 nie', false);

        $this->assertSame(1, Payroll::count());
        $this->assertSame(1, EmployeeDocument::count());
    }

    private function enter(User $user, Employee $employee): self
    {
        return $this->actingAs($user)->withSession([
            PortalIdentity::SESSION_EMPLOYEE => $employee->id,
            'company_id' => $employee->company_id,
        ]);
    }

    private function company(string $name): Company
    {
        return Company::create(['name' => $name]);
    }

    private function user(string $username, Role $role, ?Company $company): User
    {
        return User::create([
            'company_id' => $company?->id,
            'username' => $username,
            'name' => $username,
            'email' => $username.'@ejemplo.test',
            'password' => 'clave-segura-1',
            'role_id' => $role->id,
            'is_active' => true,
            'must_change_password' => false,
            'activated_at' => now(),
        ]);
    }

    private function employee(Company $company, ?User $user, string $name): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'full_name' => $name,
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => '2024-01-01',
            'user_id' => $user?->id,
        ]);
    }

    private function payroll(Employee $employee, string $name, int $month, int $year, string $bytes): Payroll
    {
        return Payroll::create([
            'employee_id' => $employee->id,
            'file_name' => $name,
            'date' => sprintf('%04d-%02d-01', $year, $month),
            'month' => $month,
            'year' => $year,
            'file_path' => PrivateDocumentStorage::storeContents('payrolls/'.$employee->id, $bytes, 'pdf'),
            'base64_content' => null,
        ]);
    }

    private function document(Employee $employee, User $user, string $type, string $title, string $date, string $bytes): EmployeeDocument
    {
        return EmployeeDocument::create([
            'employee_id' => $employee->id,
            'type' => $type,
            'title' => $title,
            'document_date' => $date,
            'file_path' => PrivateDocumentStorage::storeContents('employee_documents/'.$employee->id, $bytes, 'pdf'),
            'uploaded_by' => $user->id,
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
            $table->timestamp('activated_at')->nullable();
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
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('employee_store', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('store_id');
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('full_name');
            $table->string('position')->nullable();
            $table->decimal('hours', 8, 2)->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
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
            $table->string('matched_by')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedBigInteger('sent_by')->nullable();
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
