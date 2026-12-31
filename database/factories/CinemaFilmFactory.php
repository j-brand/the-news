<?php

namespace Database\Factories;

use App\Models\CinemaFilm;
use App\Models\Movie;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CinemaFilm>
 */
class CinemaFilmFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'external_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'movie_id' => Movie::factory(),
            'title' => fn (array $attributes) => Movie::query()->find($attributes['movie_id'])->title ?? 'Film',
            'url' => fn (array $attributes) => "https://kino.example/detail/{$attributes['external_id']}/Film",
        ];
    }
}
