<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Documentos definitivos: nóminas, documentos de empleado y facturas.
 * Escribe solo en el disco persistente. La lectura sigue aceptando una copia
 * anterior que aún esté en el disco local.
 */
class PrivateDocumentStorage
{
    public static function diskName(): string
    {
        $name = (string) config('filesystems.private_documents_disk', 'private');

        return $name !== '' ? $name : 'private';
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    /**
     * @return list<string>
     */
    public static function readDiskNames(): array
    {
        $names = [self::diskName()];
        if (! in_array('local', $names, true)) {
            $names[] = 'local';
        }

        return $names;
    }

    public static function storeContents(string $directory, string $contents, string $extension): string
    {
        self::assertDirectory($directory);
        $path = $directory.'/'.self::generatedName($extension);
        self::writeVerified($path, $contents);

        return $path;
    }

    public static function put(string $path, string $contents): bool
    {
        try {
            self::writeVerified($path, $contents);

            return true;
        } catch (PrivateDocumentStorageException) {
            return false;
        }
    }

    public static function get(string $path): ?string
    {
        if (! self::isReadableRelativePath($path)) {
            return null;
        }

        foreach (self::readDiskNames() as $name) {
            try {
                $disk = Storage::disk($name);
                if (! $disk->exists($path)) {
                    continue;
                }
                $contents = $disk->get($path);
            } catch (\Throwable) {
                continue;
            }
            if (is_string($contents) && $contents !== '') {
                return $contents;
            }
        }

        return null;
    }

    public static function exists(string $path): bool
    {
        if (! self::isReadableRelativePath($path)) {
            return false;
        }

        foreach (self::readDiskNames() as $name) {
            try {
                if (Storage::disk($name)->exists($path)) {
                    return true;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return false;
    }

    /**
     * Borra el objeto solo cuando ninguna nómina, documento, factura o pedido
     * asociado sigue apuntando a esa ruta. Las filas en papelera también cuentan.
     *
     * @param  array{payrolls?: list<int>, employee_documents?: list<int>, invoices?: list<int>}  $except
     */
    public static function deleteIfUnreferenced(string $path, array $except = []): void
    {
        if (! self::isReadableRelativePath($path)) {
            return;
        }
        if (self::referenceCount($path, $except) > 0) {
            return;
        }

        foreach (array_unique([self::diskName(), 'local']) as $name) {
            if ($name === '' || $name === 'public') {
                continue;
            }
            try {
                $disk = Storage::disk($name);
                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            } catch (\Throwable) {
                self::reportFailure();
            }
        }
    }

    public static function mimeType(string $path): string
    {
        return match (self::extensionOf($path)) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'application/octet-stream',
        };
    }

    public static function extensionOf(string $path): string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true) ? $extension : '';
    }

    public static function localPath(string $path): ?string
    {
        if (! self::isReadableRelativePath($path)) {
            return null;
        }

        foreach (self::readDiskNames() as $name) {
            try {
                $disk = Storage::disk($name);
                if (! $disk->exists($path)) {
                    continue;
                }
                $absolute = $disk->path($path);
            } catch (\Throwable) {
                continue;
            }
            if (is_string($absolute) && is_file($absolute)) {
                return $absolute;
            }
        }

        return null;
    }

    /**
     * @param  array{payrolls?: list<int>, employee_documents?: list<int>, invoices?: list<int>}  $except
     */
    public static function referenceCount(string $path, array $except = []): int
    {
        if ($path === '') {
            return 0;
        }

        $count = 0;
        foreach (['payrolls', 'employee_documents', 'invoices'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'file_path')) {
                continue;
            }
            $query = DB::table($table)->where('file_path', $path);
            $ids = array_values(array_filter(
                $except[$table] ?? [],
                fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id))
            ));
            if ($ids !== []) {
                $query->whereNotIn('id', $ids);
            }
            $count += $query->count();
        }

        return $count;
    }

    private static function writeVerified(string $path, string $contents): void
    {
        self::assertConfigured();
        if (! self::isReadableRelativePath($path) || $contents === '') {
            throw new PrivateDocumentStorageException('No se ha podido guardar el documento.');
        }

        try {
            self::disk()->put($path, $contents);
            $stored = self::disk()->get($path);
        } catch (\Throwable) {
            self::discardQuietly($path);
            self::reportFailure();
            throw new PrivateDocumentStorageException('No se ha podido guardar el documento.');
        }

        if (! is_string($stored) || $stored !== $contents) {
            self::discardQuietly($path);
            self::reportFailure();
            throw new PrivateDocumentStorageException('No se ha podido guardar el documento.');
        }
    }

    private static function assertConfigured(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        $name = self::diskName();
        $disk = config('filesystems.disks.private');
        $driver = is_array($disk) ? ($disk['driver'] ?? null) : null;
        $bucket = is_array($disk) ? (string) ($disk['bucket'] ?? '') : '';
        $key = is_array($disk) ? (string) ($disk['key'] ?? '') : '';
        $secret = is_array($disk) ? (string) ($disk['secret'] ?? '') : '';

        if ($name !== 'private' || $driver !== 's3' || $bucket === '' || $key === '' || $secret === '') {
            self::reportFailure();
            throw new PrivateDocumentStorageException('El almacenamiento persistente no está configurado. No se ha guardado el documento.');
        }
    }

    private static function assertDirectory(string $directory): void
    {
        if (preg_match('#^(payrolls|employee_documents)/\d+$#', $directory) === 1) {
            return;
        }
        if (preg_match('#^invoices/\d{4}$#', $directory) === 1) {
            return;
        }

        throw new PrivateDocumentStorageException('No se ha podido guardar el documento.');
    }

    private static function generatedName(string $extension): string
    {
        $extension = strtolower($extension);
        if (! in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
            throw new PrivateDocumentStorageException('No se ha podido guardar el documento.');
        }

        return now()->format('YmdHis').'_'.str_replace('-', '', (string) Str::uuid()).'.'.$extension;
    }

    private static function isReadableRelativePath(string $path): bool
    {
        if ($path === '' || str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0")) {
            return false;
        }
        if (str_starts_with($path, '/') || preg_match('#^[A-Za-z]:#', $path) === 1) {
            return false;
        }

        return preg_match('#^(payrolls|employee_documents|invoices)/#', $path) === 1;
    }

    private static function discardQuietly(string $path): void
    {
        try {
            if (self::referenceCount($path) === 0) {
                self::disk()->delete($path);
            }
        } catch (\Throwable) {
            self::reportFailure();
        }
    }

    private static function reportFailure(): void
    {
        Log::warning('No se ha podido guardar un documento en el almacenamiento privado.');
    }
}
