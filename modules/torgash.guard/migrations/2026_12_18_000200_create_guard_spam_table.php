<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Messages the antispam caught — or, while it only watches, would have.
 *
 * One row per MESSAGE, unlike the blocks beside it: what is asked of this list
 * is "was this one a customer", and that is answered by reading it. Growth is
 * bounded by `Antispam::MAX_ROWS` per client a day and by the days they are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        // An update undone by a restore leaves the table it made: the backup is
        // from before it and knows nothing to drop. Without this the same update
        // could not be installed a second time.
        Schema::dropIfExists('m_guard_spam');

        Schema::create('m_guard_spam', function (Blueprint $table) {
            $table->id();
            $table->string('form', 60);
            // hold (doubtful, kept) | spam
            $table->string('verdict', 10);
            $table->unsignedInteger('score');
            // [{rule, label, score, found}] as they stood that day: the rule
            // may be rewritten or removed tomorrow.
            $table->jsonb('reasons');
            // [{label, value}] — what was typed.
            $table->jsonb('content');
            // Everything the form needs to create the thing after all; null
            // when the form cannot (an order, a review with its marks).
            $table->jsonb('restore')->nullable();
            $table->char('text_hash', 40)->nullable()->index();
            $table->string('ip', 45)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            // The message went THROUGH: the antispam was only watching.
            $table->boolean('watched')->default(false);
            $table->boolean('banned')->default(false);
            // Who said so, when a person did ("This is spam").
            $table->string('marked_by')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->string('restored_url')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('m_guard_spam');
    }
};
