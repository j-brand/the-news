<?php

namespace Database\Factories;

use App\Models\CinemaFilm;
use App\Models\Screening;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Screening>
 */
class ScreeningFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cinema_film_id' => CinemaFilm::factory(),
            'starts_at' => now()->addDays(2)->startOfHour(),
            'format' => '2D',
        ];
    }
}
