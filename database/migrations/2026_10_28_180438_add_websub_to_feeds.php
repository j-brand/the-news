<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WebSub (PubSubHubbub): feeds that announce a hub push updates instead of
 * being polled every few minutes.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('feeds', function (Blueprint $table) {
            $table->text('websub_hub')->nullable();
            $table->text('websub_topic')->nullable();
            // Encrypted (model cast): signs the hub's notifications.
            $table->text('websub_secret')->nullable();
            // pending (requested), active (verified by the hub), denied
            $table->string('websub_state', 10)->nullable();
            $table->timestampTz('websub_expires_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('feeds', function (Blueprint $table) {
            $table->dropColumn(['websub_hub', 'websub_topic', 'websub_secret', 'websub_state', 'websub_expires_at']);
        });
    }
};
