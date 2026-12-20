<?php

namespace Torgash\Catalog\Support;

use Illuminate\Support\Collection;
use Torgash\Catalog\Models\Category;

/**
 * Which categories a list of them leaves out because there is nothing in
 * them — one answer for the list beside the catalogue, the subcategories on a
 * category's page, the automatic menus, and (asked with a rule of its own)
 * the items of `torgash.menus`.
 *
 * The shop's rule is the setting `category_show_when`; a category may answer
 * for itself (`show_when`), and its own word beats the shop's and a menu
 * item's alike: "coming soon" stays while empty, a discontinued line goes when
 * the last one is sold.
 *
 * Only NAVIGATION asks this. The category's page opens by its address and
 * stays in the sitemap whatever the answer — a gap in supply must not cost the
 * shop a page the search engines know.
 *
 * Counted through the whole branch, for the products this visitor is shown.
 * And a category is kept while anything beneath it is shown by its own word:
 * hidden, it would take away the only way to that one.
 */
class CategoryVisibility
{
    public const RULES = ['always', 'listed', 'orderable', 'in_stock'];

    /** What a category may say for itself; null is the shop's rule. */
    public const OWN_RULES = ['always', 'listed', 'orderable'];

    public function __construct(
        protected CategoryTree $tree,
        protected CategoryCounts $counts,
    ) {}

    public function shopRule(): string
    {
        $rule = (string) setting('torgash.catalog', 'category_show_when');

        return in_array($rule, self::RULES, true) ? $rule : 'always';
    }

    /** The rule this category is judged by: its own, else the one given, else the shop's. */
    public function ruleFor(Category $category, ?string $rule = null): string
    {
        return $this->ownRule($category) ?? $rule ?? $this->shopRule();
    }

    /**
     * The categories a list should draw, in the order they came.
     *
     * @param  Collection<int, Category>  $categories
     * @return Collection<int, Category>
     */
    public function keep(Collection $categories): Collection
    {
        $hidden = $this->hidden($categories);

        return $hidden === [] ? $categories : $categories->reject(fn (Category $c) => isset($hidden[(int) $c->id]))->values();
    }

    /**
     * The ones to leave out, each with the rule that says so. One query per
     * rule in use — none at all where everything is always shown.
     *
     * @param  iterable<Category>  $categories
     * @param  string|null  $rule  instead of the shop's (a menu item's own)
     * @param  (callable(string, list<int>): array<int, int>)|null  $count  products by category id, when the caller has counted already
     * @return array<int, string> category id => rule
     */
    public function hidden(iterable $categories, ?string $rule = null, ?callable $count = null): array
    {
        $rule ??= $this->shopRule();
        $count ??= fn (string $by, array $ids): array => $this->counts->of($ids, $by);
        $asked = [];   // category id => its rule, for those that could be hidden
        $beneath = []; // category id => the ones under it with a word of their own
        $rules = [];   // rule => ids to count by it

        foreach ($categories as $category) {
            $id = (int) $category->id;
            $by = $this->ruleFor($category, $rule);

            if ($by === 'always') {
                continue;
            }

            $asked[$id] = $by;
            $rules[$by][$id] = $id;
        }

        if ($asked === []) {
            return [];
        }

        $spoken = $this->tree->all()->filter(fn (Category $c) => $this->ownRule($c) !== null && $c->isListed());

        foreach ($spoken as $category) {
            $above = array_filter($this->tree->ancestors((int) $category->id), fn (int $id) => isset($asked[$id]));

            if ($above === []) {
                continue;
            }

            $by = $this->ownRule($category);

            foreach ($above as $id) {
                $beneath[$id][(int) $category->id] = $by;
            }

            if ($by !== 'always') {
                $rules[$by][(int) $category->id] = (int) $category->id;
            }
        }

        $found = [];

        foreach ($rules as $by => $ids) {
            $found[$by] = $count($by, array_values($ids));
        }

        $passes = fn (int $id, string $by): bool => $by === 'always' || ($found[$by][$id] ?? 0) > 0;
        $hidden = [];

        foreach ($asked as $id => $by) {
            if ($passes($id, $by)) {
                continue;
            }

            foreach ($beneath[$id] ?? [] as $child => $childBy) {
                if ($passes($child, $childBy)) {
                    continue 2;
                }
            }

            $hidden[$id] = $by;
        }

        return $hidden;
    }

    /** Why a category is left out, for the admin's list. */
    public static function reason(string $rule): string
    {
        return match ($rule) {
            'orderable' => __('Out of the lists: nothing to buy'),
            'in_stock' => __('Out of the lists: nothing on the shelf'),
            default => __('Out of the lists: no products'),
        };
    }

    protected function ownRule(Category $category): ?string
    {
        $own = (string) ($category->show_when ?? '');

        return in_array($own, self::OWN_RULES, true) ? $own : null;
    }
}
