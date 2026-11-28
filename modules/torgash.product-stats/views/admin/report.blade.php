@extends('admin.layout')

@section('title', __('Product statistics'))
@section('title_hint', __('Views and orders of products by day, from the popularity history: a view is a person looking at the product page (once per visit, robots left out), an order counts once whatever the quantity. Rising and falling compare the shop\'s points of the last days with the same number of days before.'))

@php
    $statsTabs = [
        'rising' => __('Rising'),
        'falling' => __('Falling'),
        'unbought' => __('Looked at, not bought'),
        'stopped' => __('Stopped selling'),
    ];
    $statsName = fn ($row) => pick_translation(json_decode((string) $row->name, true)) ?: '#'.$row->id;
    $statsPercent = fn (?float $share) => $share === null ? '—' : rtrim(rtrim(number_format($share * 100, 1, ',', ''), '0'), ',').'%';
@endphp

@section('content')
    <div class="admin-tabs-row">
        <nav class="admin-tabs" aria-label="{{ __('Product statistics') }}">
            @foreach ($statsTabs as $tabKey => $tabLabel)
                <a href="{{ route('admin.product-stats.index', array_filter(['report' => $tabKey, 'category' => $categoryId])) }}"
                   @class(['admin-tab', 'is-active' => $report === $tabKey])>{{ $tabLabel }}</a>
            @endforeach
        </nav>
    </div>

    <div class="card bg-base-100 border border-base-300">
        <div class="card-body gap-4">
            <form method="GET" class="flex flex-wrap items-center gap-2">
                <input type="hidden" name="report" value="{{ $report }}">
                <select name="days" class="select select-sm select-bordered w-auto" aria-label="{{ __('Period') }}">
                    @foreach ($choices as $choice)
                        <option value="{{ $choice }}" @selected($choice === $days)>
                            {{ $report === 'stopped' ? __('no orders for :count days', ['count' => $choice]) : __('last :count days', ['count' => $choice]) }}
                        </option>
                    @endforeach
                </select>
                <select name="category" class="select select-sm select-bordered w-auto max-w-72" aria-label="{{ __('Category') }}">
                    <option value="">{{ __('All categories') }}</option>
                    @foreach ($categories as $catId => $catLabel)
                        <option value="{{ $catId }}" @selected((int) $catId === $categoryId)>{{ $catLabel }}</option>
                    @endforeach
                </select>
                <button class="btn btn-sm">{{ __('Show') }}</button>
            </form>

            <p class="text-sm opacity-70">
                @switch($report)
                    @case('rising')
                        {{ __('The shop\'s points of the last :days days against the :days days before, most grown first.', ['days' => $days]) }}
                        @break
                    @case('falling')
                        {{ __('The shop\'s points of the last :days days against the :days days before, most lost first.', ['days' => $days]) }}
                        @break
                    @case('unbought')
                        {{ __('Viewed at least :views times in :days days, and a view ends in an order less often than the shop\'s :share on average.', ['views' => $minViews, 'days' => $days, 'share' => $statsPercent($conversion)]) }}
                        @break
                    @case('stopped')
                        {{ __('On sale, ordered before, and not once in the last :days days. Most ordered first.', ['days' => $days]) }}
                        @break
                @endswitch
            </p>

            @if ($since === null)
                <div class="alert alert-info text-sm"><x-icon name="info" size="sm" /><span>{{ __('Nothing is recorded yet: the history is kept from the moment this module is installed, and the first views and orders appear here after they happen.') }}</span></div>
            @elseif ($young)
                <div class="alert alert-info text-sm"><x-icon name="info" size="sm" /><span>{{ __('The history is kept since :date, so this report sees only part of its period.', ['date' => $since->format('d.m.Y')]) }}</span></div>
            @endif

            @if ($rows->isEmpty())
                <div class="text-center py-12 opacity-60">{{ __('No such products.') }}</div>
            @else
                <div class="overflow-x-auto">
                    <table class="table table-sm admin-cards">
                        <thead>
                            <tr>
                                <th>{{ __('Product') }}</th>
                                @if (in_array($report, ['rising', 'falling'], true))
                                    <th class="text-end">{{ __('Views') }}</th>
                                    <th class="text-end">{{ __('Orders') }}</th>
                                    <th class="text-end">{{ __('Popularity points') }}</th>
                                    <th class="text-end">{{ __('Difference') }}</th>
                                @elseif ($report === 'unbought')
                                    <th class="text-end">{{ __('Views') }}</th>
                                    <th class="text-end">{{ __('Orders') }}</th>
                                    <th class="text-end">{{ __('Conversion') }}</th>
                                @else
                                    <th class="text-end">{{ __('Orders before') }}</th>
                                    <th class="text-end">{{ __('Last order') }}</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr class="hover:bg-base-200/50">
                                    <td data-cell="title">
                                        <a href="{{ route('admin.catalog.products.edit', $row->id) }}" class="font-medium link link-hover">{{ $statsName($row) }}</a>
                                        @if ($row->sku)
                                            <div class="text-xs opacity-50">{{ $row->sku }}</div>
                                        @endif
                                    </td>
                                    @if (in_array($report, ['rising', 'falling'], true))
                                        <td class="text-end tabular-nums whitespace-nowrap" data-label="{{ __('Views') }}">{{ $row->views_before }} → {{ $row->views_now }}</td>
                                        <td class="text-end tabular-nums whitespace-nowrap" data-label="{{ __('Orders') }}">{{ $row->orders_before }} → {{ $row->orders_now }}</td>
                                        <td class="text-end tabular-nums whitespace-nowrap" data-label="{{ __('Popularity points') }}">{{ $row->points_before }} → {{ $row->points_now }}</td>
                                        <td @class(['text-end tabular-nums font-medium', 'text-success' => $report === 'rising', 'text-error' => $report === 'falling']) data-label="{{ __('Difference') }}">
                                            {{ \Torgash\ProductStats\Stats::growth((int) $row->points_now, (int) $row->points_before) }}
                                        </td>
                                    @elseif ($report === 'unbought')
                                        <td class="text-end tabular-nums" data-label="{{ __('Views') }}">{{ $row->views }}</td>
                                        <td class="text-end tabular-nums" data-label="{{ __('Orders') }}">{{ $row->orders }}</td>
                                        <td class="text-end tabular-nums" data-label="{{ __('Conversion') }}">{{ $statsPercent($row->views > 0 ? $row->orders / $row->views : null) }}</td>
                                    @else
                                        <td class="text-end tabular-nums" data-label="{{ __('Orders before') }}">{{ $row->orders }}</td>
                                        <td class="text-end tabular-nums whitespace-nowrap" data-label="{{ __('Last order') }}">{{ $row->last_order ? \Illuminate\Support\Carbon::parse($row->last_order)->format('d.m.Y') : '—' }}</td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{ $rows->links() }}
            @endif
        </div>
    </div>
@endsection
