<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Claude features: per-folder switches, usage for the monthly budget, stories
 * (articles about the same event) and the per-user rating of each entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('folders', function (Blueprint $table) {
            $table->boolean('ai_enabled')->default(false);
            $table->boolean('digest_enabled')->default(false);
        });

        Schema::create('ai_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('model', 60);
            $table->unsignedInteger('input_tokens');
            $table->unsignedInteger('output_tokens');
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->decimal('cost_usd', 10, 6);
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
        });

        // Context for grouping only; the reader groups by user_entries.story_id.
        Schema::create('stories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('label', 120);
            $table->timestampTz('last_entry_at');
            $table->timestampsTz();

            $table->index(['user_id', 'last_entry_at']);
        });

        // user_entries is the big table: nullable columns without a default
        // only change the catalogue, the foreign key is not checked against
        // the (empty) column, and the indexes follow in the next migration
        // without a lock. Give up instead of queueing every reader behind us.
        DB::statement("SET LOCAL lock_timeout = '5s'");

        Schema::table('user_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('story_id')->nullable();
            $table->smallInteger('relevance')->nullable();
            $table->string('topic', 30)->nullable();
            $table->string('ai_summary', 300)->nullable();
            $table->timestampTz('enriched_at')->nullable();
        });

        DB::statement('ALTER TABLE user_entries ADD CONSTRAINT user_entries_story_id_foreign
            FOREIGN KEY (story_id) REFERENCES stories (id) ON DELETE SET NULL NOT VALID');
    }

    public function down(): void
    {
        Schema::table('user_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('story_id');
            $table->dropColumn(['relevance', 'topic', 'ai_summary', 'enriched_at']);
        });

        Schema::dropIfExists('stories');
        Schema::dropIfExists('ai_usages');

        Schema::table('folders', function (Blueprint $table) {
            $table->dropColumn(['ai_enabled', 'digest_enabled']);
        });
    }
};
