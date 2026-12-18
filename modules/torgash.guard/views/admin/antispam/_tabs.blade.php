{{-- The antispam's two halves in one row: the list by what became of a
     message, and what it all goes by. `$antispamTab` is the lit one. --}}
@php
    $antispamTabs = [
        'all' => [__('Everything caught'), 'list'],
        'doubtful' => [__('Doubtful'), 'circle-question-mark'],
        'spam' => [__('Obvious spam'), 'shield-x'],
        'watched' => [__('Only watched'), 'eye'],
        'cleared' => [__('Not spam'), 'circle-check'],
    ];
@endphp
<div class="admin-tabs-row">
    <nav class="admin-tabs" aria-label="{{ __('Antispam') }}">
        @foreach ($antispamTabs as $antispamKey => [$antispamLabel, $antispamIcon])
            <a href="{{ route('admin.guard.antispam.index', array_filter(['tab' => $antispamKey === 'all' ? null : $antispamKey, 'q' => ($antispamQuery ?? '') ?: null])) }}"
               @class(['admin-tab', 'is-active' => $antispamTab === $antispamKey])>
                <x-icon :name="$antispamIcon" size="sm" /> {{ $antispamLabel }}
                @isset($antispamCounts)
                    <span class="admin-tab-count">{{ $antispamCounts[$antispamKey] }}</span>
                @endisset
            </a>
        @endforeach
        <a href="{{ route('admin.guard.antispam.rules') }}" @class(['admin-tab', 'is-active' => $antispamTab === 'rules'])>
            <x-icon name="sliders-horizontal" size="sm" /> {{ __('Rules and settings') }}
        </a>
    </nav>
</div>
