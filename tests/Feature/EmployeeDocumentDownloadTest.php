<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class EmployeeDocumentDownloadTest extends TestCase
{
    use CreatesWorkforceSchema;

    public function test_authorized_user_downloads_a_legacy_local_pdf_and_a_persistent_pdf(): void
    {
        $this->bootSchema();
        $company = Company::create(['name' => 'Docs']);
        $store = Store::create(['company_id' => $company->id, 'name' => 'Centro', 'slug' => 'docs']);
        $employee = Employee::create([
            'company_id' => $company->id,
            'full_name' => 'Ana Docs',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $employee->stores()->attach($store->id);
        $reader = $this->reader($company->id, $store->id, ['hr.documents.view' => true]);

        Storage::fake('local');
        Storage::fake('cloud');
        config(['filesystems.private_documents_disk' => 'cloud']);
        Storage::disk('local')->put('employee_documents/'.$employee->id.'/viejo.pdf', '%PDF-1.4 viejo');
        $legacy = EmployeeDocument::create([
            'employee_id' => $employee->id,
            'title' => 'Contrato',
            'type' => 'contrato',
            'document_date' => now()->toDateString(),
            'file_path' => 'employee_documents/'.$employee->id.'/viejo.pdf',
        ]);

        $this->actingAs($reader)->withSession(['company_id' => $company->id])
            ->get(route('employees.documents.download', [$employee, $legacy]))
            ->assertOk()
            ->assertSee('%PDF-1.4 viejo', false);

        Storage::disk('cloud')->put('employee_documents/'.$employee->id.'/nuevo.pdf', '%PDF-1.4 nuevo');
        $fresh = EmployeeDocument::create([
            'employee_id' => $employee->id,
            'title' => 'Anexo',
            'type' => 'anexo',
            'document_date' => now()->toDateString(),
            'file_path' => 'employee_documents/'.$employee->id.'/nuevo.pdf',
        ]);

        $this->actingAs($reader)->withSession(['company_id' => $company->id])
            ->get(route('employees.documents.download', [$employee, $fresh]))
            ->assertOk()
            ->assertSee('%PDF-1.4 nuevo', false);
    }

    public function test_user_from_another_store_cannot_download_the_document(): void
    {
        $this->bootSchema();
        $company = Company::create(['name' => 'Docs']);
        $store = Store::create(['company_id' => $company->id, 'name' => 'Centro', 'slug' => 'docs-2']);
        $other = Store::create(['company_id' => $company->id, 'name' => 'Otra', 'slug' => 'docs-3']);
        $employee = Employee::create([
            'company_id' => $company->id,
            'full_name' => 'Ana Docs',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $employee->stores()->attach($store->id);
        Storage::fake('local');
        config(['filesystems.private_documents_disk' => 'local']);
        Storage::disk('local')->put('employee_documents/'.$employee->id.'/viejo.pdf', '%PDF-1.4');
        $document = EmployeeDocument::create([
            'employee_id' => $employee->id,
            'title' => 'Contrato',
            'type' => 'contrato',
            'document_date' => now()->toDateString(),
            'file_path' => 'employee_documents/'.$employee->id.'/viejo.pdf',
        ]);
        $stranger = $this->reader($company->id, $other->id, ['hr.documents.view' => true]);

        $this->actingAs($stranger)->withSession(['company_id' => $company->id])
            ->get(route('employees.documents.download', [$employee, $document]))
            ->assertForbidden();
    }

    private function bootSchema(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->createWorkforceSchema();
    }

    private function reader(int $companyId, int $storeId, array $permissions): User
    {
        $role = Role::create([
            'key' => 'reader_'.Str::random(4),
            'name' => 'Lectura',
            'level' => 40,
            'permissions' => $permissions,
        ]);

        $user = User::create([
            'company_id' => $companyId,
            'username' => 'u_'.Str::random(8),
            'name' => 'User',
            'email' => Str::random(8).'@test.local',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'store_id' => $storeId,
            'is_active' => true,
        ]);
        $user->stores()->attach($storeId);

        return $user;
    }
}
