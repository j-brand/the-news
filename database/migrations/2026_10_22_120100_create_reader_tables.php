<?php

use App\Support\Postgres;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Core reader schema. `feeds` and `entries` are global (one fetch serves every
 * subscriber); everything else is scoped by `user_id`.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('folders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedInteger('position')->default(0);
            $table->timestampsTz();

            $table->unique(['user_id', 'name']);
        });

        Schema::create('feeds', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20)->default('rss');
            $table->text('url');
            $table->char('url_hash', 64)->unique();
            $table->text('site_url')->nullable();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->text('icon_url')->nullable();
            $table->jsonb('source_config')->default('{}');

            // Conditional GET + scheduling
            $table->string('etag')->nullable();
            $table->string('last_modified')->nullable();
            $table->timestampTz('last_fetched_at')->nullable();
            $table->timestampTz('last_success_at')->nullable();
            $table->timestampTz('next_check_at')->nullable();
            $table->unsignedInteger('check_interval_min')->default(60);
            $table->unsignedInteger('min_interval_min')->nullable();

            // Health
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->string('health', 10)->default('ok');
            $table->text('last_error')->nullable();
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->decimal('entries_per_day', 8, 2)->default(0);
            $table->timestampTz('disabled_at')->nullable();

            $table->timestampsTz();
        });
        DB::statement('CREATE INDEX feeds_due_index ON feeds (next_check_at) WHERE disabled_at IS NULL');

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('feed_id')->constrained()->cascadeOnDelete();
            $table->foreignId('folder_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title_override')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('fetch_full_text')->default(false);
            $table->unsignedInteger('retention_days')->nullable();
            $table->string('view_mode', 20)->nullable();
            $table->jsonb('options')->default('{}');
            $table->timestampsTz();

            $table->unique(['user_id', 'feed_id']);
            $table->index('feed_id');
        });

        Schema::create('entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('feed_id')->constrained()->cascadeOnDelete();
            $table->text('guid');
            $table->char('guid_hash', 64);
            $table->text('url')->nullable();
            $table->char('url_hash', 64)->nullable();
            $table->text('title')->nullable();
            $table->char('title_norm_hash', 64)->nullable();
            $table->string('author')->nullable();
            $table->text('content_html')->nullable();
            $table->text('content_plain')->nullable();
            $table->text('summary')->nullable();
            $table->text('thumbnail_url')->nullable();
            $table->jsonb('media')->default('[]');
            $table->text('full_html')->nullable();
            $table->text('full_plain')->nullable();
            $table->string('full_status', 10)->default('none');
            $table->timestampTz('full_fetched_at')->nullable();
            $table->timestampTz('published_at');
            $table->timestampTz('source_updated_at')->nullable();
            $table->char('content_hash', 64);
            $table->timestampsTz();

            $table->unique(['feed_id', 'guid_hash']);
            $table->index(['feed_id', 'published_at']);
            $table->index('url_hash');
            $table->index('created_at');
        });
        DB::statement(<<<'SQL'
            ALTER TABLE entries ADD COLUMN search_vector tsvector GENERATED ALWAYS AS (
                setweight(to_tsvector('de_unaccent'::regconfig, coalesce(title, '')), 'A') ||
                setweight(to_tsvector('de_unaccent'::regconfig, coalesce(author, '')), 'C') ||
                setweight(to_tsvector('de_unaccent'::regconfig, coalesce(full_plain, content_plain, '')), 'B')
            ) STORED
        SQL);
        DB::statement('CREATE INDEX entries_search_vector_index ON entries USING gin (search_vector)');

        Schema::create('user_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entry_id')->constrained()->cascadeOnDelete();
            // Denormalised from entries for list sorting and unread counters.
            $table->foreignId('feed_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('published_at');

            $table->boolean('is_read')->default(false);
            $table->boolean('is_starred')->default(false);
            $table->boolean('is_read_later')->default(false);
            $table->boolean('is_hidden')->default(false);
            $table->string('hidden_reason', 20)->nullable();
            $table->unsignedBigInteger('duplicate_of_entry_id')->nullable();

            // Per-field last-write-wins timestamps for offline mutations.
            $table->timestampTz('read_changed_at', precision: 3)->nullable();
            $table->timestampTz('starred_changed_at', precision: 3)->nullable();
            $table->timestampTz('read_later_changed_at', precision: 3)->nullable();
            // Bumped when the global entry content changes, so clients re-pull it.
            $table->unsignedInteger('content_rev')->default(0);

            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['user_id', 'entry_id']);
            $table->index('entry_id');
        });
        DB::statement('CREATE INDEX user_entries_unread_index ON user_entries (user_id, published_at DESC) WHERE NOT is_read AND NOT is_hidden');
        DB::statement('CREATE INDEX user_entries_unread_feed_index ON user_entries (user_id, feed_id, published_at DESC) WHERE NOT is_read AND NOT is_hidden');
        DB::statement('CREATE INDEX user_entries_starred_index ON user_entries (user_id, published_at DESC) WHERE is_starred');
        DB::statement('CREATE INDEX user_entries_read_later_index ON user_entries (user_id, published_at DESC) WHERE is_read_later');
        DB::statement('CREATE INDEX user_entries_feed_index ON user_entries (user_id, feed_id, published_at DESC)');

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('color', 20)->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'name']);
        });

        Schema::create('entry_tag', function (Blueprint $table) {
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 10)->default('manual');
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['tag_id', 'entry_id']);
            $table->index(['user_id', 'entry_id']);
        });

        Schema::create('feed_fetch_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('feed_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('started_at');
            $table->unsignedInteger('duration_ms')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('result', 20);
            $table->unsignedInteger('new_entries')->default(0);
            $table->unsignedInteger('bytes')->nullable();
            $table->text('error')->nullable();

            $table->index(['feed_id', 'started_at']);
        });

        foreach (['folders', 'subscriptions', 'user_entries', 'tags'] as $table) {
            Postgres::addTxid($table);
        }

        Postgres::addTombstoneTrigger('folders', 'folder');
        Postgres::addTombstoneTrigger('subscriptions', 'subscription');
        Postgres::addTombstoneTrigger('tags', 'tag');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('feed_fetch_logs');
        Schema::dropIfExists('entry_tag');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('user_entries');
        Schema::dropIfExists('entries');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('feeds');
        Schema::dropIfExists('folders');
    }
};
