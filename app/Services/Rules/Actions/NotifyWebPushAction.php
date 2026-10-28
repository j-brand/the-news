<?php

namespace App\Services\Rules\Actions;

use App\Services\Rules\RuleOutcome;

class NotifyWebPushAction implements RuleAction
{
    public function apply(RuleOutcome $outcome, array $params): void
    {
        $outcome->notify[] = 'webpush';
    }

    public static function label(): string
    {
        return __('Push notification');
    }

    public static function allowedInFilters(): bool
    {
        return false;
    }
}
