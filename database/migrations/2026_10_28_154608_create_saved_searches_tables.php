<?php

use App\Support\Postgres;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved searches act as virtual feeds. Their matches are precomputed (on
 * ingest and when a search changes), so they have counters and work offline.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('saved_searches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('query');
            $table->unsignedInteger('position')->default(0);
            $table->timestampsTz();

            $table->unique(['user_id', 'name']);
        });

        Schema::create('saved_search_entries', function (Blueprint $table) {
            $table->foreignId('saved_search_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['saved_search_id', 'entry_id']);
            $table->index(['user_id', 'entry_id']);
        });

        Postgres::addTxid('saved_searches');
        Postgres::addTombstoneTrigger('saved_searches', 'saved_search');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('saved_search_entries');
        Schema::dropIfExists('saved_searches');
    }
};
