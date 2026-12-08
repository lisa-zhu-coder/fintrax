@extends('portal.layout')

@section('title', $title.' · Fintrax Workforce')

@section('content')
<div class="profile datos">
    <a class="back" href="{{ route('portal.perfil') }}">Mi perfil</a>
    <h1>{{ $title }}</h1>
    @foreach($groups as $group)
        <section class="block sheet">
            <h2>{{ $group['title'] }}</h2>
            <div class="sheet-body">
                @foreach($group['items'] as $item)
                    @if($item['kind'] === 'pair')
                        <div class="sheet-pair">
                            @foreach($item['fields'] as $field)
                                @include('portal._dato', ['field' => $field, 'pending' => $pending ?? []])
                            @endforeach
                        </div>
                    @elseif($item['kind'] === 'note')
                        <p class="sheet-note">{{ $item['text'] }}</p>
                    @elseif($item['kind'] === 'tags')
                        <div class="field">
                            <span class="field-label">{{ $item['label'] }}</span>
                            @if($item['values'] === [])
                                <span class="field-value is-empty">Sin dato</span>
                            @else
                                <ul class="tags">
                                    @foreach($item['values'] as $name)
                                        <li>{{ $name }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @else
                        @include('portal._dato', ['field' => $item, 'pending' => $pending ?? []])
                    @endif
                @endforeach
            </div>
        </section>
    @endforeach
</div>
@endsection
