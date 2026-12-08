@extends('layouts.app')

@section('title', 'Revisar facturas')

@php
    $data = is_array($item['data'] ?? null) ? $item['data'] : [];
    $isPdf = \App\Support\PrivateDocumentStorage::extensionOf((string) ($item['path'] ?? '')) === 'pdf';
@endphp

@section('content')
<div class="space-y-6">
    <header class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold">Revisar facturas</h1>
                <p class="text-sm text-slate-500">
                    Quedan {{ $pending }}.
                    Guardadas: {{ $accepted }}.
                    Rechazadas: {{ $rejected }}.
                </p>
            </div>
            <form method="POST" action="{{ route('invoices.upload.batch.cancel') }}">
                @csrf
                <button type="submit" class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50" onclick="return confirm('Se descartarán las facturas que aún no has revisado. Las ya guardadas se mantienen.');">
                    Cancelar las que quedan
                </button>
            </form>
        </div>
    </header>

    @if($errors->any())
        <div class="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">
            @foreach($errors->all() as $err)
                <p>{{ $err }}</p>
            @endforeach
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
        <div class="overflow-hidden rounded-2xl bg-white shadow-soft ring-1 ring-slate-100">
            <div class="border-b border-slate-100 px-4 py-3 text-sm font-semibold text-slate-700">{{ $item['name'] }}</div>
            @if($isPdf)
                <iframe src="{{ route('invoices.upload.batch.file', $item['id']) }}" class="h-[70vh] w-full bg-slate-100" title="Vista previa de la factura"></iframe>
            @else
                <div class="flex min-h-80 items-center justify-center bg-slate-100 p-4">
                    <img src="{{ route('invoices.upload.batch.file', $item['id']) }}" alt="Factura {{ $item['name'] }}" class="max-h-[70vh] max-w-full object-contain"/>
                </div>
            @endif
        </div>

        <div class="rounded-2xl bg-white p-6 shadow-soft ring-1 ring-slate-100">
            <div class="mb-4 flex flex-wrap items-center gap-2">
                @include('invoices._reading_badge', [
                    'source' => $item['source'] ?? 'rules',
                    'done' => true,
                    'label' => $item['label'] ?? null,
                ])
            </div>
            @if(! empty($item['notice']))
                <p class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{{ $item['notice'] }}</p>
            @endif
            <p class="mb-4 text-sm text-slate-500">Corrige los datos si hace falta. Aceptar guarda esta factura y pasa a la siguiente. Rechazar la descarta.</p>

            <form id="acceptInvoice" method="POST" action="{{ route('invoices.upload.batch.accept', $item['id']) }}" class="space-y-4">
                @csrf
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <label class="block">
                        <span class="text-xs font-semibold text-slate-700">Fecha *</span>
                        <input type="date" name="date" value="{{ old('date', $data['date'] ?? now()->format('Y-m-d')) }}" required class="mt-1 w-full rounded-xl border {{ $errors->has('date') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4"/>
                    </label>
                    <label class="block">
                        <span class="text-xs font-semibold text-slate-700">Número de factura</span>
                        <input type="text" name="invoice_number" value="{{ old('invoice_number', $data['invoice_number'] ?? '') }}" class="mt-1 w-full rounded-xl border {{ $errors->has('invoice_number') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4"/>
                    </label>
                    <label class="block">
                        <span class="text-xs font-semibold text-slate-700">Proveedor *</span>
                        <input type="text" name="supplier_name" value="{{ old('supplier_name', $data['supplier_name'] ?? '') }}" required class="mt-1 w-full rounded-xl border {{ $errors->has('supplier_name') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4"/>
                    </label>
                    <label class="block">
                        <span class="text-xs font-semibold text-slate-700">CIF del proveedor</span>
                        <input type="text" name="supplier_cif" value="{{ old('supplier_cif', $data['supplier_cif'] ?? '') }}" maxlength="32" class="mt-1 w-full rounded-xl border {{ $errors->has('supplier_cif') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4"/>
                    </label>
                    <label class="block">
                        <span class="text-xs font-semibold text-slate-700">Importe total (€) *</span>
                        <input type="number" name="total_amount" step="0.01" min="0" value="{{ old('total_amount', $data['total_amount'] ?? '') }}" required class="mt-1 w-full rounded-xl border {{ $errors->has('total_amount') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4"/>
                    </label>
                    <label class="block">
                        <span class="text-xs font-semibold text-slate-700">Método de pago</span>
                        <select name="payment_method" class="mt-1 w-full rounded-xl border {{ $errors->has('payment_method') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4">
                            <option value="">Selecciona un método</option>
                            <option value="cash" {{ old('payment_method', $data['payment_method'] ?? '') === 'cash' ? 'selected' : '' }}>Efectivo</option>
                            <option value="card" {{ old('payment_method', $data['payment_method'] ?? '') === 'card' ? 'selected' : '' }}>Tarjeta</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="text-xs font-semibold text-slate-700">Estado *</span>
                        <select name="status" required class="mt-1 w-full rounded-xl border {{ $errors->has('status') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4">
                            <option value="pendiente" {{ old('status', $data['status'] ?? 'pendiente') === 'pendiente' ? 'selected' : '' }}>Pendiente</option>
                            <option value="pagada" {{ old('status', $data['status'] ?? 'pendiente') === 'pagada' ? 'selected' : '' }}>Pagada</option>
                        </select>
                    </label>
                </div>
                <label class="block">
                    <span class="text-xs font-semibold text-slate-700">Detalles</span>
                    <textarea name="details" rows="4" class="mt-1 w-full rounded-xl border {{ $errors->has('details') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 text-sm outline-none ring-brand-200 focus:ring-4">{{ old('details', $data['details'] ?? '') }}</textarea>
                </label>
            </form>

            <div class="mt-6 flex items-center justify-end gap-2 border-t border-slate-200 pt-4">
                <form method="POST" action="{{ route('invoices.upload.batch.reject', $item['id']) }}">
                    @csrf
                    <button type="submit" class="rounded-xl border border-rose-200 bg-white px-4 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50">
                        Rechazar
                    </button>
                </form>
                <button type="submit" form="acceptInvoice" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">
                    Aceptar y guardar
                </button>
            </div>
        </div>
    </div>
</div>
@endsection
