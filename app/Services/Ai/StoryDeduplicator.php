<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Services\Rules\OutcomePersister;
use App\Services\Rules\RuleOutcome;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Shows each piece of news once: of the articles Claude put in the same
 * story, one stays and the others are treated like duplicates (hidden or
 * marked as read, as set for duplicates).
 *
 * The article that stays comes from the most preferred source
 * (`preferred_feeds`), otherwise it is the first that arrived. A later
 * article from a more preferred source takes its place while the user has
 * not touched the story yet; once they read, starred or saved one of its
 * articles, that one stays. Rows the user changed themselves are never
 * marked, and rows marked once stay marked (no flipping back and forth).
 *
 * Outlets report the same news with more or less substance, so their ratings
 * differ. The article that stays takes over the highest one: otherwise news
 * rated relevant would vanish from "my feed" behind a version that was not.
 */
class StoryDeduplicator
{
    public function __construct(private readonly OutcomePersister $persister) {}

    /**
     * @param  list<int>  $storyIds  stories that got new articles
     * @return array<int, int> raised ratings by entry id
     */
    public function apply(User $user, array $storyIds): array
    {
        $settings = $user->aiSettings();

        if (! $settings['merge_stories'] || $storyIds === []) {
            return [];
        }

        $preference = array_flip($settings['preferred_feeds']);
        $action = $user->duplicateSettings()['action'];
        $outcomes = [];
        $raised = [];

        $rows = DB::table('user_entries')
            ->where('user_id', $user->id)
            ->whereIn('story_id', array_values(array_unique($storyIds)))
            // Articles already marked as duplicates or hidden by rules are out of the running.
            ->whereNull('duplicate_of_entry_id')
            ->where('is_hidden', false)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['entry_id', 'feed_id', 'story_id', 'relevance', 'is_read', 'is_starred', 'is_read_later', 'read_changed_at', 'starred_changed_at', 'read_later_changed_at'])
            ->groupBy('story_id');

        foreach ($rows as $story) {
            if ($story->count() < 2) {
                continue;
            }

            $touched = $story->filter(fn (stdClass $row): bool => self::touched($row));
            $kept = $touched->first() ?? $story
                ->sortBy(fn (stdClass $row): int => $preference[$row->feed_id] ?? PHP_INT_MAX)
                ->first();
            $highest = $kept->relevance;

            foreach ($story as $row) {
                if ($row->entry_id === $kept->entry_id || self::touched($row)) {
                    continue;
                }

                $outcome = new RuleOutcome;
                $outcome->markDuplicateOf($kept->entry_id, $action);
                $outcomes[$row->entry_id] = $outcome;
                $highest = max($highest, $row->relevance);
            }

            if ($highest !== $kept->relevance) {
                $raised[$kept->entry_id] = $highest;
            }
        }

        // Guarded: a read state the user set in the meantime is not overwritten.
        $this->persister->persist($user->id, $outcomes, guarded: true);

        foreach ($raised as $entryId => $relevance) {
            DB::table('user_entries')
                ->where('user_id', $user->id)
                ->where('entry_id', $entryId)
                ->update(['relevance' => $relevance]);
        }

        return $raised;
    }

    /**
     * Seen or kept by the user: read, starred or saved by hand.
     */
    private static function touched(stdClass $row): bool
    {
        return ($row->is_read && $row->read_changed_at !== null)
            || ($row->is_starred && $row->starred_changed_at !== null)
            || ($row->is_read_later && $row->read_later_changed_at !== null);
    }
}
