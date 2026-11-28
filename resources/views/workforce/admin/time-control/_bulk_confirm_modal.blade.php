<dialog id="wv-bulk-modal" class="wv-dialog wv-bulk-dialog" aria-labelledby="wv-bulk-title">
    <form id="wv-bulk-form" class="wv-dialog-card" novalidate>
        <header class="wv-dialog-head">
            <div>
                <h3 id="wv-bulk-title" class="wv-dialog-title">Confirmar seleccionadas</h3>
                <p class="wv-dialog-sub" data-bulk-summary>Revisa antes de confirmar.</p>
            </div>
            <button type="button" class="wv-dialog-close" data-bulk-cancel aria-label="Cerrar">×</button>
        </header>
        <div class="wv-dialog-body space-y-3 max-h-[70vh] overflow-y-auto">
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-1.5 text-[11px]" data-bulk-counts>
                <div class="rounded-lg bg-emerald-50 dark:bg-emerald-900/20 px-2 py-1.5">
                    <div class="font-bold text-emerald-800 dark:text-emerald-200" data-count-ready>0</div>
                    <div class="text-emerald-700/80 dark:text-emerald-300/80">Listas</div>
                </div>
                <div class="rounded-lg bg-amber-50 dark:bg-amber-900/20 px-2 py-1.5">
                    <div class="font-bold text-amber-800 dark:text-amber-200" data-count-manual>0</div>
                    <div class="text-amber-700/80 dark:text-amber-300/80">Sin fichajes</div>
                </div>
                <div class="rounded-lg bg-rose-50 dark:bg-rose-900/20 px-2 py-1.5">
                    <div class="font-bold text-rose-800 dark:text-rose-200" data-count-blocked>0</div>
                    <div class="text-rose-700/80 dark:text-rose-300/80">Bloqueadas</div>
                </div>
                <div class="rounded-lg bg-slate-100 dark:bg-slate-700/50 px-2 py-1.5">
                    <div class="font-bold text-slate-700 dark:text-slate-200" data-count-other>0</div>
                    <div class="text-slate-500">Ya OK / cerradas</div>
                </div>
            </div>

            <section data-bulk-section="ready" class="hidden space-y-1">
                <h4 class="text-[11px] font-bold uppercase tracking-wide text-emerald-700 dark:text-emerald-300">Listas para confirmar</h4>
                <ul class="space-y-1" data-bulk-list-ready></ul>
            </section>

            <section data-bulk-section="needs_manual" class="hidden space-y-1.5">
                <h4 class="text-[11px] font-bold uppercase tracking-wide text-amber-700 dark:text-amber-300">Sin fichajes</h4>
                <p class="text-[11px] text-slate-500">Marca las que quieres confirmar con horas planificadas. No se inventan fichajes.</p>
                <ul class="space-y-1.5" data-bulk-list-manual></ul>
                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300">
                    Motivo común (obligatorio si incluye alguna)
                    <textarea
                        name="manual_reason"
                        data-bulk-reason
                        rows="2"
                        maxlength="1000"
                        class="mt-1 w-full rounded-lg border border-slate-200 dark:border-slate-600 bg-white dark:bg-slate-700 px-2.5 py-1.5 text-sm"
                        placeholder="Ej. Olvido de fichaje en terminal"
                    ></textarea>
                </label>
            </section>

            <section data-bulk-section="blocked" class="hidden space-y-1">
                <h4 class="text-[11px] font-bold uppercase tracking-wide text-rose-700 dark:text-rose-300">Requieren intervención</h4>
                <ul class="space-y-1" data-bulk-list-blocked></ul>
            </section>

            <section data-bulk-section="other" class="hidden space-y-1">
                <h4 class="text-[11px] font-bold uppercase tracking-wide text-slate-500">Excluidas</h4>
                <ul class="space-y-1" data-bulk-list-other></ul>
            </section>

            <label class="flex items-start gap-2 text-xs text-slate-600 dark:text-slate-300">
                <input type="checkbox" data-bulk-only-valid class="mt-0.5 rounded border-slate-300">
                <span>Confirmar solo las válidas y excluir el resto (opción explícita)</span>
            </label>
            <p class="text-[11px] text-rose-600 dark:text-rose-300 hidden" data-bulk-error></p>
        </div>
        <footer class="wv-dialog-foot">
            <button type="button" class="wv-btn-ghost" data-bulk-cancel>Cancelar</button>
            <button type="submit" class="wv-btn-primary" data-bulk-submit>Confirmar</button>
        </footer>
    </form>
</dialog>
