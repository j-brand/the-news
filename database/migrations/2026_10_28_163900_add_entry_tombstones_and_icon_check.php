<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - Deleted `user_entries` (retention purge) become tombstones keyed by
 *   entry id, which is what offline clients know.
 * - `feeds.icon_checked_at`: when a favicon was last looked for.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION the_news_write_entry_tombstone() RETURNS trigger AS $$
            BEGIN
                -- Skip when the delete cascades from the user itself.
                IF EXISTS (SELECT 1 FROM users WHERE id = OLD.user_id) THEN
                    INSERT INTO sync_tombstones (user_id, entity, entity_id, txid, created_at)
                    VALUES (OLD.user_id, 'entry', OLD.entry_id, pg_current_xact_id(), now());
                END IF;
                RETURN OLD;
            END
            $$ LANGUAGE plpgsql
        SQL);

        DB::statement(<<<'SQL'
            CREATE TRIGGER user_entries_tombstone
            AFTER DELETE ON user_entries
            FOR EACH ROW EXECUTE FUNCTION the_news_write_entry_tombstone()
        SQL);

        DB::statement('CREATE INDEX sync_tombstones_created_at_index ON sync_tombstones (created_at)');

        Schema::table('feeds', function (Blueprint $table) {
            $table->timestampTz('icon_checked_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('feeds', function (Blueprint $table) {
            $table->dropColumn('icon_checked_at');
        });

        DB::statement('DROP INDEX IF EXISTS sync_tombstones_created_at_index');
        DB::statement('DROP TRIGGER IF EXISTS user_entries_tombstone ON user_entries');
        DB::statement('DROP FUNCTION IF EXISTS the_news_write_entry_tombstone()');
    }
};
