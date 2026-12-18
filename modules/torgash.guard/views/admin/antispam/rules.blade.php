@extends('admin.layout')

@section('title', __('Antispam'))
@section('title_hint', __('Every sign of spam adds points. From the lower number a message is doubtful, from the upper one it is spam.'))

{{--
    One form for the mode, the actions and the rules; everything that acts at
    once (a set, "back to default") is a button pointed at a form outside it.
--}}

@php
    $canSave = auth()->user()?->can('settings.manage');
    $ownRows = collect(old('own', $own))->values()->map(fn ($rule) => [
        'name' => (string) ($rule['name'] ?? ''),
        'type' => (string) ($rule['type'] ?? 'words'),
        'value' => (string) ($rule['value'] ?? ''),
        'score' => (int) ($rule['score'] ?? 50),
        // From the database a boolean; from a refused form, there or not there.
        'on' => old('own') === null ? (bool) ($rule['on'] ?? true) : isset($rule['on']),
    ])->all();
    $typedRules = old('rules');
@endphp

@section('content')
    @if (session('status'))
        <div class="alert alert-success text-sm">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-error text-sm">{{ $errors->first() }}</div>
    @endif

    @include('torgash.guard::admin.antispam._tabs', ['antispamTab' => 'rules'])

    {{-- Ready-made sets ------------------------------------------------- --}}
    <section class="card bg-base-100 border border-base-300">
        <div class="card-body gap-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="font-semibold">{{ __('Ready-made sets') }}</h2>
                    <p class="text-sm opacity-60">{{ __('A set replaces what is done with spam and the built-in rules. The mode, the forms and your own rules stay.') }}</p>
                </div>
                @if ($before && $canSave)
                    <button type="submit" form="antispam-act" formaction="{{ route('admin.guard.antispam.sets.undo') }}" class="btn btn-sm gap-1.5"
                            title="{{ __('What stood before the last set, :when', ['when' => \Illuminate\Support\Carbon::parse($before['at'])->format('d.m.Y H:i')]) }}">
                        <x-icon name="undo-2" size="sm" /> {{ __('Bring back what was before') }}
                    </button>
                @endif
            </div>
            <div class="grid gap-3 md:grid-cols-3">
                @foreach ($sets as $setKey => $set)
                    <div @class(['rounded-box border p-4 flex flex-col gap-2', 'border-primary' => $current === $setKey, 'border-base-300' => $current !== $setKey])>
                        <div class="flex items-center gap-2 font-medium"><x-icon :name="$set['icon']" size="md" /> {{ __($set['name']) }}</div>
                        <p class="text-sm opacity-70 grow">{{ __($set['about']) }}</p>
                        @if ($current === $setKey)
                            <span class="text-sm text-primary flex items-center gap-1.5 h-8"><x-icon name="check" size="sm" /> {{ __('In use now') }}</span>
                        @elseif ($canSave)
                            <button type="submit" form="antispam-act" formaction="{{ route('admin.guard.antispam.sets.apply', $setKey) }}" class="btn btn-sm self-start">{{ __('Apply') }}</button>
                        @endif
                    </div>
                @endforeach
            </div>

            @if ($canSave)
                <div class="flex flex-col gap-2">
                    @foreach ($saved as $savedKey => $set)
                        <div class="flex flex-wrap items-center gap-2 text-sm">
                            <x-icon name="bookmark" size="sm" class="opacity-50" />
                            <span class="font-medium">{{ $set['name'] }}</span>
                            <span class="opacity-50">{{ \Illuminate\Support\Carbon::parse($set['at'])->format('d.m.Y H:i') }}</span>
                            <button type="submit" form="antispam-act" formaction="{{ route('admin.guard.antispam.sets.apply', $savedKey) }}" class="btn btn-sm">{{ __('Apply') }}</button>
                            <button type="submit" form="antispam-forget" formaction="{{ route('admin.guard.antispam.sets.forget', $savedKey) }}" class="btn btn-ghost btn-sm btn-square text-error" title="{{ __('Delete') }}" aria-label="{{ __('Delete') }}">
                                <x-icon name="trash-2" size="sm" />
                            </button>
                        </div>
                    @endforeach
                    <form method="POST" action="{{ route('admin.guard.antispam.sets.remember') }}" class="flex flex-wrap items-center gap-2">
                        @csrf
                        <input type="text" name="name" required maxlength="80" class="input input-sm w-64" placeholder="{{ __('Name of your set') }}" aria-label="{{ __('Name of your set') }}">
                        <button class="btn btn-sm gap-1.5"><x-icon name="bookmark" size="sm" /> {{ __('Save the current one as a set') }}</button>
                        <span class="text-xs opacity-50">{{ __('With your own rules. Save the changes below first.') }}</span>
                    </form>
                </div>
            @endif
        </div>
    </section>

    <div class="grid gap-4 xl:grid-cols-[minmax(0,1fr)_22rem] items-start">
        <form method="POST" action="{{ route('admin.guard.antispam.save') }}" id="antispam-form" class="flex flex-col gap-4 min-w-0">
            @csrf
            @method('PUT')

            {{-- Mode and forms ------------------------------------------ --}}
            <section class="card bg-base-100 border border-base-300">
                <div class="card-body gap-4">
                    <h2 class="font-semibold">{{ __('Where and how it works') }}</h2>
                    <div class="flex flex-col gap-2">
                        @foreach ([
                            'off' => [__('Switched off'), __('Messages are not read.')],
                            'watch' => [__('Watch only'), __('Everything goes through; the list shows what would have been caught. Start with this.')],
                            'on' => [__('Protect'), __('Spam is handled as chosen below.')],
                        ] as $modeKey => [$modeLabel, $modeHelp])
                            <label class="flex items-start gap-3 cursor-pointer">
                                <input type="radio" name="mode" value="{{ $modeKey }}" class="radio radio-sm mt-0.5" @checked(old('mode', $mode) === $modeKey)>
                                <span><span class="font-medium">{{ $modeLabel }}</span> <span class="text-sm opacity-60">{{ $modeHelp }}</span></span>
                            </label>
                        @endforeach
                    </div>
                    <fieldset class="fieldset p-0">
                        <legend class="fieldset-legend">{{ __('Forms it reads') }}</legend>
                        <div class="flex flex-wrap gap-x-5 gap-y-2">
                            @foreach ($forms as $formKey => $formLabel)
                                <label class="flex items-center gap-2 text-sm cursor-pointer">
                                    <input type="checkbox" name="forms[]" value="{{ $formKey }}" class="checkbox checkbox-sm" @checked(in_array((string) $formKey, (array) old('forms', $covered), true))>
                                    {{ $formLabel }}
                                </label>
                            @endforeach
                        </div>
                        <p class="label whitespace-normal">{{ __('The checkout is never read: an order is not refused over the words in it. Neither are messages from staff.') }}</p>
                    </fieldset>
                </div>
            </section>

            {{-- What is done -------------------------------------------- --}}
            <section class="card bg-base-100 border border-base-300">
                <div class="card-body gap-4">
                    <h2 class="font-semibold">{{ __('What is done') }}</h2>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <fieldset class="fieldset p-0">
                            <legend class="fieldset-legend">{{ __('Doubtful from') }}</legend>
                            <label class="input w-full"><input type="number" name="hold" min="1" max="1000" required value="{{ old('hold', $actions['antispam_hold']) }}"> <span class="label">{{ __('points') }}</span></label>
                            <p class="label whitespace-normal">{{ __('Held in the list for you to read; the sender sees the usual thank-you. Works for enquiries and comments, other forms let such a message through.') }}</p>
                        </fieldset>
                        <fieldset class="fieldset p-0">
                            <legend class="fieldset-legend">{{ __('Spam from') }}</legend>
                            <label class="input w-full"><input type="number" name="spam" min="1" max="1000" required value="{{ old('spam', $actions['antispam_spam']) }}"> <span class="label">{{ __('points') }}</span></label>
                            <p class="label whitespace-normal">{{ __('Does not arrive, whatever the form.') }}</p>
                        </fieldset>
                    </div>

                    <fieldset class="fieldset p-0">
                        <legend class="fieldset-legend">{{ __('What the spammer is told') }}</legend>
                        <div class="flex flex-col gap-2 text-sm">
                            <label class="flex items-start gap-3 cursor-pointer">
                                <input type="radio" name="answer" value="silent" class="radio radio-sm" @checked(old('answer', $actions['antispam_answer']) === 'silent')>
                                <span>{{ __('"Thank you, accepted"') }} <span class="opacity-60">{{ __('A bot thinks it worked and does not look for a way round.') }}</span></span>
                            </label>
                            <label class="flex items-start gap-3 cursor-pointer">
                                <input type="radio" name="answer" value="notice" class="radio radio-sm" @checked(old('answer', $actions['antispam_answer']) === 'notice')>
                                <span>{{ __('"The spam protection stopped this message"') }} <span class="opacity-60">{{ __('A person caught by mistake knows to write differently.') }}</span></span>
                            </label>
                        </div>
                    </fieldset>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <fieldset class="fieldset p-0">
                            <legend class="fieldset-legend">{{ __('Ban the address') }}</legend>
                            @php $banAfter = (int) old('ban_after', $actions['antispam_ban_after']); @endphp
                            <select name="ban_after" class="select w-full">
                                <option value="0" @selected($banAfter === 0)>{{ __('Never') }}</option>
                                <option value="1" @selected($banAfter === 1)>{{ __('At once') }}</option>
                                @foreach (array_unique([2, 3, 5, 10, ...($banAfter > 1 ? [$banAfter] : [])]) as $times)
                                    <option value="{{ $times }}" @selected($banAfter === $times)>{{ __('After :n spam messages in a day', ['n' => $times]) }}</option>
                                @endforeach
                            </select>
                        </fieldset>
                        <fieldset class="fieldset p-0">
                            <legend class="fieldset-legend">{{ __('Ban for, hours') }}</legend>
                            <input type="number" name="ban_hours" min="1" max="720" required value="{{ old('ban_hours', $actions['antispam_ban_hours']) }}" class="input w-full">
                        </fieldset>
                    </div>
                    <p class="text-xs opacity-60">
                        {{ __('A banned address cannot open the shop at all. Mobile operators give one address to many people, so a ban may hit customers too. Signed-in customers are never banned.') }}
                        @if ($blockingOff)
                            <span class="text-error">{{ __('Blocking is switched off in the module settings, so nobody will be banned.') }}</span>
                        @endif
                    </p>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="flex items-start gap-3 cursor-pointer">
                            <input type="checkbox" name="keep" value="1" class="checkbox checkbox-sm mt-0.5" @checked(old('mode') === null ? $actions['antispam_keep'] : old('keep'))>
                            <span class="text-sm">{{ __('Keep what was caught') }}
                                <span class="block opacity-60">{{ __('Without it spam disappears for good and the doubtful is let through, so that no customer is lost.') }}</span>
                            </span>
                        </label>
                        <fieldset class="fieldset p-0">
                            <legend class="fieldset-legend">{{ __('Keep for, days') }}</legend>
                            <input type="number" name="keep_days" min="0" max="365" required value="{{ old('keep_days', $keepDays) }}" class="input w-full">
                            <p class="label">{{ __('0 keeps them for ever.') }}</p>
                        </fieldset>
                    </div>
                </div>
            </section>

            {{-- Built-in rules ------------------------------------------- --}}
            <section class="card bg-base-100 border border-base-300">
                <div class="card-body gap-2">
                    <h2 class="font-semibold">{{ __('Signs of spam') }}</h2>
                    <div class="divide-y divide-base-300">
                        @foreach ($built as $ruleKey => $rule)
                            @php
                                $ruleOn = $typedRules === null ? $rule['on'] : isset($typedRules[$ruleKey]['on']);
                                $ruleScore = $typedRules[$ruleKey]['score'] ?? $rule['score'];
                                $ruleValue = $typedRules[$ruleKey]['value'] ?? $rule['value'];
                            @endphp
                            <div id="rule-{{ $ruleKey }}" class="py-3 flex flex-col gap-2 scroll-mt-32" x-data="{ open: false }">
                                <div class="flex items-start gap-3">
                                    <input type="checkbox" name="rules[{{ $ruleKey }}][on]" value="1" class="toggle toggle-sm mt-0.5" @checked($ruleOn) aria-label="{{ __($rule['label']) }}">
                                    <div class="flex-1 min-w-0">
                                        <div class="font-medium text-sm">{{ __($rule['label']) }}</div>
                                        <div class="text-xs opacity-60">{{ __($rule['help']) }}</div>
                                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 mt-1 text-xs">
                                            @if ($rule['type'] !== 'check')
                                                <button type="button" class="link link-primary link-hover" x-on:click="open = ! open" :aria-expanded="open">
                                                    {{ __('Edit the list') }} ({{ count(\Torgash\Guard\Antispam\Rules::lines($rule['value'])) }})
                                                </button>
                                            @endif
                                            @if ($rule['changed'] && $canSave)
                                                <button type="submit" form="antispam-act" formaction="{{ route('admin.guard.antispam.reset', $ruleKey) }}" class="link link-hover opacity-70">{{ __('Changed by you. Back to default') }}</button>
                                            @endif
                                        </div>
                                    </div>
                                    <input type="number" name="rules[{{ $ruleKey }}][score]" min="0" max="1000" required value="{{ $ruleScore }}" class="input input-sm w-20 text-right tabular-nums" aria-label="{{ __('Points') }}: {{ __($rule['label']) }}" title="{{ __('Points') }}">
                                </div>
                                @if ($rule['type'] !== 'check')
                                    <textarea name="rules[{{ $ruleKey }}][value]" rows="8" x-show="open" x-cloak spellcheck="false"
                                              @class(['textarea w-full text-sm', 'font-mono' => $rule['type'] === 'patterns'])
                                              aria-label="{{ __($rule['label']) }}">{{ $ruleValue }}</textarea>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            {{-- The shop's own rules -------------------------------------- --}}
            <section class="card bg-base-100 border border-base-300" x-data="{ rows: @js($ownRows), next: {{ count($ownRows) }} }"
                     x-init="rows.forEach((row, i) => row.id = i)">
                <div class="card-body gap-4">
                    <div>
                        <h2 class="font-semibold">{{ __('Your own rules') }}</h2>
                        <p class="text-sm opacity-60">{{ __('Words, phrases or regular expressions, one per line. Any one of them adds the points, once per message.') }}</p>
                    </div>
                    <template x-for="(row, index) in rows" :key="row.id">
                        <div class="rounded-box border border-base-300 p-3 flex flex-col gap-3">
                            <div class="flex flex-wrap items-center gap-3">
                                <input type="checkbox" value="1" class="toggle toggle-sm" :name="`own[${index}][on]`" x-model="row.on" aria-label="{{ __('Switched on') }}">
                                <input type="text" maxlength="120" class="input input-sm grow min-w-40" :name="`own[${index}][name]`" x-model="row.name" placeholder="{{ __('What it catches') }}" aria-label="{{ __('What it catches') }}">
                                <select class="select select-sm w-auto" :name="`own[${index}][type]`" x-model="row.type" aria-label="{{ __('Kind of rule') }}">
                                    <option value="words">{{ __('Words and phrases') }}</option>
                                    <option value="patterns">{{ __('Regular expressions') }}</option>
                                </select>
                                <input type="number" min="0" max="1000" required class="input input-sm w-20 text-right tabular-nums" :name="`own[${index}][score]`" x-model="row.score" aria-label="{{ __('Points') }}" title="{{ __('Points') }}">
                                <button type="button" class="btn btn-ghost btn-sm btn-square text-error" x-on:click="rows.splice(index, 1)" title="{{ __('Delete') }}" aria-label="{{ __('Delete') }}"><x-icon name="trash-2" size="sm" /></button>
                            </div>
                            <textarea rows="4" spellcheck="false" class="textarea w-full text-sm" :class="row.type === 'patterns' && 'font-mono'" :name="`own[${index}][value]`" x-model="row.value" aria-label="{{ __('One per line') }}" placeholder="{{ __('One per line') }}"></textarea>
                        </div>
                    </template>
                    <button type="button" class="btn btn-sm self-start gap-1.5" x-on:click="rows.push({ id: next++, name: '', type: 'words', value: '', score: 50, on: true })">
                        <x-icon name="plus" size="sm" /> {{ __('Add a rule') }}
                    </button>
                </div>
            </section>

            @if ($canSave)
                <div class="sticky bottom-0 z-10 py-3 bg-base-200/95 backdrop-blur">
                    <button class="btn btn-primary">{{ __('Save') }}</button>
                </div>
            @endif
        </form>

        {{-- Try a message ------------------------------------------------- --}}
        <aside class="card bg-base-100 border border-base-300 xl:sticky xl:top-20">
            <form class="card-body gap-3" hx-post="{{ route('admin.guard.antispam.try') }}" hx-target="#antispam-tried">
                @csrf
                <h2 class="font-semibold">{{ __('Try a message') }}</h2>
                <p class="text-xs opacity-60">{{ __('Goes by the saved rules. Nothing is written down and nobody is banned.') }}</p>
                <input type="text" name="name" maxlength="190" class="input input-sm w-full" placeholder="{{ __('Your name') }}" aria-label="{{ __('Your name') }}">
                <textarea name="text" rows="5" maxlength="5000" class="textarea w-full text-sm" aria-label="{{ __('Message') }}">READ THE NEWS AND LATCH ONTO $50,000,000 PER MONTH OPPORTUNITIES https://telegra.ph/example</textarea>
                <button class="btn btn-sm gap-1.5 self-start"><x-icon name="flask-conical" size="sm" /> {{ __('Check it') }}</button>
                <div id="antispam-tried"></div>
            </form>
        </aside>
    </div>

    <form id="antispam-act" method="POST" class="hidden">@csrf</form>
    <form id="antispam-forget" method="POST" class="hidden" data-confirm="{{ __('Delete this set?') }}">@csrf @method('DELETE')</form>
@endsection
