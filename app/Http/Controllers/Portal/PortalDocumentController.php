<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Portal\PortalDocumentReader;
use App\Portal\PortalIdentity;
use App\Portal\PortalIdentityException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

class PortalDocumentController extends Controller
{
    public function __construct(
        private PortalIdentity $identity,
        private PortalDocumentReader $documents,
    ) {}

    public function index(Request $request)
    {
        $employee = $this->employee($request);

        return view('portal.documentos', [
            'payrollYears' => $this->documents->payrolls($employee),
            'documents' => $this->documents->personalDocuments($employee),
        ]);
    }

    public function showPayroll(Request $request, int $payroll)
    {
        return $this->pdf($this->documents->payrollPdf($this->employee($request), $payroll), true);
    }

    public function downloadPayroll(Request $request, int $payroll)
    {
        return $this->pdf($this->documents->payrollPdf($this->employee($request), $payroll), false);
    }

    public function showDocument(Request $request, int $document)
    {
        return $this->pdf($this->documents->documentPdf($this->employee($request), $document), true);
    }

    public function downloadDocument(Request $request, int $document)
    {
        return $this->pdf($this->documents->documentPdf($this->employee($request), $document), false);
    }

    private function employee(Request $request): Employee
    {
        $user = $request->user();
        if (! $user) {
            abort(403);
        }

        try {
            return $this->identity->resolve($user);
        } catch (PortalIdentityException) {
            abort(403);
        }
    }

    /**
     * @param  array{bytes: string, name: string}|null  $file
     */
    private function pdf(?array $file, bool $inline)
    {
        $bytes = $file['bytes'] ?? null;
        if (! is_string($bytes) || ! str_starts_with($bytes, '%PDF')) {
            abort(404);
        }

        $fileName = $this->downloadName($file['name'] ?? '');

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                $fileName,
                $this->asciiFallbackFileName($fileName)
            ),
            'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
        ]);
    }

    private function downloadName(string $fileName): string
    {
        $fileName = trim(str_replace(['/', '\\', "\r", "\n", "\0"], '', $fileName));
        if ($fileName === '') {
            $fileName = 'documento.pdf';
        }
        if (! str_ends_with(strtolower($fileName), '.pdf')) {
            $fileName .= '.pdf';
        }

        return $fileName;
    }

    private function asciiFallbackFileName(string $fileName): string
    {
        $ascii = Str::ascii($this->downloadName($fileName));
        $ascii = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $ascii) ?? '';
        $ascii = trim($ascii, " ._");
        if ($ascii === '') {
            $ascii = 'documento';
        }
        if (! str_ends_with(strtolower($ascii), '.pdf')) {
            $ascii .= '.pdf';
        }

        return $ascii;
    }
}
