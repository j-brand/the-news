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

    /**
     * Factory feeds count as "icon already looked for", so fetching them in
     * tests does not start a favicon lookup (tests opt in with null).
     */
    public function configure(): static
    {
        return $this->afterMaking(function (Feed $feed): void {
            if (! $feed->isDirty('icon_checked_at') && $feed->icon_checked_at === null) {
                $feed->forceFill(['icon_checked_at' => now()]);
            }
        });
    }
}
