<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One Claude call with its tokens and cost, for the monthly budget.
 *
 * @property int $id
 * @property int $user_id
 * @property string $kind enrich|digest
 * @property string $model
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cache_read_tokens
 * @property int $cache_write_tokens
 * @property string $cost_usd
 * @property Carbon $created_at
 */
#[Fillable(['user_id', 'kind', 'model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'cost_usd'])]
class AiUsage extends Model
{
    public const UPDATED_AT = null;
}
