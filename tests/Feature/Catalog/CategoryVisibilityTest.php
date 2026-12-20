<?php

namespace Tests\Feature\Catalog;

use App\Core\Settings\SettingsManager;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Torgash\Catalog\Models\Category;
use Torgash\Catalog\Models\Product;
use Torgash\Catalog\Support\CategoryNav;
use Torgash\Catalog\Support\CategoryVisibility;
use Torgash\Menus\CategoryCounts;
use Torgash\Menus\MenuBuilder;
use Torgash\Menus\Models\Menu;

/**
 * Categories with nothing to show leave the lists by one rule — the shop's,
 * or the category's own — and never lose their page.
 */
class CategoryVisibilityTest extends TestCase
{
    protected Category $root;

    protected Category $live;

    protected Category $sold;

    protected Category $preorder;

    protected Category $empty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = $this->category('Root');
        $this->live = $this->category('Live', $this->root);
        $this->sold = $this->category('Sold', $this->root);
        $this->preorder = $this->category('Preorder', $this->root);
        $this->empty = $this->category('Empty', $this->root);

        $this->product('CV-LIVE', $this->live);
        $this->product('CV-SOLD', $this->sold, ['stock' => 0, 'availability_status' => 'out_of_stock']);
        $this->product('CV-PRE', $this->preorder, ['stock' => 0, 'availability_status' => 'preorder']);
    }

    public function test_the_shops_rule_decides_and_by_default_everything_is_shown(): void
    {
        $this->assertSame(['Live', 'Sold', 'Preorder', 'Empty'], $this->kept());

        $this->rule('listed');
        $this->assertSame(['Live', 'Sold', 'Preorder'], $this->kept());

        $this->rule('orderable');
        $this->assertSame(['Live', 'Preorder'], $this->kept());

        $this->rule('in_stock');
        $this->assertSame(['Live'], $this->kept());
    }

    public function test_nothing_is_counted_where_everything_is_always_shown(): void
    {
        $this->kept();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->kept();

        $this->assertSame([], DB::getQueryLog());
    }

    public function test_a_categorys_own_word_beats_the_shops_and_keeps_the_way_to_it(): void
    {
        $this->rule('orderable');
        $this->empty->update(['show_when' => 'always']);
        $this->live->update(['show_when' => 'listed']);
        $this->sold->update(['show_when' => 'listed']);
        $this->assertSame(['Live', 'Sold', 'Preorder', 'Empty'], $this->kept());

        $this->rule('always');
        $this->sold->update(['show_when' => 'orderable']);
        $this->assertNotContains('Sold', $this->kept());

        // An empty department with a "coming soon" line inside.
        $this->rule('orderable');
        $department = $this->category('Department');
        $soon = $this->category('Soon', $department);
        $this->assertArrayHasKey($department->id, app(CategoryVisibility::class)->hidden([$department]));
        $soon->update(['show_when' => 'always']);
        $this->assertSame([], app(CategoryVisibility::class)->hidden([$department]));
    }

    public function test_the_category_page_leaves_them_out_and_their_own_pages_still_open(): void
    {
        $this->rule('orderable');

        $page = $this->get('http://localhost/catalog/cv-root')->assertOk()->getContent();
        $this->assertStringContainsString('/catalog/cv-live', $page);
        $this->assertStringContainsString('/catalog/cv-preorder', $page);
        $this->assertStringNotContainsString('/catalog/cv-sold', $page);
        $this->assertStringNotContainsString('/catalog/cv-empty', $page);

        $this->get('http://localhost/catalog/cv-empty')->assertOk();
    }

    public function test_the_tree_keeps_the_way_up_from_an_empty_category(): void
    {
        $department = $this->category('Department');
        $inside = $this->category('Inside', $department);
        $this->rule('listed');

        $names = collect(app(CategoryNav::class)->rows($inside))->map(fn ($row) => $row['category']?->t('name'))->all();
        $this->assertContains('Department', $names);
        $this->assertContains('Inside', $names);

        $names = collect(app(CategoryNav::class)->rows($this->live))->map(fn ($row) => $row['category']?->t('name'))->all();
        $this->assertNotContains('Department', $names);
    }

    public function test_a_menu_item_follows_the_shops_rule_when_told_to_and_the_categorys_own_word_always(): void
    {
        $menu = Menu::create(['code' => 'cv-test', 'name' => ['en' => 'Test'], 'enabled' => true]);
        $item = $menu->items()->create(['kind' => 'category', 'source_category_id' => $this->root->id, 'name' => [], 'enabled' => true, 'sort' => 0,
            'options' => ['depth' => 1, 'show_when' => 'catalog']]);

        $this->assertSame(['Live', 'Sold', 'Preorder', 'Empty'], $this->menuKids());

        $this->rule('orderable');
        $this->assertSame(['Live', 'Preorder'], $this->menuKids());

        // An item set up before: its own rule stands, whatever the shop's is.
        $item->update(['options' => ['depth' => 1, 'show_when' => 'always']]);
        $this->assertSame(['Live', 'Sold', 'Preorder', 'Empty'], $this->menuKids());

        $this->sold->update(['show_when' => 'orderable']);
        $this->assertSame(['Live', 'Preorder', 'Empty'], $this->menuKids());
    }

    public function test_the_admin_sets_the_rule_and_the_list_says_why(): void
    {
        $this->actingAs(User::role('admin')->firstOrFail());
        $url = 'http://localhost/admin/catalog/categories/'.$this->sold->id;

        $this->put($url, ['name' => 'Sold', 'slug' => 'cv-sold', 'show_when' => 'orderable'])->assertRedirect();
        $this->assertSame('orderable', $this->sold->fresh()->show_when);

        $this->get('http://localhost/admin/catalog/categories?q=cv-')->assertOk()
            ->assertSee(CategoryVisibility::reason('orderable'))
            ->assertDontSee(CategoryVisibility::reason('listed'));

        $this->get($url.'/edit')->assertOk()->assertSee('name="show_when"', false);

        $this->put($url, ['name' => 'Sold', 'slug' => 'cv-sold'])->assertRedirect();
        $this->assertSame('orderable', $this->sold->fresh()->show_when, 'a client that never sends the field changes nothing');

        $this->put($url, ['name' => 'Sold', 'slug' => 'cv-sold', 'show_when' => ''])->assertRedirect();
        $this->assertNull($this->sold->fresh()->show_when);
    }

    public function test_the_old_checkbox_becomes_the_rule(): void
    {
        $migration = require base_path('modules/torgash.catalog/migrations/2026_12_19_000100_add_show_when_to_catalog_categories.php');
        $settings = app(SettingsManager::class);
        $settings->forget('torgash.catalog', 'category_show_when');
        $settings->set('torgash.catalog', 'category_nav_hide_empty', true);

        $migration->up();
        $settings->flush();

        $this->assertSame('listed', setting('torgash.catalog', 'category_show_when'));
        $this->assertFalse($settings->has('torgash.catalog', 'category_nav_hide_empty'));
    }

    protected function rule(string $rule): void
    {
        app(SettingsManager::class)->set('torgash.catalog', 'category_show_when', $rule);
    }

    /** @return list<string> */
    protected function kept(): array
    {
        return $this->names(app(CategoryVisibility::class)->keep(collect([$this->live, $this->sold, $this->preorder, $this->empty])));
    }

    /** @return list<string> */
    protected function names(Collection $categories): array
    {
        return $categories->map(fn (Category $c) => $c->t('name'))->values()->all();
    }

    /** @return list<string> */
    protected function menuKids(): array
    {
        Cache::flush();
        $this->app->forgetInstance(CategoryCounts::class);
        $this->app->forgetInstance(MenuBuilder::class);

        return array_map(fn ($node) => $node->label, app(MenuBuilder::class)->nodes('cv-test')[0]->children);
    }

    protected function category(string $name, ?Category $parent = null): Category
    {
        static $sort = 0;

        return Category::create(['name' => ['en' => $name], 'slug' => 'cv-'.strtolower($name), 'parent_id' => $parent?->id, 'enabled' => true, 'sort' => ++$sort]);
    }

    protected function product(string $sku, Category $category, array $attributes = []): Product
    {
        $product = Product::create($attributes + [
            'sku' => $sku, 'name' => ['en' => $sku], 'slug' => strtolower($sku),
            'price' => 100_00, 'stock' => 5, 'status' => 'active',
        ]);
        $product->categories()->attach($category->id);

        return $product;
    }
}
