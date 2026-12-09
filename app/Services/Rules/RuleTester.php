<?php

namespace App\Services\Rules;

use App\Models\Rule;
use App\Models\Subscription;
use App\Models\UserEntry;
use Illuminate\Support\Collection;

/**
 * "Test rule" and "apply to existing entries" in the admin. Uses the same
 * condition evaluation as the engine on the user's most recent entries.
 */
class RuleTester
{
    public function __construct(
        private readonly ConditionEvaluator $evaluator,
        private readonly RuleEngine $engine,
        private readonly OutcomePersister $persister,
    ) {}

    /**
     * @param  array{match?: string, groups?: list<array{match?: string, conditions?: list<array{field?: string, operator?: string, value?: mixed}>}>}  $conditions
     * @return Collection<int, UserEntry> matching entries, newest first
     */
    public function matches(int $userId, array $conditions, ?int $limit = null): Collection
    {
        $folders = Subscription::query()->where('user_id', $userId)->pluck('folder_id', 'feed_id');

        return UserEntry::query()
            ->where('user_id', $userId)
            ->with('entry:id,feed_id,title,content_plain,full_plain,author,url,published_at', 'entry.feed:id,title,url')
            ->latest('published_at')
            ->limit($limit ?? (int) config('rules.test_limit'))
            ->get()
            ->filter(fn (UserEntry $row) => $this->evaluator->matches(
                $conditions,
                EntryFacts::of($row->entry, $folders->get($row->feed_id), $row),
            ))
            ->values();
    }

    /**
     * State changes and tags of the rule for its matches among recent
     * entries; never notifications. Returns the number of entries changed.
     */
    public function applyToExisting(Rule $rule): int
    {
        $outcomes = [];

        foreach ($this->matches($rule->user_id, $rule->conditions) as $row) {
            $outcome = new RuleOutcome;
            $this->engine->applyActions($rule, $outcome);
            $outcome->notify = [];

            if (! $outcome->isEmpty()) {
                $outcomes[$row->entry_id] = $outcome;
            }
        }

        $this->persister->persist($rule->user_id, $outcomes);

        return count($outcomes);
    }
}
