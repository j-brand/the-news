<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "My feed": the important articles of all folders Claude rates. A folder can
 * stay out of it; its briefing is a digest without folder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('folders', function (Blueprint $table) {
            $table->boolean('in_my_feed')->default(true);
        });

        // Only drops the constraint; the foreign key stays.
        DB::statement('alter table digests alter column folder_id drop not null');
    }

    public function down(): void
    {
        DB::table('digests')->whereNull('folder_id')->delete();
        DB::statement('alter table digests alter column folder_id set not null');

        Schema::table('folders', function (Blueprint $table) {
            $table->dropColumn('in_my_feed');
        });
    }
};
