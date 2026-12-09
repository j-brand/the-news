<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Also at" in the reader looks up the duplicates of an entry each time one is
 * opened. Partial, so only duplicate rows are indexed.
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction. */
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS user_entries_user_id_duplicate_of_index ON user_entries (user_id, duplicate_of_entry_id) WHERE duplicate_of_entry_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS user_entries_user_id_duplicate_of_index');
    }
};
