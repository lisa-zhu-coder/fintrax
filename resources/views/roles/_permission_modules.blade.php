@foreach ($permissionModules as $module)
<details class="group rounded-xl border border-slate-200 bg-slate-50/50" data-module="{{ $module['key'] }}">
    <summary class="flex cursor-pointer list-none items-center justify-between gap-2 rounded-xl px-4 py-3 text-sm font-semibold text-slate-800 hover:bg-slate-100/80 [&::-webkit-details-marker]:hidden">
        <span>{{ $module['label'] }}</span>
        <span class="flex gap-2">
            <button type="button" class="module-btn rounded px-2 py-1 text-xs font-medium text-slate-600 hover:bg-white hover:shadow" data-module="{{ $module['key'] }}" data-set="all">Todo</button>
            <button type="button" class="module-btn rounded px-2 py-1 text-xs font-medium text-slate-600 hover:bg-white hover:shadow" data-module="{{ $module['key'] }}" data-set="view">Solo ver</button>
            <button type="button" class="module-btn rounded px-2 py-1 text-xs font-medium text-slate-600 hover:bg-white hover:shadow" data-module="{{ $module['key'] }}" data-set="none">Ninguno</button>
        </span>
        <svg class="h-5 w-5 shrink-0 text-slate-400 transition group-open:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
        </svg>
    </summary>
    <div class="border-t border-slate-200 bg-white px-4 py-3">
        @php
            $permissionGroups = $module['groups'] ?? [];
            if ($permissionGroups === []) {
                $permissionGroups = [['label' => null, 'items' => $module['items']]];
            }
        @endphp
        @foreach ($permissionGroups as $group)
            @if(!empty($group['label']))
                <h3 class="mb-2 mt-4 text-sm font-semibold text-slate-800 first:mt-0">{{ $group['label'] }}</h3>
            @endif
            @foreach ($group['items'] as $item)
            <div class="mb-4 last:mb-0">
                @if(empty($group['label']) || $item['label'] !== $group['label'])
                    <div class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $item['label'] }}</div>
                @endif
                <div class="flex flex-wrap gap-x-6 gap-y-2">
                    @foreach ($item['permissions'] as $perm)
                    <label class="flex cursor-pointer items-center gap-2">
                        <input type="checkbox"
                            name="permissions[{{ $perm['key'] }}]"
                            value="1"
                            class="perm-cb rounded border-slate-300 text-brand-600 focus:ring-brand-200"
                            data-module="{{ $module['key'] }}"
                            data-action="{{ $perm['action'] }}"
                            {{ !empty($currentPermissions[$perm['key']]) ? 'checked' : '' }}/>
                        <span class="text-sm text-slate-700">{{ $perm['label'] }}</span>
                    </label>
                    @endforeach
                </div>
            </div>
            @endforeach
        @endforeach
    </div>
</details>
@endforeach
