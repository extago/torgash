{{-- The Variations tab's group as a table, one member per row
     (_variant-row), with its head: what HTMX swaps whole after a change,
     because one answer changed can move a row to another card, make another
     row a duplicate, add a column or drop one. The state of the screen —
     which rows are open, what is typed in them, the sorting — lives in the
     section around it (assets/variants-table.js) and outlives the swap.

     Rows stand by CARD — the sizes of one colour together, a heading naming
     the card — when an axis is chosen on a card; the axes that make cards
     come first. A member's own card is tinted, the member itself more.

     `$product`, `$locale`, `$variantErrors` (product id => message) and
     `$variantColumns` (the characteristics whose column stays although it
     stopped differing — Variations::withColumns()). --}}
@php
    use Torgash\Catalog\Models\Feature;
    use Torgash\Catalog\Support\Variations;

    $variationInfo ??= app(Variations::class)->for($product, everyStatus: true);
    $variationAxes = Variations::axesForTable(Variations::withColumns($variationInfo, $variantColumns));
    $variationRows = Variations::tableRows($variationInfo, $variationAxes);
    $variantCanManage = (bool) auth()->user()?->can('catalog.manage');
    $variantCols = implode(',', array_map(fn ($axis) => $axis['feature']->id, $variationAxes));
    $isChosenOnCard = fn ($axis) => $axis['feature']->variation_role === Feature::ROLE_CHOICE;
    $variationByCard = collect($variationAxes)->contains($isChosenOnCard) && ! collect($variationAxes)->every($isChosenOnCard);

    // The values of the columns' lists, once for the whole table, and which
    // lists the shop has put in an order of their own.
    $axisValues = \Torgash\Catalog\Models\FeatureValue::query()
        ->whereIn('feature_id', array_map(fn ($axis) => $axis['feature']->id, $variationAxes))
        ->orderBy('sort')->orderBy('id')->get()->groupBy('feature_id');
    $axisOrdered = $axisValues->filter(fn ($values) => $values->unique('sort')->count() > 1)->map(fn () => true)->all();

    $variantHeads = [['name', __('Name'), ''], ['sku', 'SKU', '']];
    foreach ($variationAxes as $axis) {
        $variantHeads[] = ['f'.$axis['feature']->id, $axis['feature']->t('name', $locale), ''];
    }
    array_push($variantHeads, ['price', __('Price'), 'justify-end'], ['stock', __('Stock'), 'justify-end'], ['status', __('Status'), '']);
@endphp
<div id="product-variants" class="card-body gap-3" data-cols="{{ $variantCols }}">
    <div class="flex items-center justify-between gap-3 flex-wrap">
        <h3 class="font-semibold">{{ __('Products in this group') }} <span class="opacity-50 font-normal">{{ count($variationRows) }}</span></h3>
        <div class="flex items-center gap-2 flex-wrap">
            @if ($variationInfo['axes'] === [])
                <span class="text-xs text-warning">{{ __('No variation axis differs between them, so the storefront has nothing to switch.') }}</span>
            @endif
            <a href="{{ route('admin.catalog.products.index', ['q' => $product->variation_group]) }}" class="btn btn-ghost btn-sm gap-1.5" title="{{ __('The whole group in the products list — tick them there to change prices by a percent at once.') }}">
                <x-icon name="list" size="sm" /> {{ __('In the list') }}
            </a>
            @if ($variantCanManage)
                <button type="button" class="btn btn-sm gap-1.5" x-show="openCount < {{ count($variationRows) }}" x-on:click="openAll()">
                    <x-icon name="pencil" size="sm" /> {{ __('Edit all rows') }}
                </button>
                <button type="button" class="btn btn-ghost btn-sm" x-show="openCount > 1" x-cloak x-on:click="cancelAll()">{{ __('Cancel') }}</button>
                <button type="button" class="btn btn-primary btn-sm gap-1.5" x-show="openCount > 1" x-cloak :disabled="busy" x-on:click="save()">
                    <x-icon name="check" size="sm" /> {{ __('Save the rows') }} <span class="tabular-nums" x-text="openCount"></span>
                </button>
                <button type="button" class="btn btn-primary btn-sm gap-1.5" x-show="openCount < 2" x-on:click="document.getElementById('product-add-variations').showModal()">
                    <x-icon name="plus" size="sm" /> {{ __('Add variation') }}
                </button>
            @endif
        </div>
    </div>
    <p class="text-sm text-error flex items-center gap-1.5" x-show="failed" x-cloak role="alert">
        <x-icon name="triangle-alert" size="sm" /> {{ __('Not saved: the server did not answer. What you typed is still here — try again.') }}
    </p>
    <div class="overflow-x-auto admin-sticky-head admin-sticky-actions -mx-2">
        <table class="table table-sm">
            <thead>
                <tr>
                    <th class="w-12"></th>
                    @foreach ($variantHeads as [$headKey, $headLabel, $headSide])
                        <th :aria-sort="ariaSort('{{ $headKey }}')" data-head="{{ $headKey }}">
                            <button type="button" class="admin-sort {{ $headSide }}" x-on:click="sortBy('{{ $headKey }}')" title="{{ __('Sort by this column; a third click brings back the usual order.') }}">
                                <span>{{ $headLabel }}</span>
                                <x-icon name="chevrons-up-down" size="sm" class="admin-sort-none" />
                                <x-icon name="chevron-up" size="sm" class="admin-sort-asc" />
                                <x-icon name="chevron-down" size="sm" class="admin-sort-desc" />
                            </button>
                        </th>
                    @endforeach
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @php $lastCard = null; @endphp
                @foreach ($variationRows as $variationRow)
                    @if ($variationByCard && $variationRow['card'] !== $lastCard)
                        @php $lastCard = $variationRow['card']; @endphp
                        <tr class="variant-card-heading">
                            <td colspan="{{ 7 + count($variationAxes) }}" class="pt-3 pb-1 text-xs font-semibold uppercase tracking-wide opacity-60">
                                {{ $variationRow['cardLabel'] !== '' ? $variationRow['cardLabel'] : '—' }}
                            </td>
                        </tr>
                    @endif
                    @include('torgash.catalog::admin.products._variant-row', [
                        'variant' => $variationRow['product'],
                        'rowError' => $variantErrors[$variationRow['product']->id] ?? null,
                    ])
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($variantCanManage)
        @foreach ($variationAxes as $axis)
            @if ($axis['feature']->isChoiceType())
                <template data-variant-options="{{ $axis['feature']->id }}">
                    <option value="">— {{ __('not set') }} —</option>
                    @foreach ($axisValues[$axis['feature']->id] ?? [] as $axisValue)
                        <option value="{{ $axisValue->id }}">{{ $axisValue->display($locale) }}</option>
                    @endforeach
                </template>
            @endif
        @endforeach
    @endif
    <div class="text-xs opacity-60 flex flex-col gap-1">
        <p>
            {{ __('A hidden or disabled product stays in the group here but is not offered on the storefront.') }}
            @if ($variantCanManage)
                {{ __('Click a row to change it in place: the name, SKU, characteristics, price and stock. Enter saves, Esc cancels; the status switches from its badge.') }}
            @endif
        </p>
        @if ($variationAxes !== [])
            <p>
                {{ __('The values and their order are set on the characteristic:') }}
                @foreach ($variationAxes as $axis)
                    <a href="{{ route('admin.catalog.features.edit', $axis['feature']) }}" class="link">{{ $axis['feature']->t('name', $locale) }}</a>{{ $loop->last ? '' : ',' }}
                @endforeach
            </p>
        @endif
    </div>
</div>
