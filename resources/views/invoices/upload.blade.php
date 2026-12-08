@extends('layouts.app')

@section('title', 'Subir Factura')

@section('content')
<div class="space-y-6">
    <header class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-slate-100">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-lg font-semibold">Subir factura</h1>
                <p class="text-sm text-slate-500">Elige una factura o varias. Con una, revisas el formulario y la guardas. Con varias, las validas de una en una.</p>
                <div class="mt-2">
                    @include('invoices._reading_badge', [
                        'source' => ($aiReading['active'] ?? false) ? 'ai' : 'rules',
                        'label' => $aiReading['label'] ?? null,
                    ])
                </div>
            </div>
            <a href="{{ route('invoices.index') }}" class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                ← Volver
            </a>
        </div>
    </header>

    <div class="rounded-2xl bg-white p-6 shadow-soft ring-1 ring-slate-100">
        @if(request('aviso') === 'peso')
            <div class="mb-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">
                Los archivos pesan demasiado para subirlos juntos. Prueba con menos facturas o con archivos más pequeños.
            </div>
        @endif

        @if($errors->any())
            <div class="mb-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">
                @foreach($errors->all() as $err)
                    <p>{{ $err }}</p>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('invoices.upload.batch') }}" enctype="multipart/form-data" class="space-y-4">
            @csrf

            <label class="block">
                <span class="text-xs font-semibold text-slate-700">Facturas *</span>
                <input type="file" name="files[]" id="filesInput" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" multiple class="mt-1 block w-full cursor-pointer rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-brand-700"/>
                <p class="mt-1 text-xs text-slate-500">PDF, JPG o PNG. Puedes elegir una sola o ir añadiendo más, hasta 10 archivos de 10 MB.</p>
            </label>

            <div class="flex items-center justify-between gap-3">
                <button type="button" id="addMoreFiles" class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                    Añadir más
                </button>
                <p id="filesClientError" class="hidden text-xs text-rose-600"></p>
            </div>

            <ul id="fileList" class="hidden divide-y divide-slate-100 rounded-xl border border-slate-200"></ul>

            <div class="flex items-center justify-end gap-2 border-t border-slate-200 pt-4">
                <a href="{{ route('invoices.index') }}" class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                    Cancelar
                </a>
                <button type="submit" id="batchSubmit" class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">
                    Subir
                </button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const input = document.getElementById('filesInput');
    const list = document.getElementById('fileList');
    const error = document.getElementById('filesClientError');
    const addMore = document.getElementById('addMoreFiles');
    const form = input.form;
    const button = document.getElementById('batchSubmit');
    let selected = [];

    function showError(message) {
        error.textContent = message;
        error.classList.toggle('hidden', message === '');
    }

    function syncInput() {
        const transfer = new DataTransfer();
        selected.forEach(function (file) {
            transfer.items.add(file);
        });
        input.files = transfer.files;
    }

    function render() {
        list.innerHTML = '';
        if (selected.length === 0) {
            list.classList.add('hidden');
            return;
        }
        selected.forEach(function (file, index) {
            const item = document.createElement('li');
            item.className = 'flex items-center justify-between gap-3 px-3 py-2 text-sm';
            const name = document.createElement('span');
            name.className = 'font-medium text-slate-800';
            name.textContent = file.name;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'text-xs font-semibold text-rose-700 hover:text-rose-800';
            remove.textContent = 'Quitar';
            remove.addEventListener('click', function () {
                selected.splice(index, 1);
                syncInput();
                render();
                showError('');
            });
            item.appendChild(name);
            item.appendChild(remove);
            list.appendChild(item);
        });
        list.classList.remove('hidden');
    }

    input.addEventListener('change', function () {
        const incoming = Array.from(input.files || []);
        if (incoming.length === 0) {
            return;
        }
        let skipped = false;
        incoming.forEach(function (file) {
            if (selected.length >= 10) {
                skipped = true;
                return;
            }
            const exists = selected.some(function (current) {
                return current.name === file.name && current.size === file.size && current.lastModified === file.lastModified;
            });
            if (!exists) {
                selected.push(file);
            }
        });
        showError(skipped ? 'Puedes elegir 10 facturas como máximo.' : '');
        syncInput();
        render();
    });

    addMore.addEventListener('click', function () {
        input.click();
    });

    form.addEventListener('submit', function (event) {
        if (selected.length === 0) {
            event.preventDefault();
            showError('Selecciona al menos una factura.');
            return;
        }
        if (button) {
            button.disabled = true;
            button.textContent = 'Subiendo…';
        }
    });
});
</script>
@endsection
