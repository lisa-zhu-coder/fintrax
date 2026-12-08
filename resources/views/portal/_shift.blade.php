<article @class(['shift', 'is-absence' => $item['kind'] === 'absence']) @if($item['color']) style="--role: {{ $item['color'] }}" @endif>
    <div class="shift-top">
        <div class="times">
            @if($item['kind'] === 'absence')
                <p class="when">Todo el día</p>
            @else
                @foreach($item['bands'] as $band)
                    <p class="when">{{ $band['start'] }}–{{ $band['end'] }}@if($band['overnight']) <small>+1 día</small>@endif</p>
                @endforeach
            @endif
        </div>
        <p class="aside">
            @if($team)
                <span class="aside-name">{{ $item['name'] }}@if($item['self']) (yo)@endif</span>
            @elseif($item['kind'] !== 'absence' && $item['store'])
                <span class="aside-place">{{ $item['store'] }}</span>
            @endif
            @if($item['kind'] !== 'absence' && $item['duration'])
                <span class="dur">{{ $item['duration'] }}</span>
            @endif
        </p>
    </div>
    @if($item['kind'] === 'absence')
        <p class="role">{{ $item['label'] }}</p>
    @elseif($item['role'])
        <p class="role">{{ $item['role'] }}</p>
    @endif
</article>
