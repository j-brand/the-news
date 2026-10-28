<?php

namespace App\Services\Rules\Actions;

use App\Services\Rules\RuleOutcome;

class TagAction implements RuleAction
{
    public function apply(RuleOutcome $outcome, array $params): void
    {
        $tag = trim(is_string($params['tag'] ?? null) ? $params['tag'] : '');

        if ($tag !== '') {
            $outcome->tags[] = $tag;
        }
    }

    public static function label(): string
    {
        return __('Add tag');
    }

    public static function allowedInFilters(): bool
    {
        return false;
    }
}
