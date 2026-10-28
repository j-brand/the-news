<?php

namespace App\Services\Rules\Actions;

use App\Services\Rules\RuleOutcome;

class HideAction implements RuleAction
{
    public function apply(RuleOutcome $outcome, array $params): void
    {
        $outcome->hide('filter');
    }

    public static function label(): string
    {
        return __('Hide');
    }

    public static function allowedInFilters(): bool
    {
        return true;
    }
}
