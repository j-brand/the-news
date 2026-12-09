<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Claude's briefings per folder at the user's times. A row with no items
 * records a slot without new articles, so the slot is not checked again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('folder_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('period_start');
            $table->timestampTz('period_end');
            $table->string('model', 60)->nullable();
            $table->jsonb('items');
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['folder_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digests');
    }
};
