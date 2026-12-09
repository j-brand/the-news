<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Articles about the same event, as grouped by Claude. The label only serves
 * as context for grouping later articles; the reader groups by story_id.
 *
 * @property int $id
 * @property int $user_id
 * @property string $label
 * @property Carbon $last_entry_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'label', 'last_entry_at'])]
class Story extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['last_entry_at' => 'datetime'];
    }
}
