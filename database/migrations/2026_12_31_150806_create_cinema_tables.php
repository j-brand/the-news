<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cinema: films with their German release (`movies`, from Wikidata), what the
 * configured cinema says about them (`cinema_films`, `screenings`) and which
 * ones a user follows (`movie_watches`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('movies', function (Blueprint $table) {
            $table->id();
            // Null: only the cinema knows the film.
            $table->string('wikidata_id', 20)->nullable()->unique();
            $table->string('tmdb_id', 20)->nullable();
            $table->string('title', 300);
            $table->string('original_title', 300)->nullable();
            $table->text('summary')->nullable();
            $table->unsignedSmallInteger('runtime_min')->nullable();
            $table->unsignedSmallInteger('fsk')->nullable();
            $table->date('release_date')->nullable()->index();
            $table->jsonb('directors')->default('[]');
            $table->jsonb('cast')->default('[]');
            $table->string('trailer', 11)->nullable();
            $table->timestampTz('trailer_checked_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('cinema_films', function (Blueprint $table) {
            $table->id();
            // Id on the cinema's website; the original version has one of its own.
            $table->unsignedBigInteger('external_id')->unique();
            $table->foreignId('movie_id')->index()->constrained()->restrictOnDelete();
            $table->string('title', 300);
            $table->string('original_title', 300)->nullable();
            $table->text('url');
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('runtime_min')->nullable();
            $table->unsignedSmallInteger('fsk')->nullable();
            $table->date('starts_on')->nullable();
            $table->jsonb('directors')->default('[]');
            $table->jsonb('cast')->default('[]');
            $table->jsonb('trailers')->default('[]');
            $table->text('poster_url')->nullable();
            $table->timestampTz('details_fetched_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('screenings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cinema_film_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('starts_at')->index();
            $table->timestampTz('ends_at')->nullable();
            $table->string('format', 20)->nullable();
            // OV, OmU, …; null: dubbed.
            $table->string('version', 20)->nullable();
            $table->text('ticket_url')->nullable();
            $table->timestampsTz();

            $table->unique(['cinema_film_id', 'starts_at']);
        });

        Schema::create('movie_watches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('movie_id')->index()->constrained()->cascadeOnDelete();
            $table->boolean('is_watched');
            $table->timestampTz('changed_at', 3);
            $table->timestampTz('showtimes_notified_at')->nullable();
            $table->timestampTz('release_notified_at')->nullable();

            $table->unique(['user_id', 'movie_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movie_watches');
        Schema::dropIfExists('screenings');
        Schema::dropIfExists('cinema_films');
        Schema::dropIfExists('movies');
    }
};
