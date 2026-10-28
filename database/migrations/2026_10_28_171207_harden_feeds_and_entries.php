<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audit fixes:
 * - `entries.last_seen_at`: undated items that stay in a feed must not be
 *   purged and re-created as "new" every retention period.
 * - Indexes for duplicate detection (permalink GUIDs, normalized titles).
 * - Drop non-http site/icon URLs stored before they were validated.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->timestampTz('last_seen_at')->nullable();
        });

        DB::statement("CREATE INDEX entries_guid_hash_permalink_index ON entries (guid_hash) WHERE guid ~* '^https?://'");
        DB::statement('CREATE INDEX entries_title_norm_hash_index ON entries (title_norm_hash) WHERE title_norm_hash IS NOT NULL');

        DB::statement("UPDATE feeds SET site_url = NULL WHERE site_url IS NOT NULL AND site_url !~* '^https?://'");
        DB::statement("UPDATE feeds SET icon_url = NULL WHERE icon_url IS NOT NULL AND icon_url !~* '^https?://'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS entries_title_norm_hash_index');
        DB::statement('DROP INDEX IF EXISTS entries_guid_hash_permalink_index');

        Schema::table('entries', function (Blueprint $table) {
            $table->dropColumn('last_seen_at');
        });
    }
};
