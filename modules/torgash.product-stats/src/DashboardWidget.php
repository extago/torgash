<?php

namespace Torgash\ProductStats;

/**
 * "Rising this week" on the admin dashboard: the shop's views and
 * orders of the last 7 days, and the products whose points grew most against
 * the 7 days before.
 */
class DashboardWidget
{
    public function register(): void
    {
        hook_listen('core.admin.dashboard.widgets', function (array $widgets) {
            $widgets[] = [
                'key' => 'product-stats.rising',
                'title' => 'Rising this week',
                'icon' => 'trending-up',
                'size' => 'third',
                'position' => 48,
                'can' => 'product-stats.view',
                'link' => ['url' => route('admin.product-stats.index'), 'label' => 'Product statistics'],
                'render' => fn () => $this->render(),
            ];

            return $widgets;
        });
    }

    protected function render(): string
    {
        $stats = app(Stats::class);
        $week = $stats->moving(7, false)->limit(5)->get();
        $totals = \Illuminate\Support\Facades\DB::table(\Torgash\Catalog\Support\PopularityHistory::TABLE)
            ->where('period', 'day')->where('starts', '>', now()->startOfDay()->subDays(7)->toDateString())
            ->selectRaw('COALESCE(SUM(views), 0) AS views, COALESCE(SUM(orders), 0) AS orders')->first();

        return view('admin.dashboard.list', [
            'stats' => [
                ['label' => __('views in 7 days'), 'value' => number_format((int) $totals->views, 0, '', ' ')],
                ['label' => __('product orders in 7 days'), 'value' => number_format((int) $totals->orders, 0, '', ' ')],
            ],
            'rows' => $week->map(fn ($row) => [
                'label' => pick_translation(json_decode($row->name, true)) ?? $row->sku,
                'hint' => __('views: :views · orders: :orders', ['views' => $row->views_now, 'orders' => $row->orders_now]),
                'url' => route('admin.catalog.products.edit', $row->id),
                'value' => Stats::growth((int) $row->points_now, (int) $row->points_before),
                'tone' => 'good',
            ])->all(),
            'empty' => __('Nothing is rising against the week before.'),
        ])->render();
    }
}
