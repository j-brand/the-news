<?php

namespace App\Services\Rules;

use App\Enums\RuleKind;
use App\Models\Rule;
use App\Services\Rules\Actions\RuleAction;
use Closure;
use Illuminate\Support\Collection;

/**
 * Runs a user's filters and rules (in that order, by position) on one entry.
 * A rule with "stop processing" ends the run once it matched; so does hiding.
 */
class RuleEngine
{
    public function __construct(private readonly ConditionEvaluator $evaluator) {}

    /**
     * @param  Collection<int, Rule>  $rules  enabled rules, already ordered
     * @param  (Closure(Rule): bool)|null  $applies  which matching rules take effect; the others
     *                                               still end the run with "stop processing"
     *                                               (re-run after Claude's rating)
     */
    public function run(Collection $rules, EntryFacts $facts, RuleOutcome $outcome, ?Closure $applies = null): void
    {
        foreach ($rules as $rule) {
            if ($outcome->hidden) {
                return;
            }

            if (! $this->evaluator->matches($rule->conditions, $facts)) {
                continue;
            }

            if ($applies === null || $applies($rule)) {
                $outcome->matchedRuleIds[] = $rule->id;
                $this->applyActions($rule, $outcome);
            }

            if ($rule->stop_processing) {
                return;
            }
        }
    }

    public function applyActions(Rule $rule, RuleOutcome $outcome): void
    {
        foreach ($rule->actions as $params) {
            $action = self::action($params['type']);

            if ($action !== null && ($rule->kind !== RuleKind::Filter || $action::allowedInFilters())) {
                app($action)->apply($outcome, $params);
            }
        }
    }

    /**
     * @return class-string<RuleAction>|null
     */
    public static function action(string $type): ?string
    {
        $class = config("rules.actions.{$type}");

        return is_string($class) && is_a($class, RuleAction::class, true) ? $class : null;
    }

    /**
     * Action types and labels for forms.
     *
     * @return array<string, string>
     */
    public static function actionOptions(RuleKind $kind): array
    {
        $options = [];

        foreach (array_keys((array) config('rules.actions')) as $type) {
            $action = self::action((string) $type);

            if ($action !== null && ($kind === RuleKind::Rule || $action::allowedInFilters())) {
                $options[$type] = $action::label();
            }
        }

        return $options;
    }
}
