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
     * @param  bool  $guarded  only set read/starred/read-later flags the user has never changed
     *                         (rules running a while after delivery must not undo the user's
     *                         own, possibly still queued offline, changes)
     */
    public function persist(int $userId, array $outcomes, bool $guarded = false): void
    {
        $now = now();
        $tagsByEntry = [];
        $ruleMatches = [];

        foreach ($outcomes as $entryId => $outcome) {
            if ($outcome->changesState()) {
                $this->write($userId, $entryId, $this->changes($outcome, $now), $guarded);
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
     * @param  array<string, mixed>  $changes
     */
    private function write(int $userId, int $entryId, array $changes, bool $guarded): void
    {
        $row = fn () => DB::table('user_entries')->where('user_id', $userId)->where('entry_id', $entryId);

        if (! $guarded) {
            $row()->update($changes);

            return;
        }

        foreach (['is_read' => 'read_changed_at', 'is_starred' => 'starred_changed_at', 'is_read_later' => 'read_later_changed_at'] as $flag => $changedAt) {
            if (array_key_exists($flag, $changes)) {
                $row()->whereNull($changedAt)->update([$flag => $changes[$flag], $changedAt => $changes[$changedAt]]);
                unset($changes[$flag], $changes[$changedAt]);
            }
        }

        if ($changes !== []) {
            $row()->update($changes);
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
