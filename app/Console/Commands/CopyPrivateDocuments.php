<?php

namespace App\Console\Commands;

use App\Support\PrivateDocumentStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Copia nóminas, documentos de empleados y facturas del disco local al disco persistente.
 * No borra el origen. Sin --execute solo informa cantidades.
 */
class CopyPrivateDocuments extends Command
{
    protected $signature = 'documents:copy-to-persistent {--execute : Copia los archivos. Sin esta opción no escribe nada}';

    protected $description = 'Copia nóminas, documentos y facturas locales al disco persistente sin borrarlos';

    public function handle(): int
    {
        $target = PrivateDocumentStorage::diskName();
        if ($target === 'local') {
            $this->warn('El disco persistente es local. Adjunta el bucket y define PRIVATE_DOCUMENTS_DISK antes de copiar.');

            return self::SUCCESS;
        }

        $pending = 0;
        $copied = 0;
        $execute = (bool) $this->option('execute');

        foreach (['payrolls', 'employee_documents', 'invoices'] as $directory) {
            if (! Storage::disk('local')->exists($directory)) {
                continue;
            }
            foreach (Storage::disk('local')->allFiles($directory) as $path) {
                if (Storage::disk($target)->exists($path)) {
                    continue;
                }
                $pending++;
                if (! $execute) {
                    continue;
                }
                $contents = Storage::disk('local')->get($path);
                if (! is_string($contents) || $contents === '') {
                    $this->error('No se pudo leer un archivo local. No se ha borrado nada.');

                    return self::FAILURE;
                }
                if (! PrivateDocumentStorage::put($path, $contents)) {
                    $this->error('No se pudo escribir en el disco persistente. El archivo local sigue en su sitio.');

                    return self::FAILURE;
                }
                $copied++;
            }
        }

        if (! $execute) {
            $this->info("Pendientes de copiar: {$pending}. No se ha escrito nada. Repite el comando con --execute cuando el destino esté comprobado.");

            return self::SUCCESS;
        }

        $this->info("Copiados: {$copied}. Los archivos locales no se han borrado.");

        return self::SUCCESS;
    }
}
