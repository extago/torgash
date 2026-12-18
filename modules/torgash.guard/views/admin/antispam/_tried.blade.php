{{-- What the saved rules say of a message typed into "Try a message". --}}
@php
    $triedVerdict = match (true) {
        $judged['score'] >= $spam => [__('Obvious spam'), 'badge-error'],
        $judged['score'] >= $hold => [__('Doubtful'), 'badge-warning'],
        default => [__('Goes through'), 'badge-success'],
    };
@endphp
<div class="flex flex-col gap-2 text-sm">
    <div class="flex items-center gap-2">
        <span class="badge badge-sm {{ $triedVerdict[1] }}">{{ $triedVerdict[0] }}</span>
        <span class="font-medium tabular-nums">{{ __(':n points', ['n' => $judged['score']]) }}</span>
    </div>
    @foreach ($judged['reasons'] as $reason)
        <div class="flex items-baseline justify-between gap-3">
            <span class="min-w-0 break-words">{{ __($reason['label']) }}@if ($reason['found'])<span class="opacity-60">: {{ $reason['found'] }}</span>@endif</span>
            <span class="tabular-nums opacity-60">+{{ $reason['score'] }}</span>
        </div>
    @endforeach
</div>
