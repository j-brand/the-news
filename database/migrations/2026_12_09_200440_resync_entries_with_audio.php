<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The reader's player needs the new `audio` field of the entry detail. Entries with
 * enclosures get a new content revision, so offline clients fetch their content again
 * (the txid trigger stamps the touched rows for the sync).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('entries')
            ->whereRaw("media <> '[]'::jsonb")
            ->select('id')
            ->chunkById(1000, function ($entries): void {
                DB::table('user_entries')
                    ->whereIn('entry_id', $entries->pluck('id'))
                    ->increment('content_rev');
            });
    }

    public function down(): void
    {
        // A newer content revision is harmless.
    }
};
