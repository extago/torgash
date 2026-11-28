{{-- The product form's "Statistics" tab: the last 90 days drawn on the
     server as one SVG (views as a line, orders as bars under it, each on
     its own scale; a day's numbers in its tooltip), and the totals of 7, 30
     and 90 days. Nothing in it is posted with the form. --}}
@php
    $statsW = 900;
    $statsViewsH = 90;
    $statsOrdersH = 36;
    $statsGap = 8;
    $statsCount = max(1, count($statsSeries));
    $statsStep = $statsW / $statsCount;
    $statsMaxViews = max(1, max(array_column($statsSeries, 'views') ?: [0]));
    $statsMaxOrders = max(1, max(array_column($statsSeries, 'orders') ?: [0]));
    $statsLine = [];
    foreach ($statsSeries as $i => $day) {
        $statsLine[] = round(($i + 0.5) * $statsStep, 1).','.round($statsViewsH - $day['views'] / $statsMaxViews * ($statsViewsH - 4), 1);
    }
    $statsArea = '0,'.$statsViewsH.' '.implode(' ', $statsLine).' '.$statsW.','.$statsViewsH;
    $statsAny = array_sum(array_column($statsSeries, 'views')) + array_sum(array_column($statsSeries, 'orders')) > 0;
    $statsPercent = fn (?float $share) => $share === null ? '—' : rtrim(rtrim(number_format($share * 100, 1, ',', ''), '0'), ',').'%';
@endphp

<div class="flex flex-col gap-4">
    @if ($statsSince === null)
        <p class="text-sm opacity-70">{{ __('Nothing is recorded yet: the history is kept from the moment this module is installed, and the first views and orders appear here after they happen.') }}</p>
    @else
        <section class="card bg-base-100 border border-base-300">
            <div class="card-body gap-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="font-semibold">{{ __('Last 90 days') }}</h3>
                    <div class="flex items-center gap-4 text-xs">
                        <span class="inline-flex items-center gap-1.5"><span class="inline-block w-3 h-0.5 bg-primary"></span>{{ __('Views') }} <span class="opacity-60">({{ __('up to :count a day', ['count' => $statsMaxViews]) }})</span></span>
                        <span class="inline-flex items-center gap-1.5"><span class="inline-block w-2 h-2.5 bg-success"></span>{{ __('Orders') }} <span class="opacity-60">({{ __('up to :count a day', ['count' => $statsMaxOrders]) }})</span></span>
                    </div>
                </div>

                @if ($statsAny)
                    <svg viewBox="0 0 {{ $statsW }} {{ $statsViewsH + $statsGap + $statsOrdersH }}" preserveAspectRatio="none"
                         class="w-full h-36" role="img" aria-label="{{ __('Views and orders by day, last 90 days') }}">
                        <polygon points="{{ $statsArea }}" class="fill-primary/15" />
                        <polyline points="{{ implode(' ', $statsLine) }}" fill="none" stroke-width="2" vector-effect="non-scaling-stroke" class="stroke-primary" />
                        <line x1="0" x2="{{ $statsW }}" y1="{{ $statsViewsH + $statsGap + $statsOrdersH }}" y2="{{ $statsViewsH + $statsGap + $statsOrdersH }}" class="stroke-base-300" vector-effect="non-scaling-stroke" />
                        @foreach ($statsSeries as $i => $day)
                            @if ($day['orders'] > 0)
                                @php $statsBar = max(2, $day['orders'] / $statsMaxOrders * $statsOrdersH); @endphp
                                <rect x="{{ round($i * $statsStep + 1, 1) }}" width="{{ round(max(1, $statsStep - 2), 1) }}"
                                      y="{{ round($statsViewsH + $statsGap + $statsOrdersH - $statsBar, 1) }}" height="{{ round($statsBar, 1) }}" class="fill-success" />
                            @endif
                            <rect x="{{ round($i * $statsStep, 1) }}" width="{{ round($statsStep, 1) }}" y="0" height="{{ $statsViewsH + $statsGap + $statsOrdersH }}" fill="transparent"
                                  class="hover:fill-base-content/5"><title>{{ \Illuminate\Support\Carbon::parse($day['date'])->format('d.m.Y') }}: {{ __('views: :views · orders: :orders', ['views' => $day['views'], 'orders' => $day['orders']]) }}</title></rect>
                        @endforeach
                    </svg>
                    <div class="flex justify-between text-xs opacity-50 -mt-1">
                        <span>{{ \Illuminate\Support\Carbon::parse($statsSeries[0]['date'])->format('d.m') }}</span>
                        <span>{{ __('today') }}</span>
                    </div>
                @else
                    <p class="text-sm opacity-60">{{ __('No views or orders in these days.') }}</p>
                @endif
            </div>
        </section>

        <div class="overflow-x-auto">
            <table class="table table-sm admin-cards">
                <thead>
                    <tr>
                        <th>{{ __('Period') }}</th>
                        <th class="text-end">{{ __('Views') }}</th>
                        <th class="text-end">{{ __('Orders') }}</th>
                        <th class="text-end">{{ __('Units bought') }}</th>
                        <th class="text-end">{{ __('Conversion') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($statsTotals as $statsDays => $statsRow)
                        <tr>
                            <td data-cell="title">{{ __('last :count days', ['count' => $statsDays]) }}</td>
                            <td class="text-end tabular-nums" data-label="{{ __('Views') }}">{{ $statsRow['views'] }}</td>
                            <td class="text-end tabular-nums" data-label="{{ __('Orders') }}">{{ $statsRow['orders'] }}</td>
                            <td class="text-end tabular-nums" data-label="{{ __('Units bought') }}">{{ $statsRow['units'] }}</td>
                            <td class="text-end tabular-nums" data-label="{{ __('Conversion') }}">{{ $statsPercent($statsRow['conversion']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <p class="text-xs opacity-60">
            {{ __('A view is a person looking at the product page, once per visit, robots left out; an order counts once whatever the quantity, units are how many were bought. Conversion is the share of views that ended in an order.') }}
            @if ($statsSince->gt(now()->startOfDay()->subDays(89)))
                {{ __('The history is kept since :date.', ['date' => $statsSince->format('d.m.Y')]) }}
            @endif
        </p>
    @endif
</div>
