<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Support\PrivateDocumentStorage;
use App\Support\PrivateDocumentStorageException;
use Illuminate\Support\Facades\DB;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Workforce\CreatesWorkforceSchema;

class PrivateDocumentStorageTest extends TestCase
{
    public function test_legacy_local_pdf_is_readable_when_persistent_disk_is_different(): void
    {
        Storage::fake('local');
        Storage::fake('cloud');
        config(['filesystems.private_documents_disk' => 'cloud']);
        Storage::disk('local')->put('payrolls/4/nomina.pdf', '%PDF-1.4 legado');

        $this->assertSame('%PDF-1.4 legado', PrivateDocumentStorage::get('payrolls/4/nomina.pdf'));
        $this->assertFalse(Storage::disk('cloud')->exists('payrolls/4/nomina.pdf'));
    }

    public function test_new_files_are_written_to_the_persistent_disk(): void
    {
        Storage::fake('local');
        Storage::fake('cloud');
        config(['filesystems.private_documents_disk' => 'cloud']);

        $this->assertTrue(PrivateDocumentStorage::put('employee_documents/2/contrato.pdf', '%PDF-1.4 nuevo'));

        Storage::disk('cloud')->assertExists('employee_documents/2/contrato.pdf');
        Storage::disk('local')->assertMissing('employee_documents/2/contrato.pdf');
    }

    public function test_copy_command_is_dry_by_default_and_keeps_the_local_file(): void
    {
        Storage::fake('local');
        Storage::fake('cloud');
        config(['filesystems.private_documents_disk' => 'cloud']);
        Storage::disk('local')->put('payrolls/9/a.pdf', '%PDF-1.4');
        Storage::disk('local')->put('employee_documents/9/b.pdf', '%PDF-1.4');

        $this->artisan('documents:copy-to-persistent')->assertSuccessful();
        Storage::disk('cloud')->assertMissing('payrolls/9/a.pdf');

        $this->artisan('documents:copy-to-persistent', ['--execute' => true])->assertSuccessful();
        Storage::disk('cloud')->assertExists('payrolls/9/a.pdf');
        Storage::disk('cloud')->assertExists('employee_documents/9/b.pdf');
        Storage::disk('local')->assertExists('payrolls/9/a.pdf');
        Storage::disk('local')->assertExists('employee_documents/9/b.pdf');
    }

    public function test_production_rejects_a_disk_that_is_not_private_s3(): void
    {
        $this->app['env'] = 'production';
        config([
            'filesystems.private_documents_disk' => 'local',
            'filesystems.disks.private.driver' => 'local',
        ]);

        $this->expectException(PrivateDocumentStorageException::class);
        $this->expectExceptionMessage('El almacenamiento persistente no está configurado');

        PrivateDocumentStorage::storeContents('payrolls/1', '%PDF-1.4', 'pdf');
    }

    public function test_production_rejects_private_disk_without_s3_credentials(): void
    {
        $this->app['env'] = 'production';
        config([
            'filesystems.private_documents_disk' => 'private',
            'filesystems.disks.private' => [
                'driver' => 's3',
                'key' => '',
                'secret' => '',
                'bucket' => '',
            ],
        ]);

        $this->expectException(PrivateDocumentStorageException::class);

        PrivateDocumentStorage::storeContents('invoices/2026', '%PDF-1.4', 'pdf');
    }

    public function test_a_failed_write_does_not_keep_a_partial_object_or_log_credentials(): void
    {
        $logged = [];
        \Illuminate\Support\Facades\Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.' '.json_encode($event->context);
        });
        $this->app['env'] = 'production';
        config([
            'filesystems.private_documents_disk' => 'private',
            'filesystems.disks.private' => [
                'driver' => 's3',
                'key' => 'AKIASECRETKEY',
                'secret' => 'super-secret-value',
                'bucket' => 'fintrax-private',
            ],
        ]);
        $disk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->shouldReceive('put')->once()->andThrow(new \RuntimeException('SignatureDoesNotMatch AKIASECRETKEY'));
        $disk->shouldReceive('exists')->andReturn(false);
        $disk->shouldReceive('delete')->andReturn(true);
        app('filesystem')->set('private', $disk);

        try {
            PrivateDocumentStorage::storeContents('payrolls/4', '%PDF-1.4', 'pdf');
            $this->fail('La escritura tenía que fallar.');
        } catch (PrivateDocumentStorageException $e) {
            $this->assertStringNotContainsString('AKIASECRETKEY', $e->getMessage());
            $this->assertStringNotContainsString('super-secret-value', $e->getMessage());
        }

        $this->assertNotEmpty($logged);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('AKIASECRETKEY', $line);
            $this->assertStringNotContainsString('super-secret-value', $line);
        }
    }
}
