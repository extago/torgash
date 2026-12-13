<?php

namespace Tests\Feature\Catalog;

use App\Core\Settings\SettingsManager;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Torgash\Catalog\Models\Category;
use Torgash\Catalog\Models\Label;
use Torgash\Catalog\Models\Product;
use Torgash\Catalog\Support\Labels;
use Torgash\Catalog\Support\PopularityHistory;
use Torgash\Checkout\Models\Order;

/**
 * Popularity in time (PLAN §75): WHEN a product was chosen.
 *
 * Pinned here is what the owner decided: "all time" is the default and keeps
 * no history at all; the other modes start a history and carry over what was
 * earned as one entry, so the mode can be switched both ways without losing
 * anything; the bonus is the shop's and no recount touches it; old history is
 * folded, never dropped; a mistake can be cleared.
 */
class PopularityHistoryTest extends TestCase
{
    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 6, 15)->setTime(12, 0));
        $this->category = Category::create(['name' => ['en' => 'Timed'], 'slug' => 'timed', 'enabled' => true]);

        // The catalogue on its own: the product statistics module, installed
        // in the test database, would keep the history written in any mode.
        hook_listen('catalog.popularity.history', fn () => false, 1000);
    }

    public function test_all_time_keeps_no_history(): void
    {
        $product = $this->product('HIS-1');

        $this->browse('http://localhost/product/his-1');
        $this->order($product);

        $this->assertSame(11, $product->fresh()->popularity);
        $this->assertSame(0, DB::table(PopularityHistory::TABLE)->count(), 'a shop that does not want history keeps no table');
    }

    public function test_switching_on_carries_over_and_back_loses_nothing(): void
    {
        $product = $this->product('HIS-2', ['popularity_bonus' => 5]);
        DB::table('m_catalog_products')->where('id', $product->id)->update(['popularity' => 105]);

        $this->mode('decay');

        $this->assertSame(100, (int) DB::table(PopularityHistory::TABLE)->where('product_id', $product->id)->where('period', 'all')->value('points'));
        $this->assertSame(105, $product->fresh()->popularity, 'carried over dated today: nothing has faded yet');

        // A view and an order under decay go into today's row, and the
        // column moves at once.
        $this->browse('http://localhost/product/his-2');
        $this->order($product);
        $this->assertSame(116, $product->fresh()->popularity);
        $this->assertSame(
            ['views' => 1, 'orders' => 1, 'units' => 2, 'points' => 11],
            (array) DB::table(PopularityHistory::TABLE)->where('product_id', $product->id)->where('period', 'day')
                ->first(['views', 'orders', 'units', 'points']),
        );

        // A half-life later every point is worth half; the bonus is not.
        $this->travel(30)->days();
        app(PopularityHistory::class)->nightly();
        $this->assertSame(61, $product->fresh()->popularity); // 111 / 2 = 55.5 → 56, + 5

        // Back to all time: everything ever earned, plus the bonus.
        $this->mode('total');
        $this->assertSame(116, $product->fresh()->popularity);

        // And on again: what was earned in between is carried over, once.
        DB::table('m_catalog_products')->where('id', $product->id)->increment('popularity', 4);
        $this->mode('window');
        $this->mode('decay');
        $this->assertSame(115, (int) DB::table(PopularityHistory::TABLE)->where('product_id', $product->id)->sum('points'));
    }

    public function test_a_window_counts_only_its_days(): void
    {
        $this->settings(['popularity_window' => 30]);
        $this->mode('window');
        $product = $this->product('HIS-3');

        app(PopularityHistory::class)->record([$product->id => ['points' => 7]]);
        $this->travel(20)->days();
        app(PopularityHistory::class)->record([$product->id => ['points' => 3]]);

        app(PopularityHistory::class)->recalculate();
        $this->assertSame(10, $product->fresh()->popularity);

        $this->travel(15)->days();
        app(PopularityHistory::class)->recalculate();
        $this->assertSame(3, $product->fresh()->popularity, 'the first day is 35 days old now');
    }

    /**
     * Seasonal: last year's weeks, looked at a little AHEAD, lift a product
     * before its season — and a shop that has grown scales them up.
     */
    public function test_seasonal_lifts_last_years_season_ahead_of_time(): void
    {
        $this->settings(['popularity_season_lead' => 14, 'popularity_season_weight' => 100, 'popularity_half_life' => 30]);
        $this->mode('seasonal');
        $tree = $this->product('HIS-9');
        $kite = $this->product('HIS-10');
        $history = app(PopularityHistory::class);

        // Last year: the tree sold in the first days of July (two weeks ahead
        // of today, 15 June), the kite in March. Nothing since.
        $this->travelTo(now()->setDate(2025, 7, 1));
        $history->record([$tree->id => ['points' => 40]]);
        $this->travelTo(now()->setDate(2025, 3, 1));
        $history->record([$kite->id => ['points' => 40]]);

        $this->travelTo(now()->setDate(2026, 6, 15));
        $history->recalculate();

        $this->assertSame(40, $tree->fresh()->popularity, 'its season is coming');
        $this->assertSame(0, $kite->fresh()->popularity, 'its season is long gone, and a year faded it to nothing');
        $this->assertSame(['2025-06-15', '2025-07-13'], $history->season());

        // The shop is twice as busy as a year ago: last year's season is
        // worth twice its points.
        $this->travelTo(now()->setDate(2025, 5, 1));
        $history->record([$kite->id => ['points' => 10]]);
        $this->travelTo(now()->setDate(2026, 5, 1));
        $history->record([$kite->id => ['points' => 20]]);
        $this->travelTo(now()->setDate(2026, 6, 15));

        $this->assertEqualsWithDelta(2.0, $history->seasonWeight(), 0.001);
        $history->recalculate();
        $this->assertSame(80, $tree->fresh()->popularity);
    }

    /** A month row that only touches the season counts by its share of days. */
    public function test_a_folded_month_counts_by_its_share_of_the_season(): void
    {
        $this->settings(['popularity_season_lead' => 0, 'popularity_season_weight' => 100, 'popularity_history_days' => 30]);
        $this->mode('seasonal');
        $product = $this->product('HIS-11');
        $history = app(PopularityHistory::class);

        // 30 points across June 2025, folded into its month: the season is
        // 1–29 June 2025 (15 June ± 14), 28 of the month's 30 days.
        $this->travelTo(now()->setDate(2025, 6, 10));
        $history->record([$product->id => ['points' => 30]]);
        $this->travelTo(now()->setDate(2026, 6, 15));
        $history->compact();
        $this->assertSame('month', DB::table(PopularityHistory::TABLE)->where('product_id', $product->id)->value('period'));

        $history->recalculate();
        $this->assertSame(28, $product->fresh()->popularity);
    }

    public function test_old_history_is_folded_not_dropped(): void
    {
        $this->settings(['popularity_history_days' => 30, 'popularity_history_years' => 1]);
        $this->mode('decay');
        $product = $this->product('HIS-4');
        $history = app(PopularityHistory::class);

        foreach ([[2024, 3, 10], [2026, 2, 1], [2026, 2, 20], [2026, 6, 10]] as [$y, $m, $d]) {
            $this->travelTo(now()->setDate($y, $m, $d));
            $history->record([$product->id => ['views' => 1, 'points' => 2]]);
        }

        $this->travelTo(now()->setDate(2026, 6, 15));
        $history->compact();

        $rows = DB::table(PopularityHistory::TABLE)->where('product_id', $product->id)
            ->orderBy('starts')->get(['period', 'starts', 'views', 'points'])
            ->map(fn ($row) => [$row->period, (string) $row->starts, $row->views, (int) $row->points])->all();

        $this->assertSame([
            ['all', '2024-03-01', 1, 2],
            ['month', '2026-02-01', 2, 4],
            ['day', '2026-06-10', 1, 2],
        ], $rows);

        $history->recalculate('total');
        $this->assertSame(8, $product->fresh()->popularity);
    }

    public function test_the_index_ranks_the_catalogue(): void
    {
        $low = $this->product('HIS-5');
        $mid = $this->product('HIS-6');
        $top = $this->product('HIS-7');
        DB::table('m_catalog_products')->update(['popularity' => 0]);
        DB::table('m_catalog_products')->where('id', $mid->id)->update(['popularity' => 50]);
        DB::table('m_catalog_products')->where('id', $top->id)->update(['popularity' => 900]);

        app(PopularityHistory::class)->index();

        $this->assertSame(100, $top->fresh()->popularity_index);
        $this->assertGreaterThan($low->fresh()->popularity_index, $mid->fresh()->popularity_index);
    }

    public function test_a_mistake_is_cleared_and_the_bonus_stays(): void
    {
        $this->mode('decay');
        $product = $this->product('HIS-8', ['popularity_bonus' => 20]);
        $this->order($product);
        $this->assertSame(30, $product->fresh()->popularity);

        $this->actingAs($this->staff([]))
            ->post('http://localhost/admin/catalog/products/'.$product->id.'/popularity/clear')
            ->assertForbidden();

        $this->actingAs($this->staff(['catalog.popularity.reset']))
            ->post('http://localhost/admin/catalog/products/'.$product->id.'/popularity/clear')
            ->assertRedirect();

        $this->assertSame(20, $product->fresh()->popularity);
        $this->assertSame(0, DB::table(PopularityHistory::TABLE)->where('product_id', $product->id)->count());
    }

    /**
     * "Bought 3 times in the last 30 days" (PLAN §75, stage 3): a label reads
     * ORDERS from the history — and under "all time" the label alone is what
     * makes the history be written, while the column keeps counting as ever.
     */
    public function test_a_label_counts_orders_over_a_period(): void
    {
        $hit = $this->product('HIS-12');
        $once = $this->product('HIS-13');
        $label = $this->label([['field' => 'orders', 'operator' => 'gte', 'value' => 3, 'days' => 30]]);

        $this->order($hit);
        $this->travel(10)->days();
        $this->order($hit);
        $this->order($hit);
        $this->order($once);

        $this->assertSame(30, $hit->fresh()->popularity, 'all time still counts every order');
        $this->assertSame([$hit->id], $this->labelled($label, [$hit, $once]));

        // The night does not recount "all time" from a history that began
        // only when the label did.
        DB::table('m_catalog_products')->where('id', $hit->id)->increment('popularity', 100);
        app(PopularityHistory::class)->nightly();
        $this->assertSame(130, $hit->fresh()->popularity);

        // The first order is 31 days old: two in the period, no longer a hit.
        $this->travel(21)->days();
        $this->assertSame([], $this->labelled($label, [$hit, $once]));
    }

    /** Beside a discount the label is worked out in PHP — the same answer, one query. */
    public function test_a_period_beside_a_discount_reads_the_same(): void
    {
        $hit = $this->product('HIS-14');
        $label = $this->label([
            ['field' => 'discount', 'operator' => 'gte', 'value' => 50],
            ['field' => 'orders', 'operator' => 'gte', 'value' => 2, 'days' => 7],
        ], 'any');

        $this->order($hit);
        $this->assertSame([], $this->labelled($label, [$hit]));
        $this->order($hit);
        $this->assertSame([$hit->id], $this->labelled($label, [$hit]));
    }

    /** A label looking 120 days back keeps 120 days as days, whatever the setting. */
    public function test_the_night_keeps_the_days_a_label_reads(): void
    {
        $this->settings(['popularity_history_days' => 30]);
        $product = $this->product('HIS-15');
        $this->label([['field' => 'orders', 'operator' => 'gte', 'value' => 1, 'days' => 120]]);

        $this->travelTo(now()->setDate(2026, 3, 1));
        app(PopularityHistory::class)->record([$product->id => ['orders' => 1]]);
        $this->travelTo(now()->setDate(2026, 6, 15));
        app(PopularityHistory::class)->compact();

        $this->assertSame('day', DB::table(PopularityHistory::TABLE)->where('product_id', $product->id)->value('period'));
    }

    public function test_the_label_form_keeps_the_period(): void
    {
        $this->actingAs(User::role('admin')->firstOrFail());

        $this->post('http://localhost/admin/catalog/labels', [
            'name' => 'Hit', 'name_for_admin' => 'Hit form', 'style' => 'text', 'color' => 'primary', 'enabled' => '1',
            'position_list' => 'top-left', 'position_detail' => 'top-left',
            'rules' => [['field' => 'orders', 'operator' => 'gte', 'value' => '3', 'days' => '9999']],
        ])->assertRedirect();

        $this->assertEquals( // jsonb keeps no key order
            [['field' => 'orders', 'operator' => 'gte', 'value' => '3', 'days' => Label::ORDERS_MAX_DAYS]],
            Label::where('name_for_admin', 'Hit form')->firstOrFail()->conditions['rules'],
        );
        $this->get('http://localhost/admin/catalog/labels/'.Label::where('name_for_admin', 'Hit form')->value('id').'/edit')
            ->assertOk()->assertSee('days, today included');
    }

    /** @param  list<array<string, mixed>>  $rules */
    protected function label(array $rules, string $match = 'all'): Label
    {
        $label = Label::create([
            'name' => ['en' => 'Hit'], 'name_for_admin' => 'Hit '.count($rules), 'color' => 'primary', 'enabled' => true,
            'conditions' => ['match' => $match, 'rules' => $rules],
        ]);
        app()->forgetInstance(Labels::class);

        return $label;
    }

    /** @param  list<Product>  $products  @return list<int> */
    protected function labelled(Label $label, array $products): array
    {
        app()->forgetInstance(Labels::class);
        $fresh = Product::whereIn('id', array_map(fn ($p) => $p->id, $products))->orderBy('id')->get();

        return collect(Label::forProducts($fresh))
            ->filter(fn ($labels) => collect($labels)->contains('id', $label->id))
            ->keys()->map(fn ($id) => (int) $id)->values()->all();
    }

    protected function mode(string $mode): void
    {
        $this->settings(['popularity_mode' => $mode]);
    }

    /** @param array<string, mixed> $values */
    protected function settings(array $values): void
    {
        foreach ($values as $key => $value) {
            app(SettingsManager::class)->set('torgash.catalog', $key, $value);
        }
    }

    protected function browse(string $url): void
    {
        $this->get($url, ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0'])->assertOk();
    }

    protected function order(Product $product): void
    {
        $order = Order::create([
            'customer_name' => 'Buyer', 'email' => 'buyer@example.test',
            'subtotal' => 200_00, 'total' => 200_00, 'status' => 'new',
            'items' => [['product_id' => $product->id, 'qty' => 2, 'price' => 100_00]],
        ]);

        hook_action('checkout.order_placed', ['order' => $order]);
    }

    /** @param list<string> $permissions */
    protected function staff(array $permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['admin.access', 'catalog.view', 'catalog.manage', ...$permissions]);

        return $user;
    }

    /** @param array<string, mixed> $extra */
    protected function product(string $sku, array $extra = []): Product
    {
        $product = Product::create([
            'sku' => $sku, 'name' => ['en' => $sku], 'slug' => strtolower($sku),
            'price' => 100_00, 'stock' => 5, 'status' => 'active',
        ] + $extra);
        $product->categories()->attach($this->category->id);

        return $product;
    }
}
