<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Invoice;
use App\Models\Payroll;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Support\PrivateDocumentStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\UsesPublishedSchema;
use Tests\TestCase;

class PrivateDocumentFlowTest extends TestCase
{
    use UsesPublishedSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPublishedSchema();
        Storage::fake('local');
        Storage::fake('private');
        config(['filesystems.private_documents_disk' => 'private']);
    }

    public function test_published_schema_keeps_document_columns_and_has_no_workforce_tables(): void
    {
        $this->assertTrue(Schema::hasColumns('payrolls', [
            'file_path', 'file_name', 'base64_content', 'month', 'year', 'matched_by', 'sent_at', 'sent_by', 'employee_id',
        ]));
        $this->assertTrue(Schema::hasColumns('employee_documents', [
            'file_path', 'title', 'uploaded_by', 'employee_id',
        ]));
        $this->assertTrue(Schema::hasColumns('invoices', [
            'file_path', 'company_id', 'invoice_number', 'supplier_name',
        ]));
        $this->assertFalse(Schema::hasTable('workforce_hour_settlements'));
        $this->assertFalse(Schema::hasColumn('employees', 'additional_hour_rate'));
        $this->assertFalse(Schema::hasTable('orders') && Schema::hasColumn('orders', 'file_path'));
    }

    public function test_payroll_upload_keeps_base64_empty_and_does_not_rewrite_the_path(): void
    {
        [$company, $admin, $employee] = $this->companyWithAdmin();
        Storage::disk('local')->put('temp_payrolls/lote/0.pdf', '%PDF-1.4 nomina-nueva');

        $this->actingAs($admin)->withSession([
            'company_id' => $company->id,
            'pending_payroll_uploads' => [[
                'temp_path' => 'temp_payrolls/lote/0.pdf',
                'employee_id' => $employee->id,
                'file_name' => 'Nomina Ana.pdf',
                'original_base' => 'Nomina',
                'month' => 11,
                'year' => 2026,
                'date' => '2026-11-01',
            ]],
        ])->post(route('payroll.send-bulk'), [
            'subject' => 'Nómina',
            'body' => 'Adjuntamos la nómina.',
            'ids' => [],
        ])->assertRedirect();

        $payroll = Payroll::firstOrFail();
        $this->assertSame('Nomina Ana.pdf', $payroll->file_name);
        $this->assertNull($payroll->base64_content);
        $this->assertStringStartsWith('payrolls/'.$employee->id.'/', $payroll->file_path);
        $this->assertStringNotContainsString('Nomina', $payroll->file_path);
        Storage::disk('private')->assertExists($payroll->file_path);
        Storage::disk('local')->assertMissing($payroll->file_path);
        $this->assertSame('%PDF-1.4 nomina-nueva', Storage::disk('private')->get($payroll->file_path));

        $pathBeforeView = $payroll->file_path;
        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->get(route('payrolls.view', $payroll))
            ->assertOk()
            ->assertSee('%PDF-1.4 nomina-nueva', false);

        $this->assertSame($pathBeforeView, $payroll->fresh()->file_path);
        $this->assertNull($payroll->fresh()->base64_content);
    }

    public function test_employee_document_upload_replace_and_delete_keep_shared_files(): void
    {
        [$company, $admin, $employee] = $this->companyWithAdmin();
        $original = UploadedFile::fake()->createWithContent('../../../secreto.pdf', '%PDF-1.4 contrato');

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->post(route('employees.documents.store', $employee), [
                'type' => 'contrato',
                'title' => 'Contrato',
                'document_date' => '2026-11-01',
                'file' => $original,
            ])->assertRedirect();

        $document = EmployeeDocument::firstOrFail();
        $originalPath = $document->file_path;
        $this->assertStringStartsWith('employee_documents/'.$employee->id.'/', $originalPath);
        $this->assertStringNotContainsString('secreto', $originalPath);
        $this->assertStringNotContainsString('..', $originalPath);
        Storage::disk('private')->assertExists($originalPath);
        Storage::disk('local')->assertMissing($originalPath);

        $shared = EmployeeDocument::create([
            'employee_id' => $employee->id,
            'title' => 'Copia',
            'type' => 'anexo',
            'document_date' => '2026-11-02',
            'file_path' => $originalPath,
        ]);

        $replacement = UploadedFile::fake()->createWithContent('otro.pdf', '%PDF-1.4 nuevo');
        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->put(route('employees.documents.update', [$employee, $document]), [
                'type' => 'contrato',
                'title' => 'Contrato nuevo',
                'document_date' => '2026-11-03',
                'file' => $replacement,
            ])->assertRedirect();

        $document->refresh();
        $this->assertNotSame($originalPath, $document->file_path);
        $this->assertSame('%PDF-1.4 nuevo', Storage::disk('private')->get($document->file_path));
        Storage::disk('private')->assertExists($originalPath);

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->delete(route('employees.documents.destroy', [$employee, $shared]))
            ->assertRedirect();

        Storage::disk('private')->assertMissing($originalPath);
        Storage::disk('private')->assertExists($document->file_path);
        $this->assertSame(1, EmployeeDocument::count());
    }

    public function test_invoice_upload_download_and_order_link_use_the_private_disk(): void
    {
        [$company, $admin] = $this->companyWithAdmin();
        $file = UploadedFile::fake()->createWithContent('factura-proveedor.pdf', '%PDF-1.4 factura');

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->post(route('invoices.store'), [
                'date' => '2026-11-20',
                'supplier_name' => 'Proveedor',
                'total_amount' => '12.50',
                'status' => 'pendiente',
                'file' => $file,
            ])->assertRedirect();

        $invoice = Invoice::firstOrFail();
        $this->assertMatchesRegularExpression('#^invoices/2026/[0-9]{14}_[a-f0-9]+\.pdf$#', $invoice->file_path);
        Storage::disk('private')->assertExists($invoice->file_path);
        Storage::disk('local')->assertMissing($invoice->file_path);

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->get(route('invoices.download', $invoice))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertSee('%PDF-1.4 factura', false);

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->get(route('invoices.serve', $invoice))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', 'inline; filename="factura.pdf"')
            ->assertHeader('x-frame-options', 'SAMEORIGIN')
            ->assertHeader('content-security-policy', "frame-ancestors 'self'")
            ->assertHeader('x-content-type-options', 'nosniff')
            ->assertSee('%PDF-1.4 factura', false);

        $orderBlade = file_get_contents(resource_path('views/orders/show.blade.php'));
        $cellBlade = file_get_contents(resource_path('views/partials/orders/supplier-orders-cell.blade.php'));
        $this->assertStringNotContainsString("disk('local')", $orderBlade);
        $this->assertStringNotContainsString("disk('local')", $cellBlade);
        $this->assertStringContainsString('invoices.serve', $orderBlade);
    }

    public function test_invoice_preview_stays_on_the_current_host_and_serves_the_pdf_inline(): void
    {
        [$company, $admin] = $this->companyWithAdmin();
        $path = PrivateDocumentStorage::storeContents('invoices/2026', '%PDF-1.4 previa', 'pdf');
        $invoice = Invoice::create([
            'company_id' => $company->id,
            'date' => '2026-11-01',
            'invoice_number' => 'F-2',
            'supplier_name' => 'Proveedor',
            'total_amount' => 10,
            'status' => 'pendiente',
            'file_path' => $path,
            'created_by' => $admin->id,
        ]);

        $this->get(route('invoices.serve', $invoice))->assertRedirect(route('login'));

        $serve = $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->get(route('invoices.serve', $invoice));
        $serve->assertOk();
        $this->assertFalse($serve->isRedirection());
        $serve->assertHeader('content-type', 'application/pdf');
        $serve->assertHeader('content-disposition', 'inline; filename="factura.pdf"');
        $serve->assertHeader('x-frame-options', 'SAMEORIGIN');
        $serve->assertHeader('content-security-policy', "frame-ancestors 'self'");
        $serve->assertSee('%PDF-1.4 previa', false);

        $download = $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->get(route('invoices.download', $invoice));
        $download->assertOk();
        $download->assertHeader('content-disposition', 'attachment; filename="factura.pdf"');
        $download->assertHeaderMissing('content-security-policy');
        $download->assertHeaderMissing('x-frame-options');

        $page = $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->get('http://www.fintrax.es/invoices/'.$invoice->id);
        $page->assertOk();
        $page->assertSee('data-invoice-serve="/invoices/'.$invoice->id.'/serve"', false);
        $page->assertSee('data-invoice-download="/invoices/'.$invoice->id.'/download"', false);
        $page->assertSee('function invoiceSameOriginUrl', false);
        $page->assertDontSee('www.fintrax.es/invoices/'.$invoice->id.'/serve', false);
        $page->assertDontSee('https://fintrax.es/invoices/'.$invoice->id.'/serve', false);

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->get('http://fintrax.es/invoices/'.$invoice->id.'/preview')
            ->assertOk()
            ->assertSee('src="/invoices/'.$invoice->id.'/serve"', false)
            ->assertDontSee('www.fintrax.es', false);
    }

    public function test_replacing_an_invoice_keeps_the_previous_file_when_another_record_uses_it(): void
    {
        [$company, $admin] = $this->companyWithAdmin();
        session(['company_id' => $company->id]);
        $path = PrivateDocumentStorage::storeContents('invoices/2026', '%PDF-1.4 compartida', 'pdf');
        $first = Invoice::create([
            'company_id' => $company->id,
            'date' => '2026-11-01',
            'supplier_name' => 'Uno',
            'total_amount' => 10,
            'status' => 'pendiente',
            'file_path' => $path,
            'created_by' => $admin->id,
        ]);
        $second = Invoice::create([
            'company_id' => $company->id,
            'date' => '2026-11-02',
            'supplier_name' => 'Dos',
            'total_amount' => 20,
            'status' => 'pendiente',
            'file_path' => $path,
            'created_by' => $admin->id,
        ]);

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->put(route('invoices.update', $first), [
                'date' => '2026-11-01',
                'supplier_name' => 'Uno',
                'total_amount' => 10,
                'status' => 'pendiente',
                'file' => UploadedFile::fake()->createWithContent('nueva.pdf', '%PDF-1.4 sustituida'),
            ])->assertRedirect();

        $first->refresh();
        $second->refresh();
        $this->assertNotSame($path, $first->file_path);
        $this->assertSame($path, $second->file_path);
        $this->assertSame('%PDF-1.4 compartida', Storage::disk('private')->get($path));
        $this->assertSame('%PDF-1.4 sustituida', Storage::disk('private')->get($first->file_path));
        Storage::disk('local')->assertMissing($first->file_path);
    }

    public function test_removing_an_invoice_file_clears_the_path_and_keeps_a_shared_object(): void
    {
        [$company, $admin] = $this->companyWithAdmin();
        $path = PrivateDocumentStorage::storeContents('invoices/2026', '%PDF-1.4 compartida', 'pdf');
        $first = Invoice::create([
            'company_id' => $company->id,
            'date' => '2026-11-01',
            'supplier_name' => 'Uno',
            'total_amount' => 10,
            'status' => 'pendiente',
            'file_path' => $path,
            'created_by' => $admin->id,
        ]);
        $second = Invoice::create([
            'company_id' => $company->id,
            'date' => '2026-11-02',
            'supplier_name' => 'Dos',
            'total_amount' => 20,
            'status' => 'pendiente',
            'file_path' => $path,
            'created_by' => $admin->id,
        ]);

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->get(route('invoices.edit', $first))
            ->assertOk()
            ->assertSee('Eliminar documento', false)
            ->assertSee('name="remove_file"', false);

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->put(route('invoices.update', $first), [
                'date' => '2026-11-01',
                'supplier_name' => 'Uno',
                'total_amount' => 10,
                'status' => 'pendiente',
                'remove_file' => '1',
            ])->assertRedirect();

        $first->refresh();
        $second->refresh();
        $this->assertNull($first->file_path);
        $this->assertSame($path, $second->file_path);
        Storage::disk('private')->assertExists($path);

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->put(route('invoices.update', $second), [
                'date' => '2026-11-02',
                'supplier_name' => 'Dos',
                'total_amount' => 20,
                'status' => 'pendiente',
                'remove_file' => '1',
            ])->assertRedirect();

        $this->assertNull($second->fresh()->file_path);
        Storage::disk('private')->assertMissing($path);
    }

    public function test_failed_invoice_upload_does_not_create_a_row_or_write_the_local_disk(): void
    {
        [$company, $admin] = $this->companyWithAdmin();
        $this->app['env'] = 'production';
        config([
            'filesystems.private_documents_disk' => 'local',
            'filesystems.disks.private.driver' => 'local',
        ]);

        $this->actingAs($admin)->withSession(['company_id' => $company->id, '_token' => 'test-token'])
            ->from(route('invoices.create'))
            ->post(route('invoices.store'), [
                '_token' => 'test-token',
                'date' => '2026-11-20',
                'supplier_name' => 'Proveedor',
                'total_amount' => '12.50',
                'status' => 'pendiente',
                'file' => UploadedFile::fake()->createWithContent('factura.pdf', '%PDF-1.4'),
            ])->assertRedirect(route('invoices.create'))
            ->assertSessionHas('error');

        $this->assertSame(0, Invoice::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_another_company_cannot_download_an_invoice_or_a_payroll(): void
    {
        [$company, $admin, $employee] = $this->companyWithAdmin();
        $other = Company::create(['name' => 'Otra']);
        $otherAdmin = $this->admin($other->id);
        $otherReader = User::create([
            'company_id' => $other->id,
            'username' => 'reader_'.Str::random(6),
            'name' => 'Lectura',
            'email' => Str::random(8).'@test.local',
            'password' => Hash::make('password'),
            'role_id' => Role::create([
                'key' => 'reader_'.Str::random(4),
                'name' => 'Lectura',
                'level' => 40,
                'permissions' => ['hr.payroll.view' => true, 'invoices.main.view' => true],
            ])->id,
            'is_active' => true,
        ]);
        $path = PrivateDocumentStorage::storeContents('invoices/2026', '%PDF-1.4 ajena', 'pdf');
        $invoice = Invoice::create([
            'company_id' => $company->id,
            'date' => '2026-11-01',
            'supplier_name' => 'Uno',
            'total_amount' => 10,
            'status' => 'pendiente',
            'file_path' => $path,
            'created_by' => $admin->id,
        ]);
        $payroll = Payroll::create([
            'employee_id' => $employee->id,
            'file_name' => 'Nomina.pdf',
            'date' => '2026-11-01',
            'month' => 11,
            'year' => 2026,
            'file_path' => PrivateDocumentStorage::storeContents('payrolls/'.$employee->id, '%PDF-1.4 propia', 'pdf'),
            'base64_content' => null,
        ]);

        $this->actingAs($otherAdmin)->withSession(['company_id' => $other->id])
            ->get(route('invoices.download', $invoice))
            ->assertNotFound();

        $this->actingAs($otherAdmin)->withSession(['company_id' => $other->id])
            ->get(route('invoices.serve', $invoice))
            ->assertNotFound();

        $this->actingAs($otherAdmin)->withSession(['company_id' => $other->id])
            ->get(route('invoices.preview', $invoice))
            ->assertNotFound();

        $this->actingAs($otherReader)->withSession(['company_id' => $other->id])
            ->get(route('payrolls.view', $payroll))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4', false);

        $this->actingAs($otherAdmin)->withSession(['company_id' => $other->id])
            ->get(route('payrolls.view', $payroll))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4', false);

        $this->actingAs($otherAdmin)->withSession(['company_id' => $other->id])
            ->get(route('payrolls.view', 999999))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4', false);

        $document = EmployeeDocument::create([
            'employee_id' => $employee->id,
            'type' => 'contrato',
            'title' => 'Contrato',
            'document_date' => '2026-11-01',
            'file_path' => PrivateDocumentStorage::storeContents('employee_documents/'.$employee->id, '%PDF-1.4 contrato', 'pdf'),
            'uploaded_by' => $admin->id,
        ]);
        $this->actingAs($otherAdmin)->withSession(['company_id' => $other->id])
            ->get(route('employees.documents.download', [$employee, $document]))
            ->assertNotFound()
            ->assertDontSee('%PDF-1.4', false);

        $this->actingAs($admin)->withSession(['company_id' => $company->id])
            ->get(route('payrolls.view', $payroll))
            ->assertOk()
            ->assertSee('%PDF-1.4 propia', false);

        $super = User::create([
            'username' => 'super_'.Str::random(6),
            'name' => 'Super',
            'email' => Str::random(8).'@test.local',
            'password' => Hash::make('password'),
            'role_id' => Role::query()->firstOrCreate(
                ['key' => 'super_admin'],
                ['name' => 'Super', 'level' => 0, 'permissions' => []]
            )->id,
            'is_active' => true,
        ]);
        $this->actingAs($super)->withSession(['company_id' => $other->id])
            ->get(route('payrolls.view', $payroll))
            ->assertOk()
            ->assertSee('%PDF-1.4 propia', false);

        $this->assertSame($path, $invoice->fresh()->file_path);
    }

    public function test_shared_account_sees_payrolls_and_documents_only_of_the_selected_company(): void
    {
        [$companyA, $admin, $fileA] = $this->companyWithAdmin();
        $companyB = Company::create(['name' => 'Segunda']);
        $storeB = Store::create(['company_id' => $companyB->id, 'name' => 'Norte', 'slug' => 'docs-b-'.Str::random(4)]);
        $role = Role::query()->where('key', 'admin')->firstOrFail();
        foreach ([$companyA, $companyB] as $company) {
            \Illuminate\Support\Facades\DB::table('company_user')->insert([
                'user_id' => $admin->id,
                'company_id' => $company->id,
                'role_id' => $role->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $fileA->forceFill(['user_id' => $admin->id])->save();
        $fileB = Employee::withoutGlobalScopes()->create([
            'company_id' => $companyB->id,
            'full_name' => 'Ana Segunda',
            'position' => 'Encargada',
            'hours' => 20,
            'start_date' => '2026-01-01',
            'user_id' => $admin->id,
        ]);
        $fileB->stores()->attach($storeB->id);

        $payrollA = Payroll::create([
            'employee_id' => $fileA->id,
            'file_name' => 'A.pdf',
            'date' => '2026-11-01',
            'file_path' => PrivateDocumentStorage::storeContents('payrolls/'.$fileA->id, '%PDF-1.4 nomina-a', 'pdf'),
        ]);
        $payrollB = Payroll::create([
            'employee_id' => $fileB->id,
            'file_name' => 'B.pdf',
            'date' => '2026-11-01',
            'file_path' => PrivateDocumentStorage::storeContents('payrolls/'.$fileB->id, '%PDF-1.4 nomina-b', 'pdf'),
        ]);
        $documentB = EmployeeDocument::create([
            'employee_id' => $fileB->id,
            'type' => 'contrato',
            'title' => 'Contrato B',
            'document_date' => '2026-11-01',
            'file_path' => PrivateDocumentStorage::storeContents('employee_documents/'.$fileB->id, '%PDF-1.4 contrato-b', 'pdf'),
            'uploaded_by' => $admin->id,
        ]);

        $inA = fn () => $this->actingAs($admin)->withSession(['company_id' => $companyA->id]);
        $inB = fn () => $this->actingAs($admin)->withSession(['company_id' => $companyB->id]);

        $inA()->get(route('payrolls.view', $payrollA))->assertOk()->assertSee('%PDF-1.4 nomina-a', false);
        $inA()->get(route('payrolls.view', $payrollB))->assertNotFound()->assertDontSee('%PDF-1.4', false);
        $inA()->get(route('employees.documents.download', [$fileB, $documentB]))->assertNotFound()->assertDontSee('%PDF-1.4', false);

        $inB()->get(route('payrolls.view', $payrollB))->assertOk()->assertSee('%PDF-1.4 nomina-b', false);
        $inB()->get(route('payrolls.view', $payrollA))->assertNotFound()->assertDontSee('%PDF-1.4', false);
        $inB()->get(route('employees.documents.download', [$fileB, $documentB]))->assertOk()->assertSee('%PDF-1.4 contrato-b', false);

        $this->assertSame($fileA->id, $admin->fresh()->employeeForCompany($companyA->id)?->id);
        $this->assertSame($fileB->id, $admin->fresh()->employeeForCompany($companyB->id)?->id);
        $this->assertSame($admin->id, (int) $fileA->fresh()->user_id);
        $this->assertSame($admin->id, (int) $fileB->fresh()->user_id);
    }

    public function test_orphan_upload_is_removed_when_no_record_points_to_it(): void
    {
        $kept = PrivateDocumentStorage::storeContents('invoices/2026', '%PDF-1.4 queda', 'pdf');
        $orphan = PrivateDocumentStorage::storeContents('invoices/2026', '%PDF-1.4 huerfano', 'pdf');

        PrivateDocumentStorage::deleteIfUnreferenced($orphan);

        Storage::disk('private')->assertExists($kept);
        Storage::disk('private')->assertMissing($orphan);
    }

    /**
     * @return array{0: Company, 1: User, 2: Employee}
     */
    private function companyWithAdmin(): array
    {
        $company = Company::create(['name' => 'Documentos']);
        $store = Store::create(['company_id' => $company->id, 'name' => 'Centro', 'slug' => 'docs-'.Str::random(4)]);
        $admin = $this->admin($company->id, $store->id);
        $employee = Employee::create([
            'company_id' => $company->id,
            'full_name' => 'Ana Docs',
            'position' => 'Dependienta',
            'hours' => 40,
            'start_date' => '2026-01-01',
        ]);
        $employee->stores()->attach($store->id);

        return [$company, $admin, $employee];
    }

    private function admin(int $companyId, ?int $storeId = null): User
    {
        $role = Role::query()->firstOrCreate(
            ['key' => 'admin'],
            ['name' => 'Admin', 'level' => 90, 'permissions' => []]
        );

        return User::create([
            'company_id' => $companyId,
            'username' => 'admin_'.Str::random(6),
            'name' => 'Admin',
            'email' => Str::random(8).'@test.local',
            'password' => Hash::make('password'),
            'role_id' => $role->id,
            'store_id' => $storeId,
            'is_active' => true,
        ]);
    }
}
