<?php

namespace App\Services\Rules\Actions;

use App\Services\Rules\RuleOutcome;

class MarkReadAction implements RuleAction
{
    public function apply(RuleOutcome $outcome, array $params): void
    {
        $outcome->read = true;
    }

    public static function label(): string
    {
        return __('Mark as read');
    }

    public static function allowedInFilters(): bool
    {
        return true;
    }
}
