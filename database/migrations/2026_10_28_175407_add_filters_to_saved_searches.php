<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved searches can be limited to a feed, a folder and a time window.
 * A deleted feed or folder lifts the limit (the search stays).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('saved_searches', function (Blueprint $table) {
            $table->foreignId('feed_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('folder_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('max_age_days')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('saved_searches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('feed_id');
            $table->dropConstrainedForeignId('folder_id');
            $table->dropColumn('max_age_days');
        });
    }
};
