@php
    /** @var \App\Models\WorkforceAbsenceType $advancedType */
    $field = 'mt-1 w-full rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2.5 py-1.5 text-sm';
@endphp
<div class="space-y-4" data-advanced-type-id="{{ $advancedType->id }}">
    <div class="rounded-lg bg-slate-50 dark:bg-slate-900/40 px-3 py-2 text-[11px] text-slate-600 dark:text-slate-300 space-y-1">
        <p>
            @if($advancedType->company_id === null)
                Origen: catálogo base Fintrax. Las excepciones de empresa se publican abajo sin alterar el catálogo.
            @else
                Origen: tipo propio de la empresa.
            @endif
        </p>
        <p>No reescribe ausencias ya planificadas ni saldos de vacaciones.</p>
    </div>

    @if($canEdit)
        <form method="POST" action="{{ route('settings.workforce.absence-types.update', $advancedType) }}" class="space-y-3">
            @csrf
            @method('PUT')
            <input type="hidden" name="filter" value="{{ $filter }}">
            <input type="hidden" name="q" value="{{ $q }}">

            <section class="space-y-2">
                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Datos del tipo</h3>
                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Nombre
                    <input name="name" value="{{ old('name', $advancedType->name) }}" @disabled($advancedType->company_id === null)
                           class="{{ $field }}">
                </label>
                <label class="inline-flex items-center gap-2 text-xs text-slate-700 dark:text-slate-200">
                    <input type="hidden" name="is_active" value="0">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $advancedType->is_active)) class="rounded border-slate-300 text-[#25AD9F] focus:ring-[#25AD9F]">
                    Activo
                </label>
                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Grupo del contador
                    <select name="counter_group" @disabled($advancedType->company_id === null) class="{{ $field }}">
                        <option value="included" @selected(old('counter_group', $advancedType->counter_group) === 'included')>Incluida (cubre jornada)</option>
                        <option value="excluded" @selected(old('counter_group', $advancedType->counter_group) === 'excluded')>No incluida</option>
                        <option value="neutral" @selected(old('counter_group', $advancedType->counter_group ?? 'neutral') === 'neutral')>Neutra</option>
                    </select>
                </label>
                <p class="text-[11px] text-slate-500">Cobertura del contador ≠ trabajo efectivo ≠ remuneración.</p>
                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Orden
                    <input type="number" name="sort_order" value="{{ old('sort_order', $advancedType->sort_order) }}" class="{{ $field }} max-w-[6rem]">
                </label>
            </section>

            @if($advancedType->company_id !== null)
                <section class="space-y-2 border-t border-slate-100 dark:border-slate-700 pt-3">
                    <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Criterios laborales</h3>
                    <label class="inline-flex items-center gap-2 text-xs @if($advancedType->isFlagLocked('is_justified')) opacity-60 @endif">
                        <input type="checkbox" name="is_justified" value="1" @checked(old('is_justified', $advancedType->is_justified)) @disabled($advancedType->isFlagLocked('is_justified')) class="rounded border-slate-300 text-[#25AD9F]">
                        Justificada
                        @if($advancedType->isFlagLocked('is_justified')) <span class="text-slate-400">(protegido)</span> @endif
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs">
                        <input type="checkbox" name="counts_as_effective_work" value="1" @checked(old('counts_as_effective_work', $advancedType->counts_as_effective_work)) class="rounded border-slate-300 text-[#25AD9F]">
                        Cuenta como trabajo efectivo
                    </label>
                    <p class="text-[11px] text-slate-500">Solo si procede legalmente. No activar solo por el nombre del tipo.</p>
                    <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Cómo medir la cobertura de horas
                        <select name="coverage_hours_method" class="{{ $field }}">
                            @foreach(['day' => 'Día (según plan/calendario)', 'half' => 'Media jornada', 'custom' => 'Minutos personalizados', 'from_plan' => 'Desde turnos publicados', 'from_calendar' => 'Desde calendario del perfil'] as $val => $lab)
                                <option value="{{ $val }}" @selected(old('coverage_hours_method', $advancedType->coverage_hours_method ?? 'day') === $val)>{{ $lab }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs @if($advancedType->isFlagLocked('accrues_vacation_rights')) opacity-60 @endif">
                        <input type="checkbox" name="accrues_vacation_rights" value="1" @checked(old('accrues_vacation_rights', $advancedType->accrues_vacation_rights)) @disabled($advancedType->isFlagLocked('accrues_vacation_rights')) class="rounded border-slate-300 text-[#25AD9F]">
                        Adquisición de vacaciones
                    </label>
                    <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Tratamiento retributivo (orientativo)
                        <select name="remuneration_treatment" class="{{ $field }}">
                            @foreach(['unknown' => 'Sin definir', 'unpaid' => 'No retribuido', 'employer_paid' => 'Retribuido por empresa', 'benefit' => 'Prestación / tercero'] as $val => $lab)
                                <option value="{{ $val }}" @selected(old('remuneration_treatment', $advancedType->remuneration_treatment ?? 'unknown') === $val)>{{ $lab }}</option>
                            @endforeach
                        </select>
                    </label>
                </section>

                <section class="space-y-2 border-t border-slate-100 dark:border-slate-700 pt-3">
                    <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Solicitudes</h3>
                    <label class="inline-flex items-center gap-2 text-xs">
                        <input type="checkbox" name="employee_requestable" value="1" @checked(old('employee_requestable', $advancedType->employee_requestable)) class="rounded border-slate-300 text-[#25AD9F]">
                        El empleado puede solicitarlo
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs">
                        <input type="checkbox" name="requires_approval" value="1" @checked(old('requires_approval', $advancedType->requires_approval)) class="rounded border-slate-300 text-[#25AD9F]">
                        Requiere aprobación
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs">
                        <input type="checkbox" name="requires_documentation" value="1" @checked(old('requires_documentation', $advancedType->requires_documentation)) class="rounded border-slate-300 text-[#25AD9F]">
                        Requiere justificante
                    </label>
                    <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Estado de configuración
                        <select name="review_status" class="{{ $field }}">
                            <option value="ok" @selected(old('review_status', $advancedType->review_status) === 'ok')>Definido</option>
                            <option value="needs_review" @selected(old('review_status', $advancedType->review_status) === 'needs_review')>Por configurar / validar</option>
                        </select>
                    </label>
                </section>
            @endif

            <button type="submit" class="w-full rounded-xl bg-[#25AD9F] px-3 py-2 text-sm font-semibold text-white hover:opacity-90">
                Guardar datos del tipo
            </button>
        </form>

        <form method="POST"
              action="{{ route('settings.workforce.absence-types.rules', $advancedType) }}"
              class="space-y-3 border-t border-slate-100 dark:border-slate-700 pt-3">
            @csrf
            <input type="hidden" name="filter" value="{{ $filter }}">
            <input type="hidden" name="q" value="{{ $q }}">
            <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Excepción por ámbito y vigencia</h3>
            <p class="text-[11px] text-slate-500">
                Publica una configuración específica para un establecimiento, un perfil o un periodo.
                Cada publicación queda en el historial.
            </p>
            <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Establecimiento
                <select name="store_id" class="{{ $field }}">
                    <option value="">Toda la empresa</option>
                    @foreach($stores as $store)
                        <option value="{{ $store->id }}">{{ $store->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Perfil contractual
                <select name="contract_profile_id" class="{{ $field }}">
                    <option value="">Todos los perfiles</option>
                    @foreach($profiles as $profile)
                        <option value="{{ $profile->id }}">{{ $profile->name }}</option>
                    @endforeach
                </select>
            </label>
            <div class="grid grid-cols-2 gap-2">
                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Válida desde
                    <input type="date" name="valid_from" class="{{ $field }}">
                </label>
                <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Válida hasta
                    <input type="date" name="valid_to" class="{{ $field }}">
                </label>
            </div>
            <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Grupo del contador
                <select name="counter_group" required class="{{ $field }}">
                    <option value="included">Incluida</option>
                    <option value="excluded">No incluida</option>
                    <option value="neutral" selected>Neutra</option>
                </select>
            </label>
            <div class="flex flex-wrap gap-x-4 gap-y-2 text-xs">
                <label class="inline-flex items-center gap-2"><input type="checkbox" name="is_justified" value="1" class="rounded border-slate-300 text-[#25AD9F]"> Justificada</label>
                <label class="inline-flex items-center gap-2"><input type="checkbox" name="counts_as_effective_work" value="1" class="rounded border-slate-300 text-[#25AD9F]"> Trabajo efectivo</label>
                <label class="inline-flex items-center gap-2"><input type="checkbox" name="accrues_vacation_rights" value="1" class="rounded border-slate-300 text-[#25AD9F]"> Adquisición vacaciones</label>
                <label class="inline-flex items-center gap-2"><input type="checkbox" name="employee_requestable" value="1" class="rounded border-slate-300 text-[#25AD9F]"> Solicitable</label>
                <label class="inline-flex items-center gap-2"><input type="checkbox" name="requires_approval" value="1" class="rounded border-slate-300 text-[#25AD9F]"> Aprobación</label>
                <label class="inline-flex items-center gap-2"><input type="checkbox" name="requires_documentation" value="1" class="rounded border-slate-300 text-[#25AD9F]"> Justificante</label>
            </div>
            <label class="block text-xs font-medium text-slate-600 dark:text-slate-300">Motivo / origen
                <input name="change_notes" class="{{ $field }}" placeholder="Convenio, BOE, revisión jurídica…">
            </label>
            <label class="flex items-start gap-2 text-xs text-slate-600 dark:text-slate-300">
                <input type="checkbox" name="confirm_publish" value="1" class="mt-0.5 rounded border-slate-300 text-[#25AD9F] focus:ring-[#25AD9F]" required>
                Confirmo que quiero publicar una nueva configuración en el historial.
            </label>
            <button type="submit" class="w-full rounded-xl border border-slate-200 dark:border-slate-600 px-3 py-2 text-sm font-semibold text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">
                Publicar configuración avanzada
            </button>
        </form>
    @else
        <p class="text-xs text-slate-500">Solo lectura: no puedes modificar esta configuración.</p>
    @endif

    <section class="border-t border-slate-100 dark:border-slate-700 pt-3 space-y-2">
        <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Historial</h3>
        @forelse($history as $rule)
            <div class="rounded-lg bg-slate-50 dark:bg-slate-900/40 px-2.5 py-1.5 text-[11px] text-slate-600 dark:text-slate-300">
                <div>Configuración nº {{ $rule->id }} · {{ $rule->created_at?->format('d/m/Y H:i') }} · {{ $rule->creator?->name ?? '—' }}</div>
                <div>{{ $rule->valid_from?->format('d/m/Y') ?? 'sin inicio' }} → {{ $rule->valid_to?->format('d/m/Y') ?? 'sin fin' }}</div>
                @if($rule->change_notes || $rule->source_note)
                    <div class="text-slate-500">{{ $rule->change_notes ?: $rule->source_note }}</div>
                @endif
            </div>
        @empty
            <p class="text-[11px] text-slate-500">Todavía no hay configuraciones publicadas para este tipo.</p>
        @endforelse
    </section>
</div>
