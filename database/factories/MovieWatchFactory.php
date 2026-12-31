<?php

namespace Database\Factories;

use App\Models\Movie;
use App\Models\MovieWatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MovieWatch>
 */
class MovieWatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'movie_id' => Movie::factory(),
            'is_watched' => true,
            'changed_at' => now()->subDay(),
        ];
    }
}
