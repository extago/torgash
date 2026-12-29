@php
    use Torgash\Catalog\Models\Feature;
    use Torgash\Catalog\Models\Product;

    /*
     * One row of the Variations tab's table (_variants-table): a member of
     * the group with its name, SKU, answers on the axes, price and stock —
     * each a field once the row is open — and its status, a badge with a
     * menu. A click on dead space opens the row at the cell clicked.
     *
     * The table stands INSIDE the product's own form, so the fields belong
     * to a hidden sibling form (`form="variant-quick"`): saving the product
     * does not send them. They are gathered by row, the changed ones only,
     * by assets/variants-table.js; `data-field` is what each is called there.
     *
     * A characteristic's select is drawn with the one value it has; the
     * others wait in the table's <template> and are put in when the row
     * opens — fifty rows by four lists by two hundred values otherwise.
     *
     * No `id` on the row: HTMX pairs a swapped-in element with the old one of
     * the same id and, settling, puts its attributes back as they were drawn
     * — over the class Alpine has just given an open row.
     */
    $isThis = $variant->id === $product->id;
    $keptInstead = $variationInfo['duplicates'][$variant->id] ?? null;
    $keptProduct = $keptInstead ? $variationInfo['members']->firstWhere('id', $keptInstead) : null;
    $locked = hook_filter('catalog.product.stock_locked', false, ['product' => $variant]);
    $canManage = (bool) auth()->user()?->can('catalog.manage');
    $cardAxes = array_filter($variationAxes, fn ($axis) => $axis['feature']->variation_role !== Feature::ROLE_CHOICE);
    $cardOf = fn (int $id) => implode('|', array_map(fn ($axis) => $variationInfo['values'][$id][$axis['feature']->id]['key'] ?? '∅', $cardAxes));
    $sameCard = $cardAxes !== [] && $cardOf($variant->id) === $cardOf($product->id);
    $statusClass = match ($variant->status) {
        Product::STATUS_ACTIVE => 'badge-success',
        Product::STATUS_HIDDEN => 'badge-warning',
        default => 'badge-ghost',
    };
    $statusQuery = ['row' => 'variant', 'for' => $product->id, 'cols' => $variantCols];
    // A hidden or disabled member is dimmed CELL by cell, never the row:
    // the status menu hangs off the row, and an opacity on the row made
    // the menu see-through (the owner's screenshot, 2026-11-05).
    $dim = $variant->status !== Product::STATUS_ACTIVE ? 'opacity-60' : '';
@endphp
<tr data-variant="{{ $variant->id }}" data-status="{{ $variant->status }}"
    @if ($canManage)
        x-on:click="openAt($event, {{ $variant->id }})"
        x-on:keydown.enter="saveAt($event, {{ $variant->id }})"
        :class="{ 'is-editing': open[{{ $variant->id }}] }"
    @endif
    @class([
        'variant-row cursor-default',
        'is-this' => $isThis && ! $keptInstead,
        'is-same-card' => $sameCard && ! $isThis && ! $keptInstead,
        'is-duplicate' => $keptInstead,
    ])>
    <td class="{{ $dim }}">
        <span class="w-10 h-10 rounded-md bg-base-200 overflow-hidden flex items-center justify-center">
            @if ($variantImage = $variant->primaryImageUrl(80))
                <img src="{{ $variantImage }}" alt="" class="w-full h-full object-contain" loading="lazy">
            @else
                <x-icon name="image" size="sm" class="opacity-30" />
            @endif
        </span>
    </td>
    <td class="min-w-56 {{ $dim }}" data-sort="{{ $variant->t('name', $locale) }}">
        <div x-show="!open[{{ $variant->id }}]">
            @if ($isThis)
                <span class="font-medium me-1">{{ $variant->t('name', $locale) }}</span>
                <span class="badge badge-primary badge-sm align-middle">{{ __('this product') }}</span>
            @else
                <a href="{{ route('admin.catalog.products.edit', [$variant, 'tab' => 'variations']) }}" class="link link-hover">{{ $variant->t('name', $locale) }}</a>
            @endif
        </div>
        @if ($canManage)
            {{-- This language's own words; another language's show as the placeholder. --}}
            <textarea x-show="open[{{ $variant->id }}]" x-cloak form="variant-quick" data-field="name" rows="2"
                      placeholder="{{ $variant->t('name', $locale) }}" aria-label="{{ __('Name') }}"
                      class="textarea textarea-sm w-full min-h-0 leading-snug">{{ ((array) $variant->name)[$locale] ?? '' }}</textarea>
        @endif
        @if ($keptProduct)
            <div class="text-xs text-warning flex items-center gap-1 mt-0.5">
                <x-icon name="triangle-alert" size="sm" />
                {{ __('Not offered: the same answers as an older product,') }}
                <a href="{{ route('admin.catalog.products.edit', [$keptProduct, 'tab' => 'variations']) }}" class="link">{{ $keptProduct->sku }}</a>
            </div>
        @endif
        @if ($rowError)
            <div class="text-xs text-error mt-1 flex items-center gap-1">
                <x-icon name="triangle-alert" size="sm" /> {{ $rowError }}
            </div>
        @endif
    </td>
    <td class="font-mono text-xs {{ $dim }}" data-sort="{{ $variant->sku }}">
        <div class="h-8 flex items-center">
            <span x-show="!open[{{ $variant->id }}]">{{ $variant->sku }}</span>
            <input x-show="open[{{ $variant->id }}]" x-cloak form="variant-quick" data-field="sku" autocapitalize="off" autocorrect="off" spellcheck="false"
                   value="{{ $variant->sku }}" class="input input-sm font-mono w-full min-w-28" aria-label="{{ __('SKU') }}">
        </div>
    </td>
    @foreach ($variationAxes as $axis)
        @php
            $axisFeature = $axis['feature'];
            $axisAnswer = $variationInfo['values'][$variant->id][$axisFeature->id] ?? null;
            $axisChoice = $axisFeature->isChoiceType();
            // A typed word is the base language's own: another language only
            // translates it, on the product's Attributes tab.
            $axisEditable = $canManage && ($axisChoice || content_locale_is_base());
            $axisLabel = $axisAnswer['label'] ?? '';
        @endphp
        {{-- Sorted by the values' own order where the shop has set one, else
             by their words. --}}
        <td class="{{ $dim }}" data-sort="{{ $axisAnswer === null ? '' : (isset($axisOrdered[$axisFeature->id]) ? $axisAnswer['sort'] : $axisLabel) }}">
            <span @if ($axisEditable) x-show="!open[{{ $variant->id }}]" @endif class="inline-flex items-center gap-1.5">
                @if ($axisAnswer === null)
                    <span class="text-error text-xs" title="{{ __('Without this value the product cannot be chosen by it.') }}">—</span>
                @else
                    @if ($axisAnswer['swatch'])
                        <span class="h-3 w-3 shrink-0 rounded-full border border-black/15" style="background-color: {{ $axisAnswer['swatch'] }}"></span>
                    @endif
                    {{ $axisLabel }}
                @endif
            </span>
            @if ($axisEditable && $axisChoice)
                <select x-show="open[{{ $variant->id }}]" x-cloak form="variant-quick" data-field="features" data-feature="{{ $axisFeature->id }}"
                        data-word="{{ $axisLabel }}" x-on:change="reword($el)"
                        class="select select-sm w-full min-w-28" aria-label="{{ $axisFeature->t('name', $locale) }}">
                    @if ($axisAnswer === null)
                        <option value="" selected>— {{ __('not set') }} —</option>
                    @else
                        <option value="{{ substr($axisAnswer['key'], 1) }}" selected>{{ $axisLabel }}</option>
                    @endif
                </select>
            @elseif ($axisEditable)
                <input x-show="open[{{ $variant->id }}]" x-cloak form="variant-quick" data-field="features" data-feature="{{ $axisFeature->id }}"
                       data-word="{{ $axisLabel }}" x-on:change="reword($el)" type="{{ $axisFeature->input_type === 'number' ? 'number' : 'text' }}" step="any"
                       value="{{ $variant->featureAssignments->firstWhere('feature_id', $axisFeature->id)?->value_text }}"
                       class="input input-sm w-full min-w-24" aria-label="{{ $axisFeature->t('name', $locale) }}">
            @endif
        </td>
    @endforeach
    <td class="text-end tabular-nums whitespace-nowrap {{ $dim }}" data-sort="{{ $variant->price }}">
        <div class="h-8 flex items-center justify-end gap-1">
            {{-- Read in the admin's viewing currency, TYPED in the product's own
                 — the list's rule: a quick edit never moves a price through
                 an exchange rate. --}}
            <span x-show="!open[{{ $variant->id }}]">{{ $variant->adminPrice() }}</span>
            <input x-show="open[{{ $variant->id }}]" x-cloak form="variant-quick" type="number" step="{{ price_step() }}" min="0" data-field="price"
                   value="{{ price_input($variant->typedPrice()) }}" class="input input-sm w-26 text-end" aria-label="{{ __('Price') }}">
            @if ($variant->price_currency)
                <span x-show="open[{{ $variant->id }}]" x-cloak class="text-xs opacity-50">{{ $variant->price_currency }}</span>
            @endif
        </div>
    </td>
    <td class="text-end tabular-nums {{ $dim }}" data-sort="{{ $variant->stock }}">
        <div class="h-8 flex items-center justify-end">
            <span x-show="!open[{{ $variant->id }}]">{{ $variant->stock }}</span>
            @if ($locked)
                <span x-show="open[{{ $variant->id }}]" x-cloak class="text-xs opacity-60 flex items-center gap-1"
                      title="{{ __('Split across warehouses — edit it there instead.') }}">
                    {{ $variant->stock }} <x-icon name="lock" size="sm" class="opacity-50" />
                </span>
            @else
                <input x-show="open[{{ $variant->id }}]" x-cloak form="variant-quick" type="number" data-field="stock" value="{{ $variant->stock }}"
                       class="input input-sm w-20 text-end" aria-label="{{ __('Stock') }}">
            @endif
        </div>
    </td>
    <td data-sort="{{ array_search($variant->status, Product::STATUSES) }}">
        @unless ($canManage)
            <span class="badge {{ $statusClass }} badge-sm">{{ $variant->statusLabel() }}</span>
        @else
            <div class="dropdown dropdown-end">
                <div tabindex="0" role="button" class="badge {{ $statusClass }} badge-sm gap-1 cursor-pointer whitespace-nowrap">
                    {{ $variant->statusLabel() }}
                    <x-icon name="chevron-down" size="sm" />
                </div>
                <ul tabindex="0" class="dropdown-content menu menu-sm bg-base-100 rounded-box shadow-md w-40 mt-1 p-1 z-50 border border-base-300">
                    @foreach ([Product::STATUS_ACTIVE => __('Active'), Product::STATUS_HIDDEN => __('Hidden'), Product::STATUS_DISABLED => __('Disabled')] as $value => $label)
                        <li>
                            {{-- The status in the address and nothing from the
                                 form around (`hx-params="none"`). --}}
                            <button type="button" form="variant-quick"
                                    hx-patch="{{ route('admin.catalog.products.status', [$variant] + $statusQuery + ['status' => $value]) }}"
                                    hx-params="none" hx-target="#product-variants" hx-swap="outerHTML"
                                    @class(['font-semibold text-primary' => $variant->status === $value])>
                                {{ $label }}
                            </button>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endunless
    </td>
    <td class="text-end whitespace-nowrap">
        <div x-show="!open[{{ $variant->id }}]" class="h-8 flex items-center justify-end gap-1">
            @if ($variant->status !== Product::STATUS_DISABLED && $variant->slug)
                <a href="{{ route('catalog.product', $variant->slug) }}" target="_blank" rel="noopener"
                   class="btn btn-ghost btn-sm btn-square" title="{{ __('Preview') }}" aria-label="{{ __('Preview') }}">
                    <x-icon name="external-link" />
                </a>
            @endif
            @unless ($isThis)
                <a href="{{ route('admin.catalog.products.edit', [$variant, 'tab' => 'variations']) }}"
                   class="btn btn-ghost btn-sm btn-square" title="{{ __('Edit') }}" aria-label="{{ __('Edit') }}">
                    <x-icon name="pencil" />
                </a>
            @endunless
        </div>
        <div x-show="open[{{ $variant->id }}]" x-cloak class="h-8 flex items-center justify-end gap-1">
            <button type="button" class="btn btn-primary btn-sm btn-square" x-on:click="save([{{ $variant->id }}])" :disabled="busy"
                    title="{{ __('Save') }}" aria-label="{{ __('Save') }}">
                <x-icon name="check" />
            </button>
            <button type="button" class="btn btn-ghost btn-sm btn-square" x-on:click="cancel({{ $variant->id }})"
                    title="{{ __('Cancel') }}" aria-label="{{ __('Cancel') }}">
                <x-icon name="x" />
            </button>
        </div>
    </td>
</tr>
