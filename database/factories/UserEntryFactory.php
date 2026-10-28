<?php

namespace Database\Factories;

use App\Models\Entry;
use App\Models\User;
use App\Models\UserEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserEntry>
 */
class UserEntryFactory extends Factory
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
            'entry_id' => Entry::factory(),
            // Denormalised columns follow the entry, like EntryIngestor does.
            'feed_id' => fn (array $attributes) => Entry::query()->whereKey($attributes['entry_id'])->firstOrFail()->feed_id,
            'published_at' => fn (array $attributes) => Entry::query()->whereKey($attributes['entry_id'])->firstOrFail()->published_at,
        ];
    }

    public function read(): static
    {
        return $this->state(['is_read' => true, 'read_changed_at' => now()]);
    }

    public function starred(): static
    {
        return $this->state(['is_starred' => true, 'starred_changed_at' => now()]);
    }

    public function readLater(): static
    {
        return $this->state(['is_read_later' => true, 'read_later_changed_at' => now()]);
    }

    public function hidden(): static
    {
        return $this->state(['is_hidden' => true, 'hidden_reason' => 'filter']);
    }
}
