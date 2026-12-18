@extends('admin.layout')

@section('title', __('Antispam'))
@section('title_hint', __('Messages from the public forms that read like spam: what was written, why it was caught and what became of it.'))

@section('content')
    @if (session('status'))
        <div class="alert alert-success text-sm">
            {{ session('status') }}
            @if (session('status_url'))
                <a href="{{ session('status_url') }}" class="link">{{ __('Open') }}</a>
            @endif
        </div>
    @endif

    @if ($mode !== 'on')
        <div class="alert alert-info items-start text-sm">
            <x-icon name="{{ $mode === 'off' ? 'shield-off' : 'eye' }}" size="md" />
            <div>
                @if ($mode === 'off')
                    <strong>{{ __('The antispam is off.') }}</strong> {{ __('Messages are not read and nothing is added here.') }}
                @else
                    <strong>{{ __('Watching, not catching.') }}</strong> {{ __('Everything below went through as usual. Read it for a week, and if nothing of a customer\'s is here, switch the protection on.') }}
                @endif
                <a href="{{ route('admin.guard.antispam.rules') }}" class="link">{{ __('Rules and settings') }}</a>
            </div>
        </div>
    @endif

    @include('torgash.guard::admin.antispam._tabs', ['antispamTab' => $tab, 'antispamCounts' => $counts, 'antispamQuery' => $q])

    {{-- One Alpine root: the bulk bar and every row's box share `selected`. --}}
    <div class="card bg-base-100 border border-base-300" x-data="{ selected: [] }">
        <div class="card-body gap-4">
            <form method="GET" class="flex flex-wrap items-center gap-2">
                @if ($tab !== 'all')
                    <input type="hidden" name="tab" value="{{ $tab }}">
                @endif
                <label class="input input-sm grow min-w-48 gap-2">
                    <x-icon name="search" size="sm" class="opacity-50" />
                    <input type="search" name="q" value="{{ $q }}" class="grow" placeholder="{{ __('Text, name, phone or address…') }}">
                </label>
                @if ($q !== '')
                    <a href="{{ route('admin.guard.antispam.index', array_filter(['tab' => $tab === 'all' ? null : $tab])) }}" class="btn btn-ghost btn-sm">{{ __('Reset') }}</a>
                @endif
            </form>

            @if ($messages->isNotEmpty())
                <div class="min-h-12 flex items-center">
                    <p x-show="!selected.length" class="text-xs opacity-50">{{ __('Tick messages to act on several at once.') }}</p>
                    <form method="POST" action="{{ route('admin.guard.antispam.bulk') }}" x-show="selected.length" x-cloak
                          class="w-full flex flex-wrap items-center gap-2 bg-base-200 rounded-box p-2">
                        @csrf
                        <template x-for="id in selected" :key="id"><input type="hidden" name="ids[]" :value="id"></template>
                        <span class="text-sm px-1"><span x-text="selected.length"></span> {{ __('selected') }}</span>
                        <button name="action" value="clear" class="btn btn-sm gap-1.5"><x-icon name="circle-check" size="sm" /> {{ __('Not spam') }}</button>
                        <button name="action" value="delete" class="btn btn-sm btn-ghost text-error gap-1.5"><x-icon name="trash-2" size="sm" /> {{ __('Delete') }}</button>
                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="selected = @js(array_map('strval', $foundIds))">
                            {{ __('Select all :n found', ['n' => count($foundIds)]) }}
                        </button>
                        <button type="button" class="btn btn-ghost btn-sm ml-auto" x-on:click="selected = []">{{ __('Clear selection') }}</button>
                    </form>
                </div>

                <ul class="divide-y divide-base-300">
                    @foreach ($messages as $message)
                        <li class="py-4 first:pt-0 last:pb-0 flex gap-3" :class="selected.includes('{{ $message->id }}') && 'bg-primary/5'">
                            <input type="checkbox" class="checkbox checkbox-sm mt-0.5" value="{{ $message->id }}" x-model="selected" aria-label="#{{ $message->id }}">
                            <div class="flex-1 min-w-0 flex flex-col gap-2">
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                                    @if ($message->cleared_at)
                                        <span class="badge badge-sm badge-success">{{ __('Not spam') }}</span>
                                    @elseif ($message->verdict === 'spam')
                                        <span class="badge badge-sm badge-error">{{ __('Obvious spam') }}</span>
                                    @else
                                        <span class="badge badge-sm badge-warning">{{ __('Doubtful') }}</span>
                                    @endif
                                    <span class="font-medium">{{ $forms[$message->form] ?? $message->form }}</span>
                                    <span class="opacity-60" title="{{ $message->created_at->format('d.m.Y H:i:s') }}">{{ $message->created_at->format('d.m.Y H:i') }}</span>
                                    @if ($message->ip)
                                        <a href="{{ route('admin.guard.blocks.index', ['tab' => 'all', 'q' => $message->ip]) }}" class="link link-hover font-mono text-xs opacity-60">{{ $message->ip }}</a>
                                    @endif
                                    @if ($message->banned)
                                        <span class="badge badge-sm badge-ghost gap-1"><x-icon name="shield-ban" size="sm" /> {{ __('Banned') }}</span>
                                    @endif
                                    @if ($message->watched)
                                        <span class="badge badge-sm badge-ghost gap-1"><x-icon name="eye" size="sm" /> {{ __('Went through') }}</span>
                                    @endif
                                </div>

                                {{-- Text, never a link: a click on spam is what it is sent for. --}}
                                <dl class="text-sm flex flex-col gap-0.5">
                                    @foreach ($message->content as $line)
                                        <div class="break-words">
                                            <dt class="inline opacity-50">{{ $line['label'] }}:</dt>
                                            <dd class="inline whitespace-pre-line">{{ \Illuminate\Support\Str::limit($line['value'], 700) }}</dd>
                                        </div>
                                    @endforeach
                                </dl>

                                <div class="flex flex-wrap items-center gap-1.5 text-xs">
                                    @if ($message->marked_by)
                                        <span class="opacity-60">{{ __('Marked as spam by :who', ['who' => $message->marked_by]) }}</span>
                                    @else
                                        <span class="font-medium tabular-nums">{{ __(':n points', ['n' => $message->score]) }}</span>
                                        @foreach ($message->reasons as $reason)
                                            <span class="badge badge-sm badge-ghost h-auto py-0.5 whitespace-normal">{{ __($reason['label']) }}@if ($reason['found']): {{ $reason['found'] }}@endif <span class="opacity-60 tabular-nums">+{{ $reason['score'] }}</span></span>
                                        @endforeach
                                    @endif
                                </div>
                            </div>
                            <div class="shrink-0">
                                @if ($message->restored_url)
                                    <a href="{{ $message->restored_url }}" class="btn btn-ghost btn-sm">{{ __('Open') }}</a>
                                @elseif (! $message->cleared_at && ! $message->watched)
                                    <button type="submit" form="spam-one" formaction="{{ route('admin.guard.antispam.clear', $message) }}" class="btn btn-sm gap-1.5"
                                            title="{{ $message->restore ? __('Puts the message where it was sent and lets its author back in.') : __('Lets its author back in. This kind of message cannot be put back by itself: contact the person if they left a phone or an email.') }}">
                                        <x-icon name="circle-check" size="sm" /> {{ __('Not spam') }}
                                    </button>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>

                {{ $messages->links() }}
            @else
                <p class="text-sm opacity-60 py-6 text-center">{{ $q !== '' ? __('No message matches this search.') : __('Nothing here.') }}</p>
            @endif
        </div>
    </div>

    <form id="spam-one" method="POST" class="hidden">@csrf</form>
@endsection
