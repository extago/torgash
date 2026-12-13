<?php

namespace Tests\Feature\ProductStats;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Torgash\Catalog\Models\Category;
use Torgash\Catalog\Models\Product;
use Torgash\Catalog\Support\PopularityHistory;
use Torgash\ProductStats\Stats;

/**
 * Product statistics (PLAN §75, stage 4): it only reads the catalogue's
 * popularity history — and, installed, keeps it written under "all time"
 * and kept by day for 90 days.
 */
class ProductStatsTest extends TestCase
{
    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 6, 15)->setTime(12, 0));
        $this->category = Category::create(['name' => ['en' => 'Counted'], 'slug' => 'counted', 'enabled' => true]);
    }

    public function test_installed_it_keeps_the_history_written_under_all_time(): void
    {
        $product = $this->product('PS-1');

        $this->get('http://localhost/product/ps-1', ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0'])->assertOk();

        $this->assertSame('total', app(PopularityHistory::class)->mode());
        $this->assertSame(1, (int) DB::table(PopularityHistory::TABLE)->where('product_id', $product->id)->where('period', 'day')->value('views'));
    }

    public function test_the_night_keeps_ninety_days_as_days(): void
    {
        app(\App\Core\Settings\SettingsManager::class)->set('torgash.catalog', 'popularity_history_days', 30);
        $product = $this->product('PS-2');
        $this->record($product, 60, ['views' => 3]);

        app(PopularityHistory::class)->compact();

        $this->assertSame('day', DB::table(PopularityHistory::TABLE)->where('product_id', $product->id)->value('period'));
    }

    public function test_the_products_card_draws_its_days(): void
    {
        $product = $this->product('PS-3');
        $this->record($product, 0, ['views' => 20, 'orders' => 2, 'units' => 5]);
        $this->record($product, 10, ['views' => 10, 'orders' => 1, 'units' => 1]);

        $series = app(Stats::class)->series($product->id);
        $this->assertCount(90, $series, 'every day, the quiet ones too');
        $this->assertSame(['2026-06-15', 20, 2], [end($series)['date'], end($series)['views'], end($series)['orders']]);

        $totals = app(Stats::class)->totals($product->id);
        $this->assertSame([20, 2, 5], [$totals[7]['views'], $totals[7]['orders'], $totals[7]['units']]);
        $this->assertSame([30, 3], [$totals[30]['views'], $totals[30]['orders']]);
        $this->assertEqualsWithDelta(0.1, $totals[30]['conversion'], 0.0001);

        $this->actingAs(User::role('admin')->firstOrFail())
            ->get('http://localhost/admin/catalog/products/'.$product->id.'/edit')->assertOk()
            ->assertSee('<svg viewBox="0 0 900', false)
            ->assertSee(__('Views and orders by day, last 90 days'));

        // Without the right there is no tab at all.
        $this->actingAs($this->staff())
            ->get('http://localhost/admin/catalog/products/'.$product->id.'/edit')->assertOk()
            ->assertDontSee(__('Views and orders by day, last 90 days'));
    }

    public function test_rising_and_falling_compare_the_halves(): void
    {
        $up = $this->product('PS-4');
        $down = $this->product('PS-5');
        $still = $this->product('PS-6');
        $this->record($up, 40, ['points' => 5]);
        $this->record($up, 5, ['points' => 50]);
        $this->record($down, 40, ['points' => 30]);
        $this->record($down, 5, ['points' => 10]);
        $this->record($still, 40, ['points' => 7]);
        $this->record($still, 5, ['points' => 7]);

        $this->assertSame([$up->id], app(Stats::class)->moving(30, false)->pluck('id')->all());
        $this->assertSame([$down->id], app(Stats::class)->moving(30, true)->pluck('id')->all());
        $this->assertSame('+900%', Stats::growth(50, 5));
        $this->assertSame('−67%', Stats::growth(10, 30));

        $other = Category::create(['name' => ['en' => 'Elsewhere'], 'slug' => 'elsewhere', 'enabled' => true]);
        $this->assertSame([], app(Stats::class)->moving(30, false, $other->id)->pluck('id')->all());

        $this->actingAs(User::role('admin')->firstOrFail())
            ->get('http://localhost/admin/product-stats?report=falling&days=30')->assertOk()
            ->assertSee('PS-5')->assertDontSee('PS-4');
    }

    public function test_looked_at_and_not_bought(): void
    {
        $seller = $this->product('PS-7');
        $browsed = $this->product('PS-8');
        $rare = $this->product('PS-9');
        $this->record($seller, 3, ['views' => 50, 'orders' => 10]);
        $this->record($browsed, 3, ['views' => 60, 'orders' => 1]);
        $this->record($rare, 3, ['views' => 4]);

        $found = app(Stats::class)->unbought(30);

        $this->assertSame([$browsed->id], $found['query']->pluck('id')->all(), 'few views are not a verdict');
        $this->assertEqualsWithDelta(11 / 114, $found['conversion'], 0.0001);
    }

    public function test_stopped_selling(): void
    {
        $gone = $this->product('PS-10');
        $selling = $this->product('PS-11');
        $hidden = $this->product('PS-12', ['status' => 'disabled']);
        $this->record($gone, 80, ['orders' => 4]);
        $this->record($selling, 80, ['orders' => 4]);
        $this->record($selling, 2, ['orders' => 1]);
        $this->record($hidden, 80, ['orders' => 4]);

        $rows = app(Stats::class)->stopped(60)->get();

        $this->assertSame([$gone->id], $rows->pluck('id')->all());
        $this->assertSame('2026-03-27', substr((string) $rows[0]->last_order, 0, 10));

        $this->actingAs(User::role('admin')->firstOrFail())
            ->get('http://localhost/admin/product-stats?report=stopped')->assertOk()->assertSee('PS-10');
    }

    public function test_the_dashboard_shows_this_weeks_risers(): void
    {
        $up = $this->product('PS-13');
        $this->record($up, 1, ['views' => 9, 'points' => 9]);

        $this->actingAs(User::role('admin')->firstOrFail())
            ->get('http://localhost/admin')->assertOk()
            ->assertSee(__('Rising this week'))->assertSee('PS-13');
    }

    public function test_the_report_needs_its_right(): void
    {
        $this->actingAs($this->staff())->get('http://localhost/admin/product-stats')->assertForbidden();
    }

    /** @param array<string, int> $values */
    protected function record(Product $product, int $daysAgo, array $values): void
    {
        $now = now();
        $this->travelTo($now->copy()->subDays($daysAgo));
        app(PopularityHistory::class)->record([$product->id => $values]);
        $this->travelTo($now);
    }

    protected function staff(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['admin.access', 'catalog.view', 'catalog.manage']);

        return $user;
    }

    /** @param array<string, mixed> $extra */
    protected function product(string $sku, array $extra = []): Product
    {
        $product = Product::create($extra + [
            'sku' => $sku, 'name' => ['en' => $sku], 'slug' => strtolower($sku),
            'price' => 100_00, 'stock' => 5, 'status' => 'active',
        ]);
        $product->categories()->attach($this->category->id);

        return $product;
    }
}
