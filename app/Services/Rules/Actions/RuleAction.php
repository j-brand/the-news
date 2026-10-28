<?php

namespace App\Services\Rules\Actions;

use App\Services\Rules\RuleOutcome;

/**
 * An action of a filter or rule, registered in config/rules.php.
 */
interface RuleAction
{
    /**
     * @param  array<string, mixed>  $params  the action as stored (type plus its parameters)
     */
    public function apply(RuleOutcome $outcome, array $params): void;

    public static function label(): string;

    /** Filters may only use actions that remove entries from view. */
    public static function allowedInFilters(): bool;
}
