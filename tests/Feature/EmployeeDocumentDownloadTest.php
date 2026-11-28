<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\UsesPublishedSchema;
use Tests\TestCase;

class EmployeeDocumentDownloadTest extends TestCase
{
    use UsesPublishedSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPublishedSchema();
    }

    public function test_authorized_user_downloads_a_legacy_local_pdf_and_a_persistent_pdf(): void
    {
        [$company, $store, $employee] = $this->employeeInStore();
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
        [$company, $store, $employee] = $this->employeeInStore();
        $other = Store::create(['company_id' => $company->id, 'name' => 'Otra', 'slug' => 'docs-'.Str::random(4)]);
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

    /**
     * @return array{0: Company, 1: Store, 2: Employee}
     */
    private function employeeInStore(): array
    {
        $company = Company::create(['name' => 'Docs']);
        $store = Store::create(['company_id' => $company->id, 'name' => 'Centro', 'slug' => 'docs-'.Str::random(4)]);
        $employee = Employee::create([
            'company_id' => $company->id,
            'full_name' => 'Ana Docs',
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => now()->toDateString(),
        ]);
        $employee->stores()->attach($store->id);

        return [$company, $store, $employee];
    }

    /**
     * @param  array<string, bool>  $permissions
     */
    private function reader(int $companyId, int $storeId, array $permissions): User
    {
        $role = Role::create([
            'key' => 'reader_'.Str::random(4),
            'name' => 'Lectura',
            'level' => 40,
            'permissions' => $permissions,
        ]);

        return User::create([
            'company_id' => $companyId,
            'username' => 'reader_'.Str::random(6),
            'name' => 'Lectura',
            'email' => Str::random(8).'@test.local',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'store_id' => $storeId,
            'is_active' => true,
        ]);
    }
}
