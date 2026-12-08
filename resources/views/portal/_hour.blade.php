@php
    $tag = $linked ? 'a' : 'article';
@endphp
<{{ $tag }} @class(['shift', 'hour-card']) @if($linked) href="{{ route('portal.horas.show', $item['id']) }}" @endif>
    <div class="shift-top">
        <div class="times">
            @forelse($item['intervals'] as $interval)
                <p class="when">{{ $interval['start'] }}@if($interval['end'])–{{ $interval['end'] }}@endif @if($interval['overnight'])<small>+1 día</small>@endif @if($interval['open'] && ! $interval['end'])<small>en curso</small>@endif</p>
            @empty
                <p class="when">Sin fichajes</p>
            @endforelse
        </div>
        @if($item['duration'])
            <p class="aside"><span class="dur">{{ $item['duration'] }}</span></p>
        @endif
    </div>
    @if($item['breaks'] !== [])
        <p class="role">Descansos
            @foreach($item['breaks'] as $break)
                {{ $break['start'] }}@if($break['end'])–{{ $break['end'] }}@else (sin cerrar)@endif{{ $loop->last ? '' : ', ' }}
            @endforeach
        </p>
    @endif
    @if($item['store'])
        <p class="role">{{ $item['store'] }}</p>
    @endif
    @if($item['badges'] !== [])
        <p class="hour-badges">
            @foreach($item['badges'] as $badge)
                <span>{{ $badge }}</span>
            @endforeach
        </p>
    @endif
</{{ $tag }}>
