<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indexes for the Claude rating, built without locking user_entries.
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction. */
    public $withinTransaction = false;

    public function up(): void
    {
        // Pending entries and briefings look rows up by arrival time.
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS user_entries_user_id_created_at_index ON user_entries (user_id, created_at)');
        // Only rated rows have a story; for ON DELETE SET NULL and pruning stories.
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS user_entries_story_id_index ON user_entries (story_id) WHERE story_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS user_entries_story_id_index');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS user_entries_user_id_created_at_index');
    }
};
