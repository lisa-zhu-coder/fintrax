<?php

namespace App\Console\Commands;

use App\Models\EmployeeDocument;
use App\Models\Invoice;
use App\Models\Payroll;
use App\Support\PrivateDocumentStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Inventario de solo lectura. No imprime rutas, nombres ni contenido de PDF.
 */
class DocumentStorageStatus extends Command
{
    protected $signature = 'documents:status';

    protected $description = 'Cuenta nóminas y documentos de empleados según disco persistente, disco local y copia en base de datos';

    public function handle(): int
    {
        $this->line('Disco persistente: '.PrivateDocumentStorage::diskName());
        $this->reportPayrolls();
        $this->reportEmployeeDocuments();
        $this->reportInvoices();

        return self::SUCCESS;
    }

    private function reportPayrolls(): void
    {
        $total = 0;
        $inDatabase = 0;
        $onPersistent = 0;
        $onlyLocal = 0;
        $missing = 0;

        Payroll::withTrashed()
            ->select('id', 'file_path')
            ->selectRaw('CASE WHEN base64_content IS NOT NULL AND LENGTH(base64_content) > 0 THEN 1 ELSE 0 END as has_binary')
            ->orderBy('id')
            ->chunk(200, function ($payrolls) use (&$total, &$inDatabase, &$onPersistent, &$onlyLocal, &$missing) {
                foreach ($payrolls as $payroll) {
                    $total++;
                    $hasDatabase = (int) ($payroll->has_binary ?? 0) === 1;
                    if ($hasDatabase) {
                        $inDatabase++;
                    }
                $path = (string) ($payroll->file_path ?? '');
                $onPrivate = $path !== '' && Storage::disk(PrivateDocumentStorage::diskName())->exists($path);
                $onLocal = $path !== '' && PrivateDocumentStorage::diskName() !== 'local' && Storage::disk('local')->exists($path);
                if ($onPrivate) {
                    $onPersistent++;
                } elseif ($onLocal) {
                    $onlyLocal++;
                } elseif (! $hasDatabase) {
                    $missing++;
                }
            }
        });

        $this->info("Nóminas: {$total}. Con copia en base de datos: {$inDatabase}. En disco persistente: {$onPersistent}. Solo en disco local: {$onlyLocal}. Sin archivo ni copia: {$missing}.");
    }

    private function reportEmployeeDocuments(): void
    {
        $total = 0;
        $onPersistent = 0;
        $onlyLocal = 0;
        $missing = 0;

        EmployeeDocument::query()->orderBy('id')->chunk(200, function ($documents) use (&$total, &$onPersistent, &$onlyLocal, &$missing) {
            foreach ($documents as $document) {
                $total++;
                $path = (string) ($document->file_path ?? '');
                $onPrivate = $path !== '' && Storage::disk(PrivateDocumentStorage::diskName())->exists($path);
                $onLocal = $path !== '' && PrivateDocumentStorage::diskName() !== 'local' && Storage::disk('local')->exists($path);
                if ($onPrivate) {
                    $onPersistent++;
                } elseif ($onLocal) {
                    $onlyLocal++;
                } else {
                    $missing++;
                }
            }
        });

        $this->info("Documentos de empleados: {$total}. En disco persistente: {$onPersistent}. Solo en disco local: {$onlyLocal}. Sin archivo: {$missing}.");
    }

    private function reportInvoices(): void
    {
        if (! Schema::hasTable('invoices')) {
            $this->info('Facturas: 0. Tabla no disponible.');

            return;
        }

        $total = 0;
        $onPersistent = 0;
        $onlyLocal = 0;
        $missing = 0;

        Invoice::withoutGlobalScopes()->orderBy('id')->chunk(200, function ($invoices) use (&$total, &$onPersistent, &$onlyLocal, &$missing) {
            foreach ($invoices as $invoice) {
                $total++;
                $path = (string) ($invoice->file_path ?? '');
                $onPrivate = $path !== '' && Storage::disk(PrivateDocumentStorage::diskName())->exists($path);
                $onLocal = $path !== '' && PrivateDocumentStorage::diskName() !== 'local' && Storage::disk('local')->exists($path);
                if ($onPrivate) {
                    $onPersistent++;
                } elseif ($onLocal) {
                    $onlyLocal++;
                } elseif ($path !== '') {
                    $missing++;
                }
            }
        });

        $this->info("Facturas: {$total}. En disco persistente: {$onPersistent}. Solo en disco local: {$onlyLocal}. Con ruta y sin archivo: {$missing}.");
    }
}
