<?php

namespace Torgash\Catalog\Support;

use Illuminate\Support\Facades\DB;
use Torgash\Catalog\Models\Label;
use Torgash\Catalog\Models\Product;

/**
 * WHEN a product was chosen (PLAN §75) — the history behind `popularity` in
 * every mode but "all time".
 *
 * `popularity` stays the one indexed column the sort reads, so no listing ever
 * sums history. What it holds depends on `popularity_mode`:
 * - `total`  — every point ever (the old behaviour, and the default): no
 *   history is written at all, a shop that does not want it keeps no table;
 * - `window` — the points of the last `popularity_window` days;
 * - `decay`  — every point weighs `0.5 ^ (age / popularity_half_life)`, so
 *   last year's hit fades instead of falling off a cliff on day 31;
 * - `seasonal` — `decay`, plus what the product earned in the same weeks a
 *   year ago, looked at `popularity_season_lead` days AHEAD (in late November
 *   the shop already shows what sold in December — a season noticed once it
 *   has begun is noticed late) and scaled by how much the whole shop has grown
 *   since. No history a year back = nothing added, the mode is `decay`.
 * Live events still add their points to the column at once (a product that
 * took off this morning rises this morning); the night recounts it by the
 * mode, and that is what lets old points go. The shop's own push,
 * `popularity_bonus`, is added on top and never recounted.
 *
 * The history is kept like a round-robin archive: `day` rows for the last
 * `popularity_history_days`, `month` rows for `popularity_history_years`, and
 * one `all` row per product with whatever is older — folded, never dropped,
 * so switching back to "all time" loses nothing. The same `all` row receives
 * the number a product had when history started (`start()`): the mode can be
 * switched both ways, and neither way throws away what was earned.
 */
class PopularityHistory
{
    public const MODES = ['total', 'window', 'decay', 'seasonal'];

    /** Days either side of "a year ago + the lead" that count as the season. */
    public const SEASON_SPAN = 14;

    /** The shop's growth is measured over this many days, now against a year ago. */
    public const GROWTH_DAYS = 90;

    /** How far the growth may scale last year's season — one odd year must not decide it. */
    public const GROWTH_LIMITS = [0.25, 4.0];

    public const TABLE = 'm_catalog_popularity';

    public function mode(): string
    {
        $mode = (string) setting('torgash.catalog', 'popularity_mode', 'total');

        return in_array($mode, self::MODES, true) ? $mode : 'total';
    }

    /**
     * Is the history being written? Only what reads it asks for it: a mode
     * other than "all time", or a label put on by orders over a period
     * (PLAN §75, stage 3) — that one keeps "all time" counting as before and
     * only needs the days. The labels are the request's memo, already read
     * by any page that draws a card. A module that reads the history (the
     * product statistics) says so on `catalog.popularity.history`.
     */
    public function recording(): bool
    {
        return $this->recounts() || app(Labels::class)->askHistory()
            || (bool) hook_filter('catalog.popularity.history', false);
    }

    /** Does the column come from the history? Only a mode other than "all time". */
    public function recounts(): bool
    {
        return $this->mode() !== 'total';
    }

    /**
     * Today's events, added to today's rows. Rows are made only for products
     * that still exist (a product deleted while its page was open is not a
     * foreign-key error in a deferred write).
     *
     * @param  array<int, array{views?: int, orders?: int, units?: int, points?: int}>  $byProduct
     */
    public function record(array $byProduct): void
    {
        $values = [];
        $bindings = [];

        foreach ($byProduct as $id => $counts) {
            $values[] = '(?::bigint, ?::int, ?::int, ?::int, ?::bigint)';
            array_push($bindings, (int) $id, (int) ($counts['views'] ?? 0), (int) ($counts['orders'] ?? 0),
                (int) ($counts['units'] ?? 0), (int) ($counts['points'] ?? 0));
        }

        if ($values === []) {
            return;
        }

        $table = self::TABLE;

        DB::statement(
            "INSERT INTO {$table} (product_id, period, starts, views, orders, units, points)
             SELECT p.id, 'day', ?::date, v.views, v.orders, v.units, v.points
             FROM (VALUES ".implode(', ', $values).") AS v(id, views, orders, units, points)
             JOIN m_catalog_products p ON p.id = v.id
             ON CONFLICT (product_id, period, starts) DO UPDATE SET
                views = {$table}.views + EXCLUDED.views,
                orders = {$table}.orders + EXCLUDED.orders,
                units = {$table}.units + EXCLUDED.units,
                points = {$table}.points + EXCLUDED.points",
            [$this->today(), ...$bindings],
        );
    }

    /**
     * History starts (or starts again): whatever a product earned that the
     * history does not hold yet goes into its `all` row, dated today.
     *
     * The difference, not the number: run a second time it adds nothing, and
     * after a spell back in "all time" it adds exactly what was earned during
     * it. Must run BEFORE the first recount in a history mode — a recount
     * without it would reset every product to the few days already recorded.
     */
    public function start(): void
    {
        $table = self::TABLE;

        DB::statement(
            "INSERT INTO {$table} (product_id, period, starts, points)
             SELECT p.id, 'all', ?::date, p.popularity - p.popularity_bonus - COALESCE(h.points, 0)
             FROM m_catalog_products p
             LEFT JOIN (SELECT product_id, SUM(points) AS points FROM {$table} GROUP BY product_id) h ON h.product_id = p.id
             WHERE p.popularity - p.popularity_bonus - COALESCE(h.points, 0) <> 0
             ON CONFLICT (product_id) WHERE period = 'all' DO UPDATE SET points = {$table}.points + EXCLUDED.points",
            [$this->today()],
        );
    }

    /**
     * `popularity` = what the history says under `$mode` + the bonus.
     * Only rows that change are written: Postgres writes a new version of
     * every row an UPDATE touches, and a nightly rewrite of the whole
     * catalogue would be a nightly bloat of it.
     *
     * Never call it in `total` while nothing was recorded — the history is
     * then empty and the answer would be "nobody ever looked".
     *
     * @param  list<int>|null  $productIds  null = every product
     */
    public function recalculate(?string $mode = null, ?array $productIds = null): void
    {
        $mode ??= $this->mode();
        $table = self::TABLE;
        $today = $this->today();
        $mid = "CASE WHEN h.period = 'month' THEN h.starts + 14 ELSE h.starts END";

        [$score, $bindings] = match ($mode) {
            'window' => [
                "CASE WHEN {$mid} > ?::date - ?::int THEN h.points ELSE 0 END",
                [$today, max(1, (int) setting('torgash.catalog', 'popularity_window', 30))],
            ],
            'decay' => [
                // Halved every `half_life` days; an event dated in the future
                // (a clock moved back) weighs as today's, never more.
                $this->decayed($mid),
                [$today, $this->halfLife()],
            ],
            'seasonal' => (function () use ($mid, $today) {
                [$from, $to] = $this->season();

                return [
                    $this->decayed($mid).' + ?::float8 * h.points * '.$this->overlap('?::date', '?::date'),
                    [$today, $this->halfLife(), $this->seasonWeight(), $to, $from],
                ];
            })(),
            default => ['h.points', []],
        };

        $only = '';
        $ids = [];
        if ($productIds !== null) {
            if ($productIds === []) {
                return;
            }
            $ids = array_values(array_map('intval', $productIds));
            $only = ' AND p2.id IN ('.implode(',', array_fill(0, count($ids), '?')).')';
        }

        // Declared unseen like every popularity write; said here as well
        // because a statement this shape is not one the page cache parses
        // column by column.
        page_cache()->unseenWrite(fn () => DB::statement(
            "UPDATE m_catalog_products p SET popularity = x.v
             FROM (
                SELECT p2.id, LEAST(COALESCE(ROUND(s.score), 0) + p2.popularity_bonus, 2147483647)::int AS v
                FROM m_catalog_products p2
                LEFT JOIN (SELECT h.product_id, SUM({$score}) AS score FROM {$table} h GROUP BY h.product_id) s
                    ON s.product_id = p2.id
                WHERE TRUE{$only}
             ) x
             WHERE x.id = p.id AND p.popularity IS DISTINCT FROM x.v",
            [...$bindings, ...$ids],
        ));
    }

    /**
     * The weeks of last year that count as this season: a year ago, moved
     * ahead by the lead, ± SEASON_SPAN.
     *
     * @return array{0: string, 1: string} [from, to) as dates
     */
    public function season(): array
    {
        $lead = max(0, (int) setting('torgash.catalog', 'popularity_season_lead', 14));
        $centre = now()->startOfDay()->subYear()->addDays($lead);

        return [
            $centre->copy()->subDays(self::SEASON_SPAN)->toDateString(),
            $centre->copy()->addDays(self::SEASON_SPAN)->toDateString(),
        ];
    }

    /**
     * How much last year's season is worth now: the shop's weight for it
     * (percent) times how much the shop has grown — points of the last
     * GROWTH_DAYS against the same days a year ago. A shop twice as busy
     * would otherwise see last December's goods half as popular as they
     * were. Nothing a year back, or a history younger than that stretch = 1.
     */
    public function seasonWeight(): float
    {
        $weight = max(0, (int) setting('torgash.catalog', 'popularity_season_weight', 100)) / 100;

        if ($weight === 0.0) {
            return 0.0;
        }

        $today = now()->startOfDay();
        $sum = fn ($from, $to) => (float) DB::selectOne(
            'SELECT COALESCE(SUM(h.points * '.$this->overlap('?::date', '?::date').'), 0) AS points FROM '.self::TABLE." h WHERE h.period IN ('day', 'month')",
            [$to, $from],
        )->points;

        $thenFrom = $today->copy()->subYear()->subDays(self::GROWTH_DAYS)->toDateString();

        // Measured only once the history reaches back over the whole of last
        // year's stretch: in the first year after it was switched on that
        // stretch is partly before the history began, and a half-empty "then"
        // would make every shop look as if it had grown fourfold.
        $earliest = DB::table(self::TABLE)->whereIn('period', ['day', 'month'])->min('starts');

        if ($earliest === null || (string) $earliest > $thenFrom) {
            return $weight;
        }

        $now = $sum($today->copy()->subDays(self::GROWTH_DAYS)->toDateString(), $today->toDateString());
        $then = $sum($thenFrom, $today->copy()->subYear()->toDateString());

        $growth = $then > 0 ? $now / $then : 1.0;

        return $weight * min(max($growth, self::GROWTH_LIMITS[0]), self::GROWTH_LIMITS[1]);
    }

    protected function halfLife(): int
    {
        return max(1, (int) setting('torgash.catalog', 'popularity_half_life', 30));
    }

    /** A row's points halved every half-life (bindings: today, half-life). */
    protected function decayed(string $mid): string
    {
        return "h.points * power(0.5::float8, GREATEST(?::date - ({$mid}), 0)::float8 / ?::float8)";
    }

    /**
     * The share of a row that falls in [from, to): 1 for a day inside, a
     * fraction for a month that crosses the edge, 0 for the archive row,
     * which has no dates. Bindings in the order they appear: to, from.
     */
    protected function overlap(string $from, string $to): string
    {
        $end = "(CASE h.period WHEN 'day' THEN h.starts + 1 WHEN 'month' THEN (h.starts + interval '1 month')::date END)";

        return "COALESCE(GREATEST(0, LEAST({$end}, {$to}) - GREATEST(h.starts, {$from}))::float8 / ({$end} - h.starts), 0)";
    }

    /**
     * Old days into their months, old months into the archive row. One
     * transaction: a fold half done would count the same views twice.
     */
    public function compact(): void
    {
        $table = self::TABLE;
        // A label counting orders over N days needs those days as days.
        // So does a module reading it, which says how many on
        // `catalog.popularity.keep_days`.
        $days = max(7, (int) setting('torgash.catalog', 'popularity_history_days', 90), Label::longestOrdersPeriod());
        $days = max($days, (int) hook_filter('catalog.popularity.keep_days', $days));
        // A season is read a year back, and the growth two years back: those
        // months must still have their dates.
        $years = max($this->mode() === 'seasonal' ? 2 : 1, (int) setting('torgash.catalog', 'popularity_history_years', 3));
        $today = now()->startOfDay();

        DB::transaction(function () use ($table, $days, $years, $today) {
            DB::statement(
                "WITH moved AS (DELETE FROM {$table} WHERE period = 'day' AND starts < ?::date RETURNING *)
                 INSERT INTO {$table} (product_id, period, starts, views, orders, units, points)
                 SELECT product_id, 'month', date_trunc('month', starts)::date, SUM(views), SUM(orders), SUM(units), SUM(points)
                 FROM moved GROUP BY product_id, date_trunc('month', starts)
                 ON CONFLICT (product_id, period, starts) DO UPDATE SET
                    views = {$table}.views + EXCLUDED.views, orders = {$table}.orders + EXCLUDED.orders,
                    units = {$table}.units + EXCLUDED.units, points = {$table}.points + EXCLUDED.points",
                [$today->copy()->subDays($days)->toDateString()],
            );

            DB::statement(
                "WITH moved AS (DELETE FROM {$table} WHERE period = 'month' AND starts < ?::date RETURNING *)
                 INSERT INTO {$table} (product_id, period, starts, views, orders, units, points)
                 SELECT product_id, 'all', MAX(starts), SUM(views), SUM(orders), SUM(units), SUM(points)
                 FROM moved GROUP BY product_id
                 ON CONFLICT (product_id) WHERE period = 'all' DO UPDATE SET
                    views = {$table}.views + EXCLUDED.views, orders = {$table}.orders + EXCLUDED.orders,
                    units = {$table}.units + EXCLUDED.units, points = {$table}.points + EXCLUDED.points",
                [$today->copy()->startOfMonth()->subYears($years)->toDateString()],
            );
        });
    }

    /**
     * `popularity_index`: where each product stands among the shop's
     * products, 0–100 (100 = the most popular). Raw points are not comparable
     * between modes or shops; a rank is, which is what a spreadsheet of the
     * catalogue is read by.
     */
    public function index(): void
    {
        page_cache()->unseenWrite(fn () => DB::statement(
            'UPDATE m_catalog_products p SET popularity_index = x.i
             FROM (
                SELECT id, ROUND(100 * percent_rank() OVER (ORDER BY popularity))::smallint AS i
                FROM m_catalog_products WHERE deleted_at IS NULL
             ) x
             WHERE x.id = p.id AND p.popularity_index IS DISTINCT FROM x.i'
        ));
    }

    /**
     * The night's work: fold, recount by the mode, rank. In "all time" there
     * is nothing to recount — the column is the truth — but a history left
     * from an earlier mode is still folded, and the rank is still drawn.
     */
    public function nightly(): void
    {
        if (DB::table(self::TABLE)->exists()) {
            $this->compact();
        }

        if ($this->recounts()) {
            $this->recalculate();
        }

        $this->index();
    }

    /**
     * The mode was switched. Into a history mode: carry over what history
     * does not hold yet, then recount. Back to "all time": the column becomes
     * the sum of everything recorded, which `start()` made whole when the
     * history began.
     */
    public function switched(?string $from, ?string $to): void
    {
        $from = in_array($from, self::MODES, true) ? $from : 'total';
        $to = in_array($to, self::MODES, true) ? $to : 'total';

        if ($from === $to) {
            return;
        }

        DB::transaction(function () use ($from, $to) {
            if ($from === 'total') {
                $this->start();
            }

            $this->recalculate($to);
        });

        $this->index();
    }

    /**
     * Forget what visitors did with these products: their history goes, and
     * their popularity is the bonus alone. For a number earned by mistake —
     * test orders, a crawler that looked like a browser.
     *
     * Through the model, one by one, so the audit records who did it and the
     * previous number; the history rows go with one statement.
     *
     * @param  iterable<Product>  $products
     */
    public function clear(iterable $products): int
    {
        $count = 0;

        foreach ($products as $product) {
            DB::transaction(function () use ($product) {
                DB::table(self::TABLE)->where('product_id', $product->id)->delete();
                $product->popularity = (int) $product->popularity_bonus;
                $product->save();
            });
            $count++;
        }

        return $count;
    }

    /** The shop's date, which is what a "day" row means. */
    protected function today(): string
    {
        return now()->toDateString();
    }
}
