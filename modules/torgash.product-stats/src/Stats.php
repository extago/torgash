<?php

namespace Torgash\ProductStats;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Torgash\Catalog\Support\CategoryTree;
use Torgash\Catalog\Support\PopularityHistory;

/**
 * What the popularity history says about products (PLAN §75, stage 4).
 *
 * Only reads: the history is the catalogue's, written by its own two events
 * (a person's view, an order), and this module only asks for it to be kept —
 * `catalog.popularity.history` while installed, and DAYS as days for
 * KEEP_DAYS (`catalog.popularity.keep_days`), so the chart and the
 * comparisons never land on a folded month.
 *
 * "Today" is one of the days everywhere, as in the catalogue's "last days
 * only": the last 30 days are `starts > today − 30`.
 */
class Stats
{
    /** Days the history keeps as days while this module is installed. */
    public const KEEP_DAYS = 90;

    /** The periods a comparison may be asked about: twice each must fit in KEEP_DAYS. */
    public const COMPARE_DAYS = [7, 14, 30];

    /** The periods a "looked at, not bought" may be asked about. */
    public const LOOK_DAYS = [7, 30, 90];

    /** How long without an order is "stopped selling". */
    public const QUIET_DAYS = [30, 60, 90];

    public const REPORTS = ['rising', 'falling', 'unbought', 'stopped'];

    /** "+40%", "−25%", or "new" when there was nothing before to compare with. */
    public static function growth(int $now, int $before): string
    {
        if ($before <= 0) {
            return $now > 0 ? __('new') : '0%';
        }

        $change = (int) round(($now - $before) / $before * 100);

        return ($change > 0 ? '+' : ($change < 0 ? '−' : '')).abs($change).'%';
    }

    protected function history(): Builder
    {
        return DB::table(PopularityHistory::TABLE);
    }

    protected function since(int $days): string
    {
        return now()->startOfDay()->subDays($days)->toDateString();
    }

    /** The first day the history holds anything for, or null: nothing recorded yet. */
    public function startedOn(): ?Carbon
    {
        $first = $this->history()->min('starts');

        return $first ? Carbon::parse($first) : null;
    }

    /**
     * One product's days, oldest first, a zero day included — a chart with
     * the quiet days left out draws a slope where there was none.
     *
     * @return list<array{date: string, views: int, orders: int, units: int}>
     */
    public function series(int $productId, int $days = self::KEEP_DAYS): array
    {
        $rows = $this->history()->where('product_id', $productId)->where('period', 'day')
            ->where('starts', '>', $this->since($days))
            ->get(['starts', 'views', 'orders', 'units'])
            ->keyBy(fn ($row) => substr((string) $row->starts, 0, 10));

        $out = [];
        for ($day = now()->startOfDay()->subDays($days - 1); $day->lte(now()); $day->addDay()) {
            $row = $rows[$day->toDateString()] ?? null;
            $out[] = [
                'date' => $day->toDateString(),
                'views' => (int) ($row->views ?? 0),
                'orders' => (int) ($row->orders ?? 0),
                'units' => (int) ($row->units ?? 0),
            ];
        }

        return $out;
    }

    /**
     * One product over each of $periods: views, orders, units and the share
     * of views that ended in an order — in one query.
     *
     * @param  list<int>  $periods
     * @return array<int, array{views: int, orders: int, units: int, conversion: ?float}>
     */
    public function totals(int $productId, array $periods = [7, 30, 90]): array
    {
        $select = [];
        $bindings = [];
        foreach ($periods as $days) {
            foreach (['views', 'orders', 'units'] as $column) {
                $select[] = "COALESCE(SUM({$column}) FILTER (WHERE starts > ?::date), 0) AS {$column}_{$days}";
                $bindings[] = $this->since($days);
            }
        }

        $row = $this->history()->where('product_id', $productId)->where('period', 'day')
            ->selectRaw(implode(', ', $select), $bindings)->first();

        $out = [];
        foreach ($periods as $days) {
            $views = (int) $row->{"views_{$days}"};
            $orders = (int) $row->{"orders_{$days}"};
            $out[$days] = [
                'views' => $views,
                'orders' => $orders,
                'units' => (int) $row->{"units_{$days}"},
                'conversion' => $views > 0 ? $orders / $views : null,
            ];
        }

        return $out;
    }

    /**
     * Selling more (or less): the shop's points of the last $days against the
     * $days before — points, because they are what the shop said a view and
     * an order are worth to it. Views and orders of both halves come along.
     */
    public function moving(int $days, bool $falling, ?int $categoryId = null): Builder
    {
        $mid = $this->since($days);
        $sums = $this->history()->where('period', 'day')->where('starts', '>', $this->since($days * 2))
            ->groupBy('product_id')
            ->selectRaw('product_id,
                COALESCE(SUM(points) FILTER (WHERE starts > ?::date), 0) AS points_now,
                COALESCE(SUM(points) FILTER (WHERE starts <= ?::date), 0) AS points_before,
                COALESCE(SUM(views) FILTER (WHERE starts > ?::date), 0) AS views_now,
                COALESCE(SUM(views) FILTER (WHERE starts <= ?::date), 0) AS views_before,
                COALESCE(SUM(orders) FILTER (WHERE starts > ?::date), 0) AS orders_now,
                COALESCE(SUM(orders) FILTER (WHERE starts <= ?::date), 0) AS orders_before', array_fill(0, 6, $mid));

        return $this->products($sums, $categoryId)
            ->addSelect('s.points_now', 's.points_before', 's.views_now', 's.views_before', 's.orders_now', 's.orders_before')
            ->whereColumn('s.points_now', $falling ? '<' : '>', 's.points_before')
            ->orderByRaw($falling ? 's.points_before - s.points_now DESC' : 's.points_now - s.points_before DESC')
            ->orderBy('p.id');
    }

    /**
     * Looked at, not bought: among the products viewed at least as much as an
     * average viewed one (and not under MIN_VIEWS — three views say nothing),
     * those whose views end in an order less often than the shop's on average.
     */
    public const MIN_VIEWS = 10;

    /** @return array{query: Builder, conversion: float, views: int} */
    public function unbought(int $days, ?int $categoryId = null): array
    {
        $average = $this->history()->where('period', 'day')->where('starts', '>', $this->since($days))
            ->where('views', '>', 0)
            ->selectRaw('COALESCE(SUM(views), 0) AS views, COALESCE(SUM(orders), 0) AS orders, COUNT(DISTINCT product_id) AS products')
            ->first();

        $conversion = $average->views > 0 ? $average->orders / $average->views : 0.0;
        $threshold = max(self::MIN_VIEWS, $average->products > 0 ? (int) ceil($average->views / $average->products) : 0);

        $sums = $this->history()->where('period', 'day')->where('starts', '>', $this->since($days))
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(views) AS views, SUM(orders) AS orders')
            ->havingRaw('SUM(views) >= ?', [$threshold])
            ->havingRaw('SUM(orders)::float8 < SUM(views) * ?::float8', [$conversion])
            ->when($conversion == 0.0, fn ($q) => $q->havingRaw('SUM(orders) = 0'));

        return [
            'query' => $this->products($sums, $categoryId)->addSelect('s.views', 's.orders')
                ->orderByDesc('s.views')->orderBy('p.id'),
            'conversion' => $conversion,
            'views' => $threshold,
        ];
    }

    /**
     * Stopped selling: ordered before, not once in the last $days — products
     * still on sale only, a hidden one not selling is no news. Every row of
     * the history counts as "before", the folded ones too.
     */
    public function stopped(int $days, ?int $categoryId = null): Builder
    {
        $since = $this->since($days);
        $sums = $this->history()->groupBy('product_id')
            ->selectRaw("product_id, SUM(orders) AS orders,
                MAX(CASE WHEN period = 'day' THEN starts ELSE starts + 14 END) FILTER (WHERE orders > 0) AS last_order")
            ->havingRaw('SUM(orders) > 0')
            ->havingRaw('COALESCE(SUM(orders) FILTER (WHERE starts > ?::date), 0) = 0', [$since]);

        return $this->products($sums, $categoryId)->addSelect('s.orders', 's.last_order')
            ->where('p.status', 'active')
            ->orderByDesc('s.orders')->orderBy('p.id');
    }

    /** Products beside their sums, deleted ones left out, a category's subtree when asked. */
    protected function products(Builder $sums, ?int $categoryId): Builder
    {
        return DB::table('m_catalog_products as p')
            ->joinSub($sums, 's', 's.product_id', '=', 'p.id')
            ->whereNull('p.deleted_at')
            ->when($categoryId, fn (Builder $q) => $q->whereExists(fn (Builder $e) => $e
                ->from('m_catalog_category_product as cp')->whereColumn('cp.product_id', 'p.id')
                ->whereIn('cp.category_id', app(CategoryTree::class)->descendants($categoryId))))
            ->select('p.id', 'p.name', 'p.sku', 'p.status');
    }
}
