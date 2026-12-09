<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unread articles expire (become read) after this many hours: null inherits
 * (subscription → folder → user setting), 0 means never.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->unsignedSmallInteger('expire_hours')->nullable();
        });

        Schema::table('folders', function (Blueprint $table) {
            $table->unsignedSmallInteger('expire_hours')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('expire_hours');
        });

        Schema::table('folders', function (Blueprint $table) {
            $table->dropColumn('expire_hours');
        });
    }
};
