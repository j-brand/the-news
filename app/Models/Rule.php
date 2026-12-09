<?php

namespace App\Models;

use App\Enums\RuleKind;
use App\Services\Rules\ConditionEvaluator;
use Database\Factories\RuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A filter or rule applied to new entries of a user.
 *
 * Conditions: `{match: all|any, groups: [{match: all|any, conditions: [{field, operator, value}]}]}`.
 * Actions: `[{type, ...params}]`, types registered in config/rules.php.
 *
 * @property int $id
 * @property int $user_id
 * @property RuleKind $kind
 * @property string $name
 * @property bool $enabled
 * @property int $position
 * @property array{match?: string, groups?: list<array{match?: string, conditions?: list<array{field?: string, operator?: string, value?: mixed}>}>} $conditions
 * @property list<array{type: string, tag?: string}> $actions
 * @property bool $stop_processing
 * @property int $match_count
 * @property Carbon|null $last_matched_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'kind', 'name', 'enabled', 'position', 'conditions', 'actions', 'stop_processing'])]
class Rule extends Model
{
    /** @use HasFactory<RuleFactory> */
    use HasFactory;

    protected $attributes = [
        'kind' => 'rule',
        'enabled' => true,
        'position' => 0,
        'stop_processing' => false,
        'match_count' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => RuleKind::class,
            'enabled' => 'boolean',
            'conditions' => 'array',
            'actions' => 'array',
            'stop_processing' => 'boolean',
            'last_matched_at' => 'datetime',
        ];
    }

    /**
     * Rules on Claude's rating run after the rating, not at delivery.
     */
    public function usesAiFields(): bool
    {
        return ConditionEvaluator::usesAiFields($this->conditions);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
