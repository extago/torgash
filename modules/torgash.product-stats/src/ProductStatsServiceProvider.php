<?php

namespace Torgash\ProductStats;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Torgash\Catalog\Models\Product;

/**
 * Product statistics (PLAN §75, stage 4): a chart and three numbers on the
 * product's card, reports of what moves, and a dashboard card.
 *
 * It reaches the catalogue only through hooks: asks for the popularity
 * history to be written (`catalog.popularity.history`, so "all time" shops
 * get a history the day the module goes in, and stop writing it the day it
 * goes out) and kept by day long enough (`catalog.popularity.keep_days`),
 * and adds a tab to the product form. It has no tables of its own and never
 * draws anything on the storefront.
 */
class ProductStatsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'can:admin.access', 'can:product-stats.view'])
            ->prefix('admin/product-stats')
            ->name('admin.product-stats.')
            ->group(dirname(__DIR__).'/routes-admin.php');

        hook_listen('catalog.popularity.history', fn () => true);
        hook_listen('catalog.popularity.keep_days', fn ($days) => max((int) $days, Stats::KEEP_DAYS));

        hook_listen('catalog.product.form_tabs', function (array $tabs, array $context) {
            $product = $context['product'] ?? null;

            if (! $product instanceof Product || ! $product->exists || ! auth()->user()?->can('product-stats.view')) {
                return $tabs;
            }

            $stats = app(Stats::class);
            $tabs[] = [
                'key' => 'product-stats',
                'label' => __('Statistics'),
                'html' => view('torgash.product-stats::admin.product-tab', [
                    'statsProduct' => $product,
                    'statsSeries' => $stats->series((int) $product->id),
                    'statsTotals' => $stats->totals((int) $product->id),
                    'statsSince' => $stats->startedOn(),
                ])->render(),
            ];

            return $tabs;
        });

        app(DashboardWidget::class)->register();
    }
}
