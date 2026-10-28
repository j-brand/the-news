<?php

namespace Database\Factories;

use App\Enums\RuleKind;
use App\Models\Rule;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Rule>
 */
class RuleFactory extends Factory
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
            'kind' => RuleKind::Rule,
            'name' => fake()->words(3, true),
            'conditions' => ['match' => 'all', 'groups' => [
                ['match' => 'all', 'conditions' => [['field' => 'title', 'operator' => 'contains', 'value' => 'test']]],
            ]],
            'actions' => [['type' => 'star']],
        ];
    }

    public function filter(): static
    {
        return $this->state(['kind' => RuleKind::Filter, 'actions' => [['type' => 'hide']]]);
    }

    /**
     * A single condition (one group).
     */
    public function matching(string $field, string $operator, mixed $value): static
    {
        return $this->state(['conditions' => ['match' => 'all', 'groups' => [
            ['match' => 'all', 'conditions' => [['field' => $field, 'operator' => $operator, 'value' => $value]]],
        ]]]);
    }

    /**
     * @param  list<array{type: string, tag?: string}>  $actions
     */
    public function doing(array $actions): static
    {
        return $this->state(['actions' => $actions]);
    }
}
