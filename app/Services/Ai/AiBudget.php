<?php

namespace App\Services\Ai;

use App\Models\AiUsage;
use App\Models\User;

/**
 * Records what Claude calls cost and stops further calls once the user's
 * monthly budget is used up.
 */
class AiBudget
{
    public function spentThisMonth(User $user): float
    {
        return (float) AiUsage::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now($user->timezone)->startOfMonth())
            ->sum('cost_usd');
    }

    public function allows(User $user): bool
    {
        return $this->spentThisMonth($user) < $user->aiSettings()['budget_usd'];
    }

    public function record(User $user, string $kind, AiResult $result): AiUsage
    {
        return AiUsage::query()->create([
            'user_id' => $user->id,
            'kind' => $kind,
            'model' => $result->model,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'cache_read_tokens' => $result->cacheReadTokens,
            'cache_write_tokens' => $result->cacheWriteTokens,
            'cost_usd' => number_format(self::cost($result), 6, '.', ''),
        ]);
    }

    /**
     * USD for a call, from the prices in thenews.ai.models. An unknown model
     * (e.g. a fallback) is priced like the most expensive one known.
     */
    public static function cost(AiResult $result): float
    {
        $models = (array) config('thenews.ai.models');
        $prices = $models[$result->model] ?? collect($models)->sortByDesc('output')->first();

        return ($result->inputTokens * $prices['input']
            + $result->outputTokens * $prices['output']
            + $result->cacheReadTokens * $prices['cache_read']
            + $result->cacheWriteTokens * $prices['cache_write']) / 1_000_000;
    }
}
