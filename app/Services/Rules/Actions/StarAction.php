<?php

namespace App\Services\Rules\Actions;

use App\Services\Rules\RuleOutcome;

class StarAction implements RuleAction
{
    public function apply(RuleOutcome $outcome, array $params): void
    {
        $outcome->starred = true;
    }

    public static function label(): string
    {
        return __('Star');
    }

    public static function allowedInFilters(): bool
    {
        return false;
    }
}
