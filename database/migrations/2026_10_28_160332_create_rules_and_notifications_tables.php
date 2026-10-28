<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Filters and rules (applied to new entries per subscriber), the log that
 * prevents duplicate notifications, and Web Push devices.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // `filter` runs before `rule` and may only hide or mark as read.
            $table->string('kind', 10)->default('rule');
            $table->string('name');
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->jsonb('conditions');
            $table->jsonb('actions');
            $table->boolean('stop_processing')->default(false);
            $table->unsignedInteger('match_count')->default(0);
            $table->timestampTz('last_matched_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'kind', 'position']);
        });

        Schema::create('entry_notifications', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entry_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            $table->timestampTz('sent_at')->useCurrent();

            $table->primary(['user_id', 'entry_id', 'channel']);
        });

        // Same shape as laravel-notification-channels/webpush, plus a device label.
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->morphs('subscribable', 'push_subscriptions_subscribable_morph_idx');
            $table->string('endpoint', 500)->unique();
            $table->string('public_key')->nullable();
            $table->string('auth_token')->nullable();
            $table->string('content_encoding')->nullable();
            $table->string('device_label')->nullable();
            $table->timestampsTz();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('entry_notifications');
        Schema::dropIfExists('rules');
    }
};
