<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The reader's verdict on an article ("more like this" 1, "less like this"
 * -1), which Claude takes into account when rating new ones; with its own
 * last-write-wins timestamp like the other flags.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Nullable columns without a default only change the catalogue; give up
        // instead of queueing every reader behind us.
        DB::statement("SET LOCAL lock_timeout = '5s'");

        Schema::table('user_entries', function (Blueprint $table) {
            $table->smallInteger('feedback')->nullable();
            $table->timestampTz('feedback_changed_at', precision: 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_entries', function (Blueprint $table) {
            $table->dropColumn(['feedback', 'feedback_changed_at']);
        });
    }
};
