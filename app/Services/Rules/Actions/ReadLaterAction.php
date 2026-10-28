<?php

namespace App\Services\Rules\Actions;

use App\Services\Rules\RuleOutcome;

class ReadLaterAction implements RuleAction
{
    public function apply(RuleOutcome $outcome, array $params): void
    {
        $outcome->readLater = true;
    }

    public static function label(): string
    {
        return __('Read later');
    }

    public static function allowedInFilters(): bool
    {
        return false;
    }
}
