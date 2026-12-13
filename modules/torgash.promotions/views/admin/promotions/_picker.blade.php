{{--
    A tier's chooser of categories / products / groups / payment methods:
    what is chosen reads as chips, what is not is SEARCHED in a list that
    opens under the field — never a multi-select printed as tall as the shop's
    category tree. Core's <x-admin.picker> does the same for a fixed field;
    this one lives inside the tiers' Alpine repeater, so its value is the
    row's own array (x-modelable) and its inputs' names follow the row when
    a tier moves.

    Every variable is prefixed: an @include inherits the caller's scope.
      $pickerKind    'category' | 'product' | 'usergroup' | 'payment'
      $pickerModel   the JS expression it is bound to (`row.ids`)
      $pickerName    the JS expression of the inputs' name
      $pickerSingle  one value (a string) rather than a list
      $pickerBranch  a chosen category stands for its whole branch, so the
                     list marks what it already covers
--}}
@php
    $pickerSingle = $pickerSingle ?? false;
    $pickerBranch = $pickerBranch ?? false;
@endphp
<div x-data="promoPicker({ kind: '{{ $pickerKind }}', single: {{ $pickerSingle ? 'true' : 'false' }}, branch: {{ $pickerBranch ? 'true' : 'false' }} })"
     x-modelable="value" x-model="{{ $pickerModel }}"
     class="relative flex flex-col gap-1.5" @click.outside="close()" @keydown.escape.stop="close()">

    @if ($pickerSingle)
        <input type="hidden" form="promotion-form" :name="{{ $pickerName }}" :value="ids[0] || ''">
    @else
        <template x-for="id in ids" :key="id">
            <input type="hidden" form="promotion-form" :name="{{ $pickerName }}" :value="id">
        </template>
    @endif

    <div class="flex flex-wrap gap-1.5" x-show="ids.length" x-cloak>
        <template x-for="id in ids" :key="id">
            <span class="badge badge-ghost h-auto min-h-7 py-1 gap-1 pr-1 max-w-full" :title="fullName(id)">
                <span class="truncate">
                    <span class="opacity-50" x-show="pathOf(id)" x-text="pathOf(id) + ' › '"></span><span x-text="labelOf(id)"></span>
                </span>
                <button type="button" class="btn btn-circle btn-ghost btn-xs min-h-0 h-5 w-5 shrink-0" @click="remove(id)" aria-label="{{ __('Remove') }}">
                    <x-icon name="x" size="sm" />
                </button>
            </span>
        </template>
    </div>

    <label class="input input-bordered w-full" x-show="!single || !ids.length">
        <x-icon name="search" size="sm" class="opacity-50" />
        <input type="text" x-model="search" x-ref="field" autocomplete="off"
               @focus="open = true" @click="open = true"
               @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)"
               @keydown.enter.prevent="pick(cursor)"
               :placeholder="kind === 'product' ? {{ \Illuminate\Support\Js::from(__('Start typing a SKU or a name')) }} : {{ \Illuminate\Support\Js::from(__('Search…')) }}">
        <span class="text-xs opacity-50 whitespace-nowrap" x-show="!single && ids.length" x-cloak x-text="{{ \Illuminate\Support\Js::from(__('Chosen')) }} + ': ' + ids.length"></span>
    </label>
    @if ($pickerSingle)
        <button type="button" class="link link-hover text-xs opacity-70 self-start" x-show="ids.length" x-cloak @click="change()">{{ __('Change') }}</button>
    @endif

    <ul x-show="open" x-cloak x-ref="list"
        class="absolute top-full left-0 z-30 mt-1 w-full min-w-72 bg-base-100 border border-base-300 rounded-box shadow-lg max-h-80 overflow-y-auto py-1">
        <template x-for="(option, i) in shown" :key="option.id">
            <li>
                <button type="button" @click="pick(i)" @mouseenter="cursor = i"
                        class="w-full text-left px-3 py-1.5 text-sm flex items-center gap-2"
                        :class="{ 'bg-base-200': cursor === i, 'opacity-50': covered(option) }"
                        :style="!search.trim() && option.depth ? `padding-left: ${0.75 + option.depth * 1.1}rem` : ''">
                    <span class="w-4 shrink-0 text-primary">
                        <x-icon name="check" size="sm" x-show="chosen(option.id) || covered(option)" x-cloak />
                    </span>
                    <span class="min-w-0 flex flex-col">
                        <span class="truncate" x-text="option.label"></span>
                        <span class="text-xs opacity-50 truncate" x-show="search.trim() && option.path" x-text="option.path"></span>
                    </span>
                    <span class="ml-auto text-xs opacity-50 whitespace-nowrap" x-show="option.note" x-text="option.note"></span>
                    <span class="ml-auto text-xs opacity-50 whitespace-nowrap" x-show="covered(option)" x-cloak>{{ __('In a chosen category') }}</span>
                </button>
            </li>
        </template>
        <li x-show="loading" class="px-3 py-2 text-sm opacity-50">{{ __('Searching…') }}</li>
        <li x-show="!loading && kind === 'product' && search.trim() === ''" class="px-3 py-2 text-sm opacity-50">{{ __('Start typing a SKU or a name') }}</li>
        <li x-show="!loading && shown.length === 0 && (kind !== 'product' || search.trim() !== '')" class="px-3 py-2 text-sm opacity-50">{{ __('No matches') }}</li>
    </ul>
</div>
