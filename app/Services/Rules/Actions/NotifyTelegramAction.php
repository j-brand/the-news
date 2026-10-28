<?php

namespace App\Services\Rules\Actions;

use App\Services\Rules\RuleOutcome;

class NotifyTelegramAction implements RuleAction
{
    public function apply(RuleOutcome $outcome, array $params): void
    {
        $outcome->notify[] = 'telegram';
    }

    public static function label(): string
    {
        return __('Telegram message');
    }

    public static function allowedInFilters(): bool
    {
        return false;
    }
}
