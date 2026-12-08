<?php

namespace App\Http\Controllers;

use App\Models\AiConnection;
use App\Models\FinancialEntry;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Store;
use App\Models\Supplier;
use App\Services\Ai\InvoiceAiReader;
use App\Services\Ai\InvoiceAiUnavailable;
use App\Services\InvoiceDataExtractor;
use App\Support\PrivateDocumentStorage;
use App\Support\PrivateDocumentStorageException;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class InvoiceController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:invoices.main.view')->only(['index', 'show', 'download', 'preview', 'serve']);
        $this->middleware('permission:invoices.main.create')->only([
            'create',
            'store',
            'upload',
            'storeFromUpload',
            'storeBatch',
            'reviewBatch',
            'acceptBatchItem',
            'rejectBatchItem',
            'cancelBatch',
            'batchFile',
        ]);
        $this->middleware('permission:invoices.main.edit')->only(['edit', 'update']);
        $this->middleware('permission:invoices.main.delete')->only(['destroy']);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = Invoice::with(['creator']);

        // Filtros opcionales
        if ($request->has('status') && $request->status !== '') {
            $query->where('status', $request->status);
        }

        if ($request->has('supplier') && $request->supplier !== '') {
            $query->where('supplier_name', 'like', '%'.$request->supplier.'%');
        }

        if ($request->has('date_from') && $request->date_from) {
            $query->where('date', '>=', $request->date_from);
        }

        if ($request->has('date_to') && $request->date_to) {
            $query->where('date', '<=', $request->date_to);
        }

        $invoices = $query->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        $aiReading = $this->invoiceReadingStatus();

        return view('invoices.index', compact('invoices', 'aiReading'));
    }

    /**
     * Limpiar datos de sesión de archivo subido (cuando el usuario cancela)
     */
    public function clearUploadSession()
    {
        $filePath = session('uploaded_file_path');

        if (is_string($filePath) && str_starts_with($filePath, 'temp_invoices/') && Storage::disk('local')->exists($filePath)) {
            try {
                Storage::disk('local')->delete($filePath);
            } catch (\Exception $e) {
                Log::warning('No se pudo eliminar un archivo temporal de factura.');
            }
        }

        // Limpiar sesión
        session()->forget(['uploaded_file_path', 'uploaded_file_name', 'extracted_data', 'extraction_source', 'extraction_label', 'from_upload']);

        return redirect()->route('invoices.index')
            ->with('info', 'Subida de archivo cancelada');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $stores = Store::all();

        // Obtener datos extraídos de la sesión si vienen de una subida de archivo
        $extractedData = session('extracted_data', []);
        $uploadedFileName = session('uploaded_file_name');
        $extractionSource = session('extraction_source');
        $extractionLabel = session('extraction_label');

        return view('invoices.create', compact('stores', 'extractedData', 'uploadedFileName', 'extractionSource', 'extractionLabel'));
    }

    /**
     * Show the form for uploading an invoice file.
     */
    public function upload()
    {
        $aiReading = $this->invoiceReadingStatus();

        return view('invoices.upload', compact('aiReading'));
    }

    /**
     * Store a new invoice from uploaded file.
     * Guarda el archivo temporalmente y extrae los datos, pero NO crea la factura.
     * Redirige al formulario de creación con los datos prellenados.
     */
    public function storeFromUpload(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240', // 10MB máximo
        ]);

        return $this->queueSingleUpload($request->file('file'));
    }

    /**
     * Deja un archivo en temporal, lee sus datos y abre el formulario de creación.
     */
    private function queueSingleUpload(UploadedFile $file)
    {
        try {
            $this->discardPendingUploads();
            $extension = $this->extensionFromUploadedFile($file);
            $bytes = file_get_contents($file->getRealPath());
            if (! is_string($bytes) || $bytes === '') {
                return back()->withInput()->with('error', 'No se ha podido guardar el documento.');
            }
            $filePath = 'temp_invoices/'.now()->format('YmdHis').'_'.bin2hex(random_bytes(8)).'.'.$extension;
            Storage::disk('local')->put($filePath, $bytes);

            $absolutePath = Storage::disk('local')->path($filePath);
            $reading = $this->describeUploadReading($absolutePath, (string) $file->getMimeType());
            $flash = $reading['source'] === 'ai' ? 'success' : 'warning';
            $message = $reading['source'] === 'ai'
                ? 'Archivo subido. La inteligencia artificial ha rellenado los datos de la factura. Revísalos antes de guardar.'
                : 'Archivo subido. '.($reading['notice'] ?? 'Se han usado las reglas automáticas.').' Revisa y completa los campos antes de guardar.';

            session([
                'uploaded_file_path' => $filePath,
                'uploaded_file_name' => $file->getClientOriginalName(),
                'extraction_source' => $reading['source'],
                'extraction_label' => $reading['label'],
                'extracted_data' => $reading['data'],
            ]);

            return redirect()->route('invoices.create')
                ->with($flash, $message)
                ->with('from_upload', true);
        } catch (\Exception $e) {
            Log::error('Error subiendo factura.');

            return back()->withInput()->with('error', 'Error al subir el archivo: '.$e->getMessage());
        }
    }

    /**
     * Guarda varias facturas en temporal y abre la revisión de una en una.
     * Un solo archivo sigue el formulario de creación habitual.
     */
    public function storeBatch(Request $request)
    {
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:10'],
            'files.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $files = $request->file('files', []);
        if (! is_array($files) || $files === []) {
            return back()->with('error', 'Selecciona al menos una factura.');
        }

        if (count($files) === 1 && $files[0] instanceof UploadedFile) {
            return $this->queueSingleUpload($files[0]);
        }

        $this->discardPendingUploads();

        $items = [];
        try {
            foreach ($files as $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }
                $stored = $this->storeTempInvoice($file);
                $items[] = [
                    'id' => bin2hex(random_bytes(8)),
                    'path' => $stored['path'],
                    'name' => $stored['name'],
                    'mime' => $stored['mime'],
                    'read' => false,
                ];
            }
        } catch (\Throwable $exception) {
            foreach ($items as $item) {
                $this->deleteTempInvoice((string) ($item['path'] ?? ''));
            }
            Log::error('Error subiendo un lote de facturas.');

            return back()->with('error', 'No se han podido guardar los archivos.');
        }

        if (count($items) < 2) {
            foreach ($items as $item) {
                $this->deleteTempInvoice((string) ($item['path'] ?? ''));
            }

            return back()->with('error', 'Selecciona al menos dos facturas para revisarlas en lote.');
        }

        session([
            'invoice_batch' => [
                'items' => $items,
                'accepted' => 0,
                'rejected' => 0,
            ],
        ]);

        return redirect()->route('invoices.upload.review');
    }

    public function reviewBatch()
    {
        $batch = $this->batchState();
        if ($batch['items'] === []) {
            return $this->finishBatch($batch);
        }

        $item = $this->ensureBatchItemRead((string) $batch['items'][0]['id']);
        $pending = count($batch['items']);
        $accepted = $batch['accepted'];
        $rejected = $batch['rejected'];

        return view('invoices.batch-review', compact('item', 'pending', 'accepted', 'rejected'));
    }

    public function acceptBatchItem(Request $request, string $item)
    {
        $current = $this->findBatchItem($item);
        if ($current === null) {
            return redirect()->route('invoices.upload.review')
                ->with('warning', 'Esa factura ya no está pendiente de revisión.');
        }

        $validated = $request->validate([
            'date' => 'required|date',
            'invoice_number' => 'nullable|string|max:255',
            'total_amount' => 'required|numeric|min:0',
            'supplier_name' => 'required|string|max:255',
            'supplier_cif' => 'nullable|string|max:32',
            'details' => 'nullable|string',
            'payment_method' => 'nullable|in:cash,card',
            'status' => 'required|in:pendiente,pagada',
        ]);

        $invoice = null;
        $filePath = null;
        try {
            $year = Carbon::parse($validated['date'])->format('Y');
            $filePath = $this->persistInvoiceFromTemp((string) $current['path'], $year);
            $invoice = Invoice::create([
                'date' => $validated['date'],
                'invoice_number' => $validated['invoice_number'] ?? null,
                'total_amount' => $validated['total_amount'],
                'supplier_name' => $validated['supplier_name'],
                'supplier_cif' => $validated['supplier_cif'] ?? null,
                'details' => $validated['details'] ?? null,
                'file_path' => $filePath,
                'payment_method' => $validated['payment_method'] ?? null,
                'status' => $validated['status'],
                'created_by' => Auth::id(),
            ]);
        } catch (PrivateDocumentStorageException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            if ($invoice === null && is_string($filePath) && $filePath !== '') {
                PrivateDocumentStorage::deleteIfUnreferenced($filePath);
            }
            Log::error('Error guardando una factura del lote.');

            return back()->withInput()->with('error', 'No se ha podido guardar la factura.');
        }

        $batch = $this->removeBatchItem($item, 'accepted');
        if ($batch['items'] === []) {
            return $this->finishBatch($batch);
        }

        return redirect()->route('invoices.upload.review')
            ->with('success', 'Factura guardada. Revisa la siguiente.');
    }

    public function rejectBatchItem(string $item)
    {
        $current = $this->findBatchItem($item);
        if ($current === null) {
            return redirect()->route('invoices.upload.review')
                ->with('warning', 'Esa factura ya no está pendiente de revisión.');
        }

        $this->deleteTempInvoice((string) ($current['path'] ?? ''));
        $batch = $this->removeBatchItem($item, 'rejected');
        if ($batch['items'] === []) {
            return $this->finishBatch($batch);
        }

        return redirect()->route('invoices.upload.review')
            ->with('warning', 'Factura rechazada. Revisa la siguiente.');
    }

    public function cancelBatch()
    {
        $batch = $this->batchState();
        $discarded = count($batch['items']);
        $this->discardBatchFiles();
        session()->forget('invoice_batch');

        return redirect()->route('invoices.index')
            ->with($batch['accepted'] > 0 ? 'success' : 'warning', $this->batchSummary($batch['accepted'], $batch['rejected'], $discarded));
    }

    public function batchFile(string $item)
    {
        $current = $this->findBatchItem($item);
        $path = is_array($current) ? (string) ($current['path'] ?? '') : '';
        if ($current === null || ! $this->isTempInvoicePath($path) || ! Storage::disk('local')->exists($path)) {
            abort(404);
        }

        $bytes = Storage::disk('local')->get($path);
        if (! is_string($bytes) || $bytes === '') {
            abort(404);
        }

        $extension = PrivateDocumentStorage::extensionOf($path) ?: 'pdf';

        return response($bytes, 200, [
            'Content-Type' => PrivateDocumentStorage::mimeType($path),
            'Content-Disposition' => 'inline; filename="factura.'.$extension.'"',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "frame-ancestors 'self'",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'date' => 'required|date',
            'invoice_number' => 'nullable|string|max:255',
            'total_amount' => 'required|numeric|min:0',
            'supplier_name' => 'required|string|max:255',
            'supplier_cif' => 'nullable|string|max:32',
            'details' => 'nullable|string',
            'file' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240', // 10MB máximo
            'payment_method' => 'nullable|in:cash,card',
            'status' => 'required|in:pendiente,pagada',
            'crear_gasto' => 'nullable|boolean',
            'store_id' => 'nullable|exists:stores,id',
        ]);

        $filePath = null;
        $invoice = null;
        try {
            $year = Carbon::parse($validated['date'])->format('Y');

            if (session('uploaded_file_path')) {
                $filePath = $this->persistInvoiceFromTemp((string) session('uploaded_file_path'), $year);
                session()->forget(['uploaded_file_path', 'uploaded_file_name', 'extracted_data', 'extraction_source', 'extraction_label', 'from_upload']);
            } elseif ($request->hasFile('file')) {
                $filePath = $this->persistUploadedInvoice($request->file('file'), $year);
            }

            $invoice = Invoice::create([
                'date' => $validated['date'],
                'invoice_number' => $validated['invoice_number'] ?? null,
                'total_amount' => $validated['total_amount'],
                'supplier_name' => $validated['supplier_name'],
                'supplier_cif' => $validated['supplier_cif'] ?? null,
                'details' => $validated['details'] ?? null,
                'file_path' => $filePath,
                'payment_method' => $validated['payment_method'] ?? null,
                'status' => $validated['status'],
                'created_by' => Auth::id(),
            ]);

            // Buscar proveedor por nombre para asociar al gasto
            $supplier = Supplier::where('name', $validated['supplier_name'])->first();
            $hasRelatedOrders = ! empty($validated['invoice_number'])
                && Order::where('invoice_number', $validated['invoice_number'])->exists();

            // Crear gasto automáticamente solo si no hay pedidos relacionados (los pedidos crean sus propios gastos)
            if (! $hasRelatedOrders && ! empty($validated['store_id'])) {
                $supplier = Supplier::where('name', $validated['supplier_name'])->first();
                $expensePaymentMethod = match ($validated['payment_method'] ?? null) {
                    'cash' => 'cash',
                    'card' => 'card',
                    default => null,
                };

                FinancialEntry::create([
                    'date' => $validated['date'],
                    'store_id' => $validated['store_id'],
                    'supplier_id' => $supplier?->id,
                    'type' => 'expense',
                    'total_amount' => $validated['total_amount'],
                    'expense_amount' => $validated['total_amount'],
                    'amount' => $validated['total_amount'],
                    'concept' => 'Factura: '.$validated['supplier_name'],
                    'expense_concept' => 'Factura: '.$validated['supplier_name'],
                    'expense_source' => 'factura',
                    'expense_payment_method' => $expensePaymentMethod,
                    'notes' => 'Gasto creado automáticamente desde factura #'.$invoice->id,
                    'paid_amount' => 0,
                    'status' => 'pendiente',
                    'invoice_id' => $invoice->id,
                    'created_by' => Auth::id(),
                ]);
            }

            return redirect()->route('invoices.show', $invoice)
                ->with('success', 'Factura creada correctamente');
        } catch (PrivateDocumentStorageException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            if ($invoice === null && is_string($filePath) && $filePath !== '') {
                PrivateDocumentStorage::deleteIfUnreferenced($filePath);
            }
            Log::error('Error creando factura.');

            return back()->withInput()->with('error', 'Error al crear la factura');
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $invoice = Invoice::with(['creator', 'financialEntries.store'])->findOrFail($id);

        return view('invoices.show', compact('invoice'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $invoice = Invoice::findOrFail($id);

        // Obtener el gasto actual asociado a esta factura si existe
        $currentExpense = FinancialEntry::where('invoice_id', $invoice->id)->first();

        // Obtener gastos disponibles (tipo expense sin invoice_id asignado)
        // También incluir el gasto actual si existe para que aparezca en el select
        $availableExpenses = FinancialEntry::where('type', 'expense')
            ->where(function ($query) use ($currentExpense) {
                $query->whereNull('invoice_id');
                // Incluir el gasto actual si existe
                if ($currentExpense) {
                    $query->orWhere('id', $currentExpense->id);
                }
            })
            ->with(['store'])
            ->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->get();

        return view('invoices.edit', compact('invoice', 'availableExpenses', 'currentExpense'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $invoice = Invoice::findOrFail($id);

        $validated = $request->validate([
            'date' => 'required|date',
            'invoice_number' => 'nullable|string|max:255',
            'total_amount' => 'required|numeric|min:0',
            'supplier_name' => 'required|string|max:255',
            'supplier_cif' => 'nullable|string|max:32',
            'details' => 'nullable|string',
            'file' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240', // 10MB máximo
            'remove_file' => 'nullable|boolean',
            'payment_method' => 'nullable|in:cash,card',
            'status' => 'required|in:pendiente,pagada',
            'expense_id' => 'nullable|exists:financial_entries,id',
        ]);

        // Validar que el gasto seleccionado sea de tipo expense
        if ($request->has('expense_id') && $request->expense_id) {
            $expense = FinancialEntry::findOrFail($request->expense_id);
            if ($expense->type !== 'expense') {
                return back()->withInput()->with('error', 'Solo se pueden asociar gastos de tipo expense');
            }
        }

        $removeFile = $request->boolean('remove_file');
        unset($validated['remove_file']);

        $previousPath = $invoice->file_path;
        $newPath = null;
        try {
            if ($request->hasFile('file')) {
                $year = Carbon::parse($validated['date'])->format('Y');
                $newPath = $this->persistUploadedInvoice($request->file('file'), $year);
                $validated['file_path'] = $newPath;
            } elseif ($removeFile) {
                $validated['file_path'] = null;
            } else {
                $validated['file_path'] = $invoice->file_path;
            }

            $invoice->update($validated);
            if (is_string($previousPath) && $previousPath !== '' && $invoice->file_path !== $previousPath) {
                PrivateDocumentStorage::deleteIfUnreferenced($previousPath);
            }

            // Manejar enlace con gasto existente
            if ($request->has('expense_id') && $request->expense_id) {
                // Desasociar gasto anterior si existe
                FinancialEntry::where('invoice_id', $invoice->id)
                    ->where('id', '!=', $request->expense_id)
                    ->update(['invoice_id' => null]);

                // Asociar el gasto seleccionado
                $expense = FinancialEntry::findOrFail($request->expense_id);
                $expense->update(['invoice_id' => $invoice->id]);
            } else {
                // Si no se selecciona ningún gasto, desasociar el actual si existe
                FinancialEntry::where('invoice_id', $invoice->id)->update(['invoice_id' => null]);
            }

            return redirect()->route('invoices.show', $invoice)
                ->with('success', 'Factura actualizada correctamente');
        } catch (PrivateDocumentStorageException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            if (is_string($newPath) && $newPath !== '' && $invoice->file_path !== $newPath) {
                PrivateDocumentStorage::deleteIfUnreferenced($newPath);
            }
            Log::error('Error actualizando factura.');

            return back()->withInput()->with('error', 'Error al actualizar la factura');
        }
    }

    /**
     * Download the invoice file.
     */
    public function download(string $id)
    {
        $invoice = Invoice::findOrFail($id);

        $bytes = $this->invoiceBytes($invoice);
        if ($bytes === null) {
            abort(404, 'Archivo no encontrado');
        }

        $extension = PrivateDocumentStorage::extensionOf((string) $invoice->file_path) ?: 'pdf';

        return response($bytes, 200, [
            'Content-Type' => PrivateDocumentStorage::mimeType((string) $invoice->file_path),
            'Content-Disposition' => 'attachment; filename="factura.'.$extension.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Preview the invoice file in the browser.
     */
    public function preview(string $id)
    {
        $invoice = Invoice::findOrFail($id);

        if (! $invoice->file_path || ! PrivateDocumentStorage::exists($invoice->file_path)) {
            abort(404, 'Archivo no encontrado');
        }

        $mimeType = PrivateDocumentStorage::mimeType($invoice->file_path);

        return view('invoices.preview', [
            'invoice' => $invoice,
            'mimeType' => $mimeType,
        ]);
    }

    /**
     * Serve the invoice file for preview.
     */
    public function serve(string $id)
    {
        $invoice = Invoice::findOrFail($id);

        $bytes = $this->invoiceBytes($invoice);
        if ($bytes === null) {
            abort(404, 'Archivo no encontrado');
        }

        $extension = PrivateDocumentStorage::extensionOf((string) $invoice->file_path) ?: 'pdf';

        return response($bytes, 200, [
            'Content-Type' => PrivateDocumentStorage::mimeType((string) $invoice->file_path),
            'Content-Disposition' => 'inline; filename="factura.'.$extension.'"',
            'X-Content-Type-Options' => 'nosniff',
            // El borde de Laravel Cloud añade X-Frame-Options: DENY a todas las respuestas.
            // frame-ancestors 'self' permite el modal del mismo origen y el navegador ignora DENY.
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "frame-ancestors 'self'",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        try {
            $invoice = Invoice::findOrFail($id);

            // NO eliminar archivo físico aquí para mantener integridad de papelera
            // El archivo se eliminará solo cuando se haga forceDelete() desde la papelera

            // Desasociar gastos relacionados (solo desasociar, no eliminar)
            FinancialEntry::where('invoice_id', $invoice->id)->update(['invoice_id' => null]);

            $invoice->delete();

            return redirect()->route('invoices.index')
                ->with('success', 'Factura eliminada correctamente');
        } catch (\Exception $e) {
            Log::error('Error eliminando factura.');

            return back()->with('error', 'Error al eliminar la factura');
        }
    }

    private function persistUploadedInvoice(UploadedFile $file, string $year): string
    {
        $bytes = file_get_contents($file->getRealPath());

        return PrivateDocumentStorage::storeContents(
            'invoices/'.$year,
            is_string($bytes) ? $bytes : '',
            $this->extensionFromUploadedFile($file)
        );
    }

    private function persistInvoiceFromTemp(string $path, string $year): string
    {
        if (! str_starts_with($path, 'temp_invoices/') || str_contains($path, '..')) {
            throw new PrivateDocumentStorageException('No se ha podido guardar el documento.');
        }
        $local = Storage::disk('local');
        if (! $local->exists($path)) {
            throw new PrivateDocumentStorageException('No se ha podido guardar el documento.');
        }
        $bytes = $local->get($path);
        $extension = PrivateDocumentStorage::extensionOf($path) ?: 'pdf';
        $stored = PrivateDocumentStorage::storeContents(
            'invoices/'.$year,
            is_string($bytes) ? $bytes : '',
            $extension
        );
        $local->delete($path);

        return $stored;
    }

    /**
     * @return array{path: string, name: string, mime: string}
     */
    private function storeTempInvoice(UploadedFile $file): array
    {
        $extension = $this->extensionFromUploadedFile($file);
        $bytes = file_get_contents($file->getRealPath());
        if (! is_string($bytes) || $bytes === '') {
            throw new \RuntimeException('No se ha podido guardar el documento.');
        }
        $filePath = 'temp_invoices/'.now()->format('YmdHis').'_'.bin2hex(random_bytes(8)).'.'.$extension;
        Storage::disk('local')->put($filePath, $bytes);

        return [
            'path' => $filePath,
            'name' => $file->getClientOriginalName(),
            'mime' => (string) $file->getMimeType(),
        ];
    }

    /**
     * @return array{source: string, label: ?string, notice: ?string, data: array<string, mixed>}
     */
    private function describeUploadReading(string $absolutePath, string $mimeType): array
    {
        $reading = $this->invoiceReadingStatus();

        try {
            $extracted = app(InvoiceAiReader::class)->read($absolutePath, $mimeType);

            return [
                'source' => 'ai',
                'label' => $reading['label'],
                'notice' => null,
                'data' => $this->sessionExtractedData($extracted),
            ];
        } catch (InvoiceAiUnavailable $exception) {
            return [
                'source' => 'rules',
                'label' => null,
                'notice' => $exception->getMessage().' Se han usado las reglas automáticas.',
                'data' => $this->sessionExtractedData($this->fieldsFromRules($absolutePath, $mimeType)),
            ];
        } catch (\Throwable $exception) {
            Log::warning('Lectura de factura con IA interrumpida.', ['exception' => $exception::class]);

            return [
                'source' => 'rules',
                'label' => null,
                'notice' => 'El proveedor de IA no ha respondido. Se han usado las reglas automáticas.',
                'data' => $this->sessionExtractedData($this->fieldsFromRules($absolutePath, $mimeType)),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $extractedData
     * @return array<string, mixed>
     */
    private function sessionExtractedData(array $extractedData): array
    {
        return [
            'date' => $extractedData['date'] ?? Carbon::now()->toDateString(),
            'invoice_number' => $extractedData['invoice_number'] ?? null,
            'total_amount' => $extractedData['total_amount'] ?? null,
            'supplier_name' => $extractedData['supplier_name'] ?? '',
            'supplier_cif' => $extractedData['supplier_cif'] ?? null,
            'details' => $extractedData['details'] ?? null,
            'payment_method' => $extractedData['payment_method'] ?? null,
            'status' => $extractedData['status'] ?? 'pendiente',
        ];
    }

    /**
     * @return array{items: list<array<string, mixed>>, accepted: int, rejected: int}
     */
    private function batchState(): array
    {
        $batch = session('invoice_batch');
        if (! is_array($batch)) {
            return ['items' => [], 'accepted' => 0, 'rejected' => 0];
        }

        $items = [];
        foreach ($batch['items'] ?? [] as $item) {
            if (is_array($item) && isset($item['id'], $item['path'])) {
                $items[] = $item;
            }
        }

        return [
            'items' => $items,
            'accepted' => (int) ($batch['accepted'] ?? 0),
            'rejected' => (int) ($batch['rejected'] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ensureBatchItemRead(string $id): array
    {
        $batch = $this->batchState();
        foreach ($batch['items'] as $index => $item) {
            if ((string) ($item['id'] ?? '') !== $id) {
                continue;
            }
            if (! empty($item['read'])) {
                return $item;
            }

            $path = (string) $item['path'];
            $absolutePath = Storage::disk('local')->path($path);
            $reading = $this->describeUploadReading($absolutePath, (string) ($item['mime'] ?? 'application/pdf'));
            $item['read'] = true;
            $item['source'] = $reading['source'];
            $item['label'] = $reading['label'];
            $item['notice'] = $reading['notice'];
            $item['data'] = $reading['data'];
            $batch['items'][$index] = $item;
            session(['invoice_batch' => $batch]);

            return $item;
        }

        abort(404);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findBatchItem(string $id): ?array
    {
        foreach ($this->batchState()['items'] as $item) {
            if ((string) ($item['id'] ?? '') === $id) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @return array{items: list<array<string, mixed>>, accepted: int, rejected: int}
     */
    private function removeBatchItem(string $id, string $counter): array
    {
        $batch = $this->batchState();
        $batch['items'] = array_values(array_filter(
            $batch['items'],
            fn (array $item): bool => (string) ($item['id'] ?? '') !== $id
        ));
        if ($counter === 'accepted') {
            $batch['accepted']++;
        }
        if ($counter === 'rejected') {
            $batch['rejected']++;
        }
        session(['invoice_batch' => $batch]);

        return $batch;
    }

    /**
     * @param  array{items: list<array<string, mixed>>, accepted: int, rejected: int}  $batch
     */
    private function finishBatch(array $batch)
    {
        session()->forget('invoice_batch');
        if ($batch['accepted'] === 0 && $batch['rejected'] === 0) {
            return redirect()->route('invoices.index')
                ->with('warning', 'No hay facturas pendientes de revisar.');
        }

        return redirect()->route('invoices.index')
            ->with($batch['accepted'] > 0 ? 'success' : 'warning', $this->batchSummary($batch['accepted'], $batch['rejected'], 0));
    }

    private function batchSummary(int $accepted, int $rejected, int $discarded): string
    {
        $saved = $accepted === 1 ? 'Se ha guardado 1 factura.' : 'Se han guardado '.$accepted.' facturas.';
        $refused = $rejected === 1 ? 'Se ha rechazado 1.' : 'Se han rechazado '.$rejected.'.';
        $message = $saved.' '.$refused;
        if ($discarded > 0) {
            $left = $discarded === 1 ? 'Se ha descartado 1 que quedaba por revisar.' : 'Se han descartado '.$discarded.' que quedaban por revisar.';
            $message .= ' '.$left;
        }

        return $message;
    }

    private function discardPendingUploads(): void
    {
        $this->discardBatchFiles();
        session()->forget('invoice_batch');

        $filePath = session('uploaded_file_path');
        if (is_string($filePath)) {
            $this->deleteTempInvoice($filePath);
        }
        session()->forget(['uploaded_file_path', 'uploaded_file_name', 'extracted_data', 'extraction_source', 'extraction_label', 'from_upload']);
    }

    private function discardBatchFiles(): void
    {
        foreach ($this->batchState()['items'] as $item) {
            $this->deleteTempInvoice((string) ($item['path'] ?? ''));
        }
    }

    private function deleteTempInvoice(string $path): void
    {
        if (! $this->isTempInvoicePath($path)) {
            return;
        }
        if (Storage::disk('local')->exists($path)) {
            Storage::disk('local')->delete($path);
        }
    }

    private function isTempInvoicePath(string $path): bool
    {
        return str_starts_with($path, 'temp_invoices/') && ! str_contains($path, '..');
    }

    /**
     * @return array{active: bool, label: ?string}
     */
    private function invoiceReadingStatus(): array
    {
        if (! Schema::hasTable('ai_connections') || session('company_id') === null) {
            return ['active' => false, 'label' => null];
        }

        $connection = AiConnection::query()->where('company_id', session('company_id'))->first();
        if ($connection === null || ! $connection->is_enabled) {
            return ['active' => false, 'label' => null];
        }

        $models = config('ai.providers.'.$connection->provider.'.models');
        if (! is_array($models) || ! array_key_exists($connection->model, $models)) {
            return ['active' => false, 'label' => null];
        }

        try {
            $apiKey = $connection->api_key;
        } catch (\Throwable) {
            return ['active' => false, 'label' => null];
        }

        if (! is_string($apiKey) || $apiKey === '') {
            return ['active' => false, 'label' => null];
        }

        $provider = (string) (config('ai.providers.'.$connection->provider.'.label') ?? $connection->provider);

        return [
            'active' => true,
            'label' => $provider.' · '.$connection->model,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fieldsFromRules(string $absolutePath, string $mimeType): array
    {
        $extracted = (new InvoiceDataExtractor)->extractFromFile($absolutePath, $mimeType);

        return array_merge([
            'supplier_cif' => null,
            'payment_method' => null,
            'status' => 'pendiente',
        ], $extracted);
    }

    private function extensionFromUploadedFile(UploadedFile $file): string
    {
        return match ($file->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => 'pdf',
        };
    }

    private function invoiceBytes(Invoice $invoice): ?string
    {
        if (! is_string($invoice->file_path) || $invoice->file_path === '') {
            return null;
        }
        $bytes = PrivateDocumentStorage::get($invoice->file_path);

        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }
}
