<?php

namespace Torgash\Catalog\Support;

use Illuminate\Support\Facades\DB;
use Torgash\Catalog\Models\Category;
use Torgash\Catalog\Models\Product;
use Torgash\Catalog\Stock\AvailabilityStatuses;

/**
 * How many products the visitor is shown in each of these categories — the
 * list beside the catalogue (CategoryNav) and the tiles of a category's
 * subcategories ask the same question, so it is answered once, here.
 *
 * Counts are the visitor's: `Product::listed()` (a closed assortment hides
 * goods, and a number that counts them promises a grid that is not there),
 * and a category counts its whole subtree, like the listing it links to —
 * DISTINCT, because a product filed in two leaves of one branch is one
 * product. One query, however many categories.
 *
 * And CARDS, not rows: where a characteristic is chosen on the card
 * (VariationCards), the sizes of one colour are one card in the grid, so they
 * are one in the number too — a "12" over a grid of four is a promise broken.
 */
class CategoryCounts
{
    /**
     * @param  iterable<Category|int>  $categories
     * @param  string  $rule  `listed`, or only what is `orderable` / `in_stock` (CategoryVisibility)
     * @return array<int, int>  category id => products; a category with none is absent
     */
    public function of(iterable $categories, string $rule = 'listed'): array
    {
        [$owners, $members] = self::subtrees($categories);

        if ($owners === []) {
            return [];
        }

        $cards = app(VariationCards::class)->inUse();
        $products = Product::listed()->select('m_catalog_products.id');

        match ($rule) {
            'orderable' => app(AvailabilityStatuses::class)->applyOrderable($products),
            'in_stock' => app(AvailabilityStatuses::class)->applyInStock($products),
            default => null,
        };

        return DB::query()
            ->fromRaw('unnest(?::bigint[], ?::bigint[]) as nav(owner, member)', [
                '{'.implode(',', $owners).'}',
                '{'.implode(',', $members).'}',
            ])
            ->join('m_catalog_category_product as cp', 'cp.category_id', '=', 'nav.member')
            ->whereIn('cp.product_id', $products->toBase())
            ->when($cards, fn ($query) => $query->join('m_catalog_products as card', 'card.id', '=', 'cp.product_id'))
            ->groupBy('nav.owner')
            ->selectRaw('nav.owner, count(distinct '.($cards ? VariationCards::keySql('card') : 'cp.product_id').') as n')
            ->pluck('n', 'owner')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /** How many cards the visitor is shown in the whole catalogue — the "All products" row. */
    public function all(): int
    {
        if (! app(VariationCards::class)->inUse()) {
            return Product::listed()->count();
        }

        return (int) Product::listed()->toBase()->selectRaw('count(distinct '.VariationCards::keySql().') as n')->value('n');
    }

    /**
     * Each category paired with every category of its subtree, itself
     * included — the two arrays a query unnests side by side.
     *
     * @param  iterable<Category|int>  $categories
     * @return array{0: list<int>, 1: list<int>}
     */
    public static function subtrees(iterable $categories): array
    {
        $tree = app(CategoryTree::class);
        $owners = [];
        $members = [];

        foreach ($categories as $category) {
            $id = $category instanceof Category ? (int) $category->id : (int) $category;

            foreach ($tree->descendants($id) as $member) {
                $owners[] = $id;
                $members[] = (int) $member;
            }
        }

        return [$owners, $members];
    }
}
