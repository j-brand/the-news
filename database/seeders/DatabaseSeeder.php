<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Model events stay on: feeds compute their URL hash and saved searches
     * their matches in them.
     */
    public function run(): void
    {
        $this->call(DemoSeeder::class);
    }
}
