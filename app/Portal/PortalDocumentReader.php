<?php

namespace App\Portal;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Payroll;
use App\Support\PrivateDocumentStorage;
use Illuminate\Support\Facades\Storage;

/**
 * Nóminas y documentos de la ficha elegida en el portal.
 * Solo lee. No reescribe rutas ni borra archivos.
 */
class PortalDocumentReader
{
    /** @var array<int, string> */
    private const MONTHS = [
        1 => 'Enero',
        2 => 'Febrero',
        3 => 'Marzo',
        4 => 'Abril',
        5 => 'Mayo',
        6 => 'Junio',
        7 => 'Julio',
        8 => 'Agosto',
        9 => 'Septiembre',
        10 => 'Octubre',
        11 => 'Noviembre',
        12 => 'Diciembre',
    ];

    /**
     * @return list<array{label: string, items: list<array{id: int, name: string, period: string}>}>
     */
    public function payrolls(Employee $employee): array
    {
        $employeeId = (int) $employee->id;
        $items = [];

        $payrolls = Payroll::query()
            ->where('employee_id', $employeeId)
            ->get();

        foreach ($payrolls as $payroll) {
            if ($this->payrollBytes($payroll, $employeeId) === null) {
                continue;
            }
            $period = $this->period($payroll);
            $items[] = [
                'id' => (int) $payroll->id,
                'year' => $period['year'],
                'month' => $period['month'],
                'name' => $this->visibleName($payroll->file_name, 'Nómina'),
                'period' => $period['label'],
            ];
        }

        usort($items, function (array $left, array $right): int {
            $year = ($right['year'] ?? -1) <=> ($left['year'] ?? -1);
            if ($year !== 0) {
                return $year;
            }
            $month = ($right['month'] ?? -1) <=> ($left['month'] ?? -1);
            if ($month !== 0) {
                return $month;
            }

            return $right['id'] <=> $left['id'];
        });

        $groups = [];
        foreach ($items as $item) {
            $key = $item['year'] ?? 0;
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'label' => $item['year'] !== null ? (string) $item['year'] : 'Sin fecha',
                    'items' => [],
                ];
            }
            $groups[$key]['items'][] = [
                'id' => $item['id'],
                'name' => $item['name'],
                'period' => $item['period'],
            ];
        }

        return array_values($groups);
    }

    /**
     * @return list<array{id: int, type: string, title: string, date: ?string}>
     */
    public function personalDocuments(Employee $employee): array
    {
        $employeeId = (int) $employee->id;
        $documents = EmployeeDocument::query()
            ->where('employee_id', $employeeId)
            ->orderByDesc('document_date')
            ->orderByDesc('id')
            ->get();

        $items = [];
        foreach ($documents as $document) {
            if ($this->documentBytes($document, $employeeId) === null) {
                continue;
            }
            $items[] = [
                'id' => (int) $document->id,
                'type' => EmployeeDocument::TYPES[$document->type] ?? 'Documento',
                'title' => $this->visibleName($document->title, 'Documento'),
                'date' => $document->document_date?->format('d/m/Y'),
            ];
        }

        return $items;
    }

    /**
     * @return array{bytes: string, name: string}|null
     */
    public function payrollPdf(Employee $employee, int $payrollId): ?array
    {
        if ($payrollId < 1) {
            return null;
        }

        $employeeId = (int) $employee->id;
        $payroll = Payroll::query()
            ->whereKey($payrollId)
            ->where('employee_id', $employeeId)
            ->first();
        if (! $payroll) {
            return null;
        }

        $bytes = $this->payrollBytes($payroll, $employeeId);
        if ($bytes === null) {
            return null;
        }

        return [
            'bytes' => $bytes,
            'name' => $this->visibleName($payroll->file_name, 'nomina.pdf'),
        ];
    }

    /**
     * @return array{bytes: string, name: string}|null
     */
    public function documentPdf(Employee $employee, int $documentId): ?array
    {
        if ($documentId < 1) {
            return null;
        }

        $employeeId = (int) $employee->id;
        $document = EmployeeDocument::query()
            ->whereKey($documentId)
            ->where('employee_id', $employeeId)
            ->first();
        if (! $document) {
            return null;
        }

        $bytes = $this->documentBytes($document, $employeeId);
        if ($bytes === null) {
            return null;
        }

        return [
            'bytes' => $bytes,
            'name' => $this->visibleName($document->title, 'documento.pdf'),
        ];
    }

    private function payrollBytes(Payroll $payroll, int $employeeId): ?string
    {
        if ((int) $payroll->employee_id !== $employeeId) {
            return null;
        }

        foreach ($this->payrollPaths($payroll, $employeeId) as $path) {
            $stored = $this->readPdf($path);
            if ($stored !== null) {
                return $stored;
            }
        }

        return $this->payrollFromBase64($payroll, $employeeId);
    }

    private function documentBytes(EmployeeDocument $document, int $employeeId): ?string
    {
        if ((int) $document->employee_id !== $employeeId) {
            return null;
        }

        $path = $this->ownedRelativePath($document->file_path, $employeeId, 'employee_documents');

        return $path === null ? null : $this->readPdf($path);
    }

    /**
     * @return list<string>
     */
    private function payrollPaths(Payroll $payroll, int $employeeId): array
    {
        $paths = [];
        $stored = $this->ownedRelativePath($payroll->file_path, $employeeId, 'payrolls');
        if ($stored !== null) {
            $paths[] = $stored;
        }

        $name = basename(str_replace('\\', '/', (string) $payroll->file_name));
        $name = str_replace(["\0", '/', '\\'], '', $name);
        if ($name !== '' && ! str_contains($name, '..')) {
            $candidate = 'payrolls/'.$employeeId.'/'.$name;
            if (! in_array($candidate, $paths, true)) {
                $paths[] = $candidate;
            }
        }

        return $paths;
    }

    private function ownedRelativePath(?string $filePath, int $employeeId, string $folder): ?string
    {
        if ($employeeId < 1 || ! in_array($folder, ['payrolls', 'employee_documents'], true)) {
            return null;
        }

        $raw = rawurldecode(str_replace('\\', '/', trim((string) $filePath)));
        $raw = ltrim($raw, '/');
        foreach ([
            'storage/app/private/',
            'storage/app/public/',
            'storage/app/',
            'app/private/',
            'app/public/',
            'app/',
        ] as $prefix) {
            if ($raw !== '' && str_starts_with($raw, $prefix)) {
                $raw = substr($raw, strlen($prefix));
            }
        }

        if (preg_match('~((?:payrolls|employee_documents)/\d+/[^/?#]+)~', $raw, $matches) !== 1) {
            return null;
        }

        $relative = $matches[1];
        $prefix = $folder.'/'.$employeeId.'/';
        if (! str_starts_with($relative, $prefix)) {
            return null;
        }

        $name = substr($relative, strlen($prefix));
        if ($name === '' || str_contains($name, '/') || str_contains($name, '..') || str_contains($name, "\0")) {
            return null;
        }

        return $relative;
    }

    private function readPdf(string $path): ?string
    {
        $stored = PrivateDocumentStorage::get($path);
        if (is_string($stored) && str_starts_with($stored, '%PDF')) {
            return $stored;
        }

        try {
            $disk = Storage::disk('local');
            if (! $disk->exists($path)) {
                return null;
            }
            $local = $disk->get($path);
        } catch (\Throwable) {
            return null;
        }

        return is_string($local) && str_starts_with($local, '%PDF') ? $local : null;
    }

    private function payrollFromBase64(Payroll $payroll, int $employeeId): ?string
    {
        $stored = Payroll::query()
            ->whereKey($payroll->id)
            ->where('employee_id', $employeeId)
            ->value('base64_content');

        if (is_resource($stored)) {
            $stored = stream_get_contents($stored) ?: '';
        }
        if (! is_string($stored) || trim($stored) === '') {
            return null;
        }

        $stored = trim($stored);
        if (str_starts_with($stored, '%PDF')) {
            return $stored;
        }

        if (preg_match('/^data:.*?;base64,(.*)$/is', $stored, $matches) === 1) {
            $stored = $matches[1];
        }
        $stored = preg_replace('/\s+/', '', $stored) ?? '';
        $decoded = base64_decode($stored, true);
        if (! is_string($decoded) || $decoded === '') {
            $decoded = base64_decode($stored, false);
        }
        if (! is_string($decoded) || $decoded === '' || ! str_starts_with($decoded, '%PDF')) {
            return null;
        }

        return $decoded;
    }

    /**
     * @return array{year: ?int, month: ?int, label: string}
     */
    private function period(Payroll $payroll): array
    {
        $year = is_numeric($payroll->year) ? (int) $payroll->year : null;
        $month = is_numeric($payroll->month) ? (int) $payroll->month : null;
        if ($month !== null && ($month < 1 || $month > 12)) {
            $month = null;
        }
        if ($payroll->date !== null) {
            $year ??= (int) $payroll->date->year;
            $month ??= (int) $payroll->date->month;
        }

        $monthName = $month !== null ? (self::MONTHS[$month] ?? null) : null;
        $label = trim(($monthName ?? '').($year !== null ? ' '.$year : ''));

        return [
            'year' => $year,
            'month' => $month,
            'label' => $label !== '' ? $label : 'Sin fecha',
        ];
    }

    private function visibleName(?string $name, string $fallback): string
    {
        $name = trim(str_replace(["\r", "\n", "\0", '/', '\\'], '', (string) $name));

        return $name !== '' ? $name : $fallback;
    }
}
