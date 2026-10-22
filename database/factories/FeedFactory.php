<?php

namespace Database\Factories;

use App\Models\Feed;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Feed>
 */
class FeedFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $host = fake()->unique()->domainName();

        return [
            'type' => 'rss',
            'url' => "https://{$host}/feed.xml",
            'site_url' => "https://{$host}/",
            'title' => fake()->sentence(3),
        ];
    }
}
