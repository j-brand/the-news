<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Posters and German descriptions from TMDB. In columns of their own: its terms
 * limit how long they may be kept (see MoviePosters).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movies', function (Blueprint $table) {
            $table->string('tmdb_poster', 100)->nullable();
            $table->text('tmdb_overview')->nullable();
            $table->timestampTz('tmdb_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('movies', function (Blueprint $table) {
            $table->dropColumn(['tmdb_poster', 'tmdb_overview', 'tmdb_checked_at']);
        });
    }
};
