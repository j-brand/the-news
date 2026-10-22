<?php

namespace Database\Factories;

use App\Models\Entry;
use App\Models\Feed;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Entry>
 */
class EntryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $url = fake()->unique()->url();
        $title = fake()->sentence();
        $content = '<p>'.fake()->paragraph().'</p>';

        return [
            'feed_id' => Feed::factory(),
            'guid' => $url,
            'guid_hash' => hash('sha256', $url),
            'url' => $url,
            'url_hash' => hash('sha256', $url),
            'title' => $title,
            'content_html' => $content,
            'content_plain' => strip_tags($content),
            'summary' => strip_tags($content),
            'published_at' => now()->subMinutes(fake()->numberBetween(1, 600)),
            'content_hash' => hash('sha256', $title.$content),
        ];
    }
}
