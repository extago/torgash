<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a category with nothing to show leaves the lists (CategoryVisibility):
 * NULL is the shop's rule, the setting `category_show_when`.
 *
 * That setting takes the place of `category_nav_hide_empty`, which knew one
 * answer and one list: ticked is "when it has products at all", unticked is
 * "always" — written out, since a storefront's "no" may be overriding the
 * shop's "yes".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('m_catalog_categories', 'show_when')) {
            Schema::table('m_catalog_categories', function (Blueprint $table) {
                $table->string('show_when', 16)->nullable();
            });
        }

        $this->move('category_nav_hide_empty', 'category_show_when', fn ($old) => filter_var($old, FILTER_VALIDATE_BOOL) ? 'listed' : 'always');
    }

    public function down(): void
    {
        $this->move('category_show_when', 'category_nav_hide_empty', fn ($new) => $new !== 'always');

        Schema::table('m_catalog_categories', function (Blueprint $table) {
            $table->dropColumn('show_when');
        });
    }

    protected function move(string $from, string $to, callable $convert): void
    {
        $rows = DB::table('settings')->where(['module' => 'torgash.catalog', 'key' => $from])->get(['storefront_id', 'value']);

        foreach ($rows as $row) {
            DB::table('settings')->updateOrInsert(
                ['module' => 'torgash.catalog', 'key' => $to, 'storefront_id' => $row->storefront_id],
                ['value' => json_encode($convert(json_decode((string) $row->value, true)))],
            );
        }

        DB::table('settings')->where(['module' => 'torgash.catalog', 'key' => $from])->delete();
    }
};
