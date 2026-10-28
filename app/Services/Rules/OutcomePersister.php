<?php

namespace App\Services\Rules;

use App\Jobs\FetchFullTextJob;
use App\Models\Tag;
use App\Support\Postgres;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Writes rule outcomes of one user: entry state, tags and rule statistics.
 * Notifications are queued by the caller.
 */
class OutcomePersister
{
    /**
     * @param  array<int, RuleOutcome>  $outcomes  entry id => outcome
     */
    public function persist(int $userId, array $outcomes): void
    {
        $now = now();
        $tagsByEntry = [];
        $ruleMatches = [];

        foreach ($outcomes as $entryId => $outcome) {
            if ($outcome->changesState()) {
                DB::table('user_entries')
                    ->where('user_id', $userId)
                    ->where('entry_id', $entryId)
                    ->update($this->changes($outcome, $now));
            }

            if ($outcome->tags !== []) {
                $tagsByEntry[$entryId] = array_values(array_unique($outcome->tags));
            }

            foreach ($outcome->matchedRuleIds as $ruleId) {
                $ruleMatches[$ruleId] = ($ruleMatches[$ruleId] ?? 0) + 1;
            }
        }

        $this->tag($userId, $tagsByEntry);

        // Rules that set "read later" get the full text too (readable offline).
        FetchFullTextJob::queueMissing(array_keys(array_filter(
            $outcomes,
            fn (RuleOutcome $outcome) => $outcome->readLater === true,
        )));

        foreach ($ruleMatches as $ruleId => $count) {
            DB::table('rules')->where('id', $ruleId)->increment('match_count', $count, ['last_matched_at' => $now]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function changes(RuleOutcome $outcome, CarbonInterface $now): array
    {
        $changes = [];

        if ($outcome->hidden) {
            $changes['is_hidden'] = true;
            $changes['hidden_reason'] = $outcome->hiddenReason;
        }

        if ($outcome->duplicateOf !== null) {
            $changes['duplicate_of_entry_id'] = $outcome->duplicateOf;
        }

        // Timestamps take part in last-write-wins against the user's own changes.
        foreach (['read' => 'is_read', 'starred' => 'is_starred', 'readLater' => 'is_read_later'] as $property => $column) {
            if ($outcome->{$property} !== null) {
                $changes[$column] = $outcome->{$property};
                $changes[str_replace('is_', '', $column).'_changed_at'] = Postgres::timestamp($now);
            }
        }

        return $changes;
    }

    /**
     * @param  array<int, list<string>>  $tagsByEntry
     */
    private function tag(int $userId, array $tagsByEntry): void
    {
        if ($tagsByEntry === []) {
            return;
        }

        $names = array_values(array_unique(array_merge(...array_values($tagsByEntry))));
        $tags = Tag::query()->where('user_id', $userId)->whereIn('name', $names)->pluck('id', 'name');

        foreach (array_diff($names, $tags->keys()->all()) as $name) {
            $tags[$name] = Tag::query()->create(['user_id' => $userId, 'name' => $name])->id;
        }

        $rows = [];
        foreach ($tagsByEntry as $entryId => $entryTags) {
            foreach ($entryTags as $name) {
                $rows[] = ['tag_id' => $tags[$name], 'entry_id' => $entryId, 'user_id' => $userId, 'source' => 'rule'];
            }
        }

        DB::table('entry_tag')->insertOrIgnore($rows);
    }
}
