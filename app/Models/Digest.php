<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A briefing of a folder by Claude: the main events of a period, each with
 * the articles it is based on. No items: the slot had no new articles.
 * Without folder: the briefing of "my feed".
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $folder_id
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property string|null $model
 * @property list<array{headline: string, text: string, entry_ids: list<int>}> $items
 * @property Carbon $created_at
 */
#[Fillable(['user_id', 'folder_id', 'period_start', 'period_end', 'model', 'items'])]
class Digest extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'items' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Folder, $this>
     */
    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class);
    }
}
