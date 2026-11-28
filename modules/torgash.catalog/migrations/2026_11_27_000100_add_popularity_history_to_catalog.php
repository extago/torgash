<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Popularity in time (PLAN §75): WHEN a product was chosen, not only how often.
 *
 * `popularity` stays the one column every sort reads; what it means is now a
 * mode (`popularity_mode`). Beside it:
 * - `popularity_bonus` — the shop's own push up or down, kept apart from what
 *   the visitors did so a nightly recount never erases it (it used to be typed
 *   straight over the number);
 * - `popularity_index` — 0–100, where the product stands among the shop's
 *   products, which reads the same in every mode (raw points under "fading"
 *   are a fraction of the points under "all time") — what a spreadsheet of the
 *   catalogue is read by.
 *
 * `m_catalog_popularity` is the history, written ONLY when a mode needs it:
 * `day` rows for the recent days, `month` rows folded from older ones, and one
 * `all` row per product holding what came before (the number carried over the
 * day history started, and months older than the shop keeps). A row exists
 * only for a product something happened to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('m_catalog_products', function (Blueprint $table) {
            $table->integer('popularity_bonus')->default(0);
            $table->smallInteger('popularity_index')->default(0);
        });

        Schema::create('m_catalog_popularity', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained('m_catalog_products')->cascadeOnDelete();
            $table->string('period', 5); // day | month | all
            $table->date('starts');
            $table->integer('views')->default(0);
            $table->integer('orders')->default(0);
            $table->integer('units')->default(0);
            $table->bigInteger('points')->default(0);

            $table->primary(['product_id', 'period', 'starts']);
            // Folding old days into months and months into the archive walks
            // the table by age.
            $table->index(['period', 'starts']);
        });

        // One archive row per product, whatever its date — what folding
        // months into it upserts on.
        DB::statement("CREATE UNIQUE INDEX m_catalog_popularity_all_unique ON m_catalog_popularity (product_id) WHERE period = 'all'");
    }

    public function down(): void
    {
        Schema::dropIfExists('m_catalog_popularity');

        Schema::table('m_catalog_products', function (Blueprint $table) {
            $table->dropColumn(['popularity_bonus', 'popularity_index']);
        });
    }
};
